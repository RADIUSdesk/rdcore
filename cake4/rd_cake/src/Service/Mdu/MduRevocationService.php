<?php
declare(strict_types=1);

namespace App\Service\Mdu;

use Cake\Core\Configure;
use Cake\Database\Connection;
use Cake\Datasource\ConnectionManager;
use Cake\I18n\FrozenTime;
use Cake\ORM\TableRegistry;
use DateTimeZone;
use Throwable;

/**
 * Sole RADIUSDesk owner of asynchronous Wi-Fi revocation (MDU-RAD-06, MDU-RAD-09):
 * - Durable occupancy fence installation & corrective credential scoping (Finding 27)
 * - Independent phase & executionStatus FSM with exclusive fenced worker claims (Finding 24)
 * - Session discovery, endpoint mapping, targeted disconnect, and actual confirmation (Findings 25, 26)
 */
class MduRevocationService
{
    private MduSecretCipher $cipher;
    private MduPpskService $ppskService;
    private MduSessionEnforcementInterface $executor;

    public function __construct(
        ?MduSessionEnforcementInterface $executor = null,
        ?MduSecretCipher $cipher = null,
        ?MduPpskService $ppskService = null
    ) {
        $this->cipher = $cipher ?? new MduSecretCipher();
        $this->ppskService = $ppskService ?? new MduPpskService($this->cipher);
        $this->executor = $executor ?? new RadiusDisconnectExecutor();
    }

    /**
     * Initiate an idempotent asynchronous Wi-Fi revocation operation.
     *
     * @return array{status:int,body:array}
     */
    public function initiateRevocation(array $payload, ?array $clientContext = null, bool $deferFenceInstall = false): array
    {
        $parsed = $this->parseRevokePayload($payload);
        if (!$parsed['valid']) {
            return $this->errorResult(400, $parsed['errorCode'], $parsed['message']);
        }
        $input = $parsed['data'];

        /** @var Connection $conn */
        $conn = ConnectionManager::get('default');
        $locator = TableRegistry::getTableLocator();
        $revTable = $locator->get('MduRevocationOperations');
        $fencesTable = $locator->get('MduOccupancyFences');

        // Enforce tenant scope if an occupancy fence already knows its realm.
        $existingFence = $fencesTable->find()->where(['occupancy_id' => $input['occupancyId']])->first();
        if ($clientContext !== null && $existingFence && $existingFence->realm_id !== null) {
            $realm = $locator->get('Realms')->find()->where(['Realms.id' => $existingFence->realm_id])->first();
            $scopeErr = (new MduServiceAuth())->checkTenantScope(
                $clientContext,
                (int)$existingFence->realm_id,
                $realm ? (int)$realm->cloud_id : null
            );
            if ($scopeErr !== null) {
                return $this->errorResult($scopeErr['status'], $scopeErr['errorCode'], $scopeErr['message']);
            }
        }

        $intentHash = $this->cipher->canonicalHash([
            'occupancyId' => $input['occupancyId'],
            'accessGeneration' => $input['accessGeneration'],
            'scope' => $input['scope'],
            'targetCredentialRef' => $input['targetCredentialRef'],
            'targetOperationId' => $input['targetOperationId'],
        ]);

        $conn->begin();
        try {
            $existing = $revTable->find()
                ->where(['operation_id' => $input['operationId']])
                ->contain(['MduRevocationTargets'])
                ->epilog('FOR UPDATE')
                ->first();

            if ($existing) {
                if (!hash_equals((string)$existing->request_intent_hash, $intentHash)) {
                    $conn->rollback();

                    return $this->errorResult(
                        409,
                        'OPERATION_INTENT_MISMATCH',
                        'operationId was already used with a different revocation scope or target.'
                    );
                }
                $fence = $fencesTable->find()->where(['occupancy_id' => $existing->occupancy_id])->first();
                $conn->commit();

                return [
                    'status' => $existing->aggregate_status === 'COMPLETED' ? 200 : 202,
                    'body' => $this->ppskService->formatRevocationStatusResponse($existing, $fence, false),
                ];
            }

            // Reject stale-generation terminal revocation against a newer nonterminal occupancy authorization.
            if ($input['scope'] === 'TERMINAL_OCCUPANCY') {
                $this->ppskService->acquireOccupancyFenceLock($conn, $input['occupancyId']);
                $lockedFence = $fencesTable->find()
                    ->where(['occupancy_id' => $input['occupancyId']])
                    ->epilog('FOR UPDATE')
                    ->first();
                if ($lockedFence->authorization_state === 'AUTHORIZED'
                    && $input['accessGeneration'] < (int)$lockedFence->access_generation
                ) {
                    $conn->rollback();

                    return $this->errorResult(
                        409,
                        'STALE_GENERATION',
                        'Revocation accessGeneration is older than the current authorized occupancy generation.'
                    );
                }
            }

            $maxRetries = (int)Configure::read('Mdu.revocation.maxRetries', 5);
            $revOp = $revTable->newEntity([
                'operation_id' => $input['operationId'],
                'occupancy_id' => $input['occupancyId'],
                'access_generation' => $input['accessGeneration'],
                'revocation_scope' => $input['scope'],
                'target_credential_ref' => $input['targetCredentialRef'],
                'target_operation_id' => $input['targetOperationId'],
                'request_intent_hash' => $intentHash,
                'phase' => 'PENDING',
                'execution_status' => 'PENDING',
                'aggregate_status' => 'PENDING',
                'fence_confirmed' => 0,
                'credential_disabled' => 0,
                'credential_absent' => 0,
                'sessions_discovered_count' => 0,
                'sessions_confirmed_count' => 0,
                'evidence_valid' => 1,
                'retry_count' => 0,
                'max_retries' => $maxRetries,
                'claim_generation' => 0,
                'diagnostics_json' => json_encode(['reason' => $input['reason']]),
            ]);
            $revTable->saveOrFail($revOp);
            $conn->commit();
        } catch (Throwable $e) {
            if ($conn->inTransaction()) {
                $conn->rollback();
            }
            throw $e;
        }

        if (!$deferFenceInstall) {
            $workerId = 'api-fence-' . bin2hex(random_bytes(4));
            $this->runFenceInstallationStep($input['operationId'], $workerId);
        }

        $reloaded = $revTable->find()
            ->where(['operation_id' => $input['operationId']])
            ->contain(['MduRevocationTargets'])
            ->first();
        $fence = $fencesTable->find()->where(['occupancy_id' => $input['occupancyId']])->first();

        return [
            'status' => 202,
            'body' => $this->ppskService->formatRevocationStatusResponse($reloaded, $fence, false),
        ];
    }

    /**
     * Authorized manual retry of an unresolved/failed revocation operation.
     * Preserves original identity, scope, phase, confirmations, and error history; never clears fences.
     *
     * @return array{status:int,body:array}
     */
    public function retryRevocation(string $operationId, ?array $clientContext = null): array
    {
        $operationId = trim($operationId);
        if ($operationId === '') {
            return $this->errorResult(400, 'INVALID_REQUEST', 'operationId is required.');
        }

        /** @var Connection $conn */
        $conn = ConnectionManager::get('default');
        $locator = TableRegistry::getTableLocator();
        $revTable = $locator->get('MduRevocationOperations');
        $fencesTable = $locator->get('MduOccupancyFences');

        $conn->begin();
        try {
            $revOp = $revTable->find()
                ->where(['operation_id' => $operationId])
                ->epilog('FOR UPDATE')
                ->first();

            if (!$revOp) {
                $conn->rollback();

                return $this->errorResult(404, 'REVOCATION_NOT_FOUND', 'Revocation operation not found.');
            }

            $fence = $fencesTable->find()->where(['occupancy_id' => $revOp->occupancy_id])->first();
            if ($clientContext !== null && $fence && $fence->realm_id !== null) {
                $realm = $locator->get('Realms')->find()->where(['Realms.id' => $fence->realm_id])->first();
                $scopeErr = (new MduServiceAuth())->checkTenantScope(
                    $clientContext,
                    (int)$fence->realm_id,
                    $realm ? (int)$realm->cloud_id : null
                );
                if ($scopeErr !== null) {
                    $conn->rollback();

                    return $this->errorResult($scopeErr['status'], $scopeErr['errorCode'], $scopeErr['message']);
                }
            }

            if ($revOp->phase === 'COMPLETED' && $revOp->execution_status === 'SUCCEEDED' && (bool)$revOp->evidence_valid) {
                $conn->commit();

                return [
                    'status' => 200,
                    'body' => $this->ppskService->formatRevocationStatusResponse($revOp, $fence, false),
                ];
            }

            if ($revOp->execution_status === 'RUNNING') {
                $now = $this->ppskService->authoritativeNow($conn);
                if ($revOp->lease_expires_at instanceof FrozenTime && $revOp->lease_expires_at > $now) {
                    $conn->rollback();

                    return $this->errorResult(
                        409,
                        'REVOCATION_CURRENTLY_RUNNING',
                        'Revocation operation currently has an active worker lease.'
                    );
                }
            }

            // Re-schedule unresolved work while preserving phase, confirmations, fences, and history.
            $revOp->execution_status = 'PENDING';
            $revOp->aggregate_status = 'PENDING';
            $revOp->next_retry_at = null;
            $revOp->worker_id = null;
            $revOp->lease_expires_at = null;
            if ((int)$revOp->retry_count >= (int)$revOp->max_retries) {
                $revOp->max_retries = (int)$revOp->retry_count + 3;
            }
            $revTable->saveOrFail($revOp);
            $conn->commit();

            $reloaded = $revTable->find()
                ->where(['operation_id' => $operationId])
                ->contain(['MduRevocationTargets'])
                ->first();

            return [
                'status' => 202,
                'body' => $this->ppskService->formatRevocationStatusResponse($reloaded, $fence, false),
            ];
        } catch (Throwable $e) {
            if ($conn->inTransaction()) {
                $conn->rollback();
            }
            throw $e;
        }
    }

    /**
     * Sweep eligible pending/due/expired-lease revocation operations.
     *
     * @return array<int, array>
     */
    public function processPendingOperations(string $workerId, int $limit = 20): array
    {
        /** @var Connection $conn */
        $conn = ConnectionManager::get('default');
        $now = $this->ppskService->authoritativeNow($conn);
        $revTable = TableRegistry::getTableLocator()->get('MduRevocationOperations');

        $candidates = $revTable->find()
            ->where([
                'OR' => [
                    ['execution_status' => 'PENDING'],
                    [
                        'execution_status IN' => ['RETRY_PENDING', 'WAITING'],
                        'OR' => [
                            ['next_retry_at IS' => null],
                            ['next_retry_at <=' => $now],
                        ],
                    ],
                    [
                        'execution_status' => 'RUNNING',
                        'lease_expires_at <' => $now,
                    ],
                ],
            ])
            ->order(['id' => 'ASC'])
            ->limit($limit)
            ->all();

        $results = [];
        foreach ($candidates as $candidate) {
            $results[] = $this->processOperation((string)$candidate->operation_id, $workerId);
        }

        return $results;
    }

    /**
     * Execute one full fenced worker pass for a single revocation operation.
     */
    public function processOperation(string $operationId, string $workerId): array
    {
        $claim = $this->acquireClaim($operationId, $workerId);
        if ($claim === null) {
            return ['operationId' => $operationId, 'claimed' => false];
        }

        $claimGen = (int)$claim->claim_generation;
        $revTable = TableRegistry::getTableLocator()->get('MduRevocationOperations');

        if ($claim->phase === 'PENDING' || $claim->phase === 'REVOKING_CREDENTIAL') {
            $fenceInstalled = $this->installFenceWithClaim($operationId, $workerId, $claimGen);
            if (!$fenceInstalled) {
                return ['operationId' => $operationId, 'claimed' => true, 'status' => 'fence_aborted_or_failed'];
            }
        }

        // Reload to check current phase/claim.
        $current = $revTable->find()->where(['operation_id' => $operationId])->first();
        if (!$current || $current->worker_id !== $workerId || (int)$current->claim_generation !== $claimGen) {
            return ['operationId' => $operationId, 'claimed' => true, 'status' => 'claim_lost'];
        }

        if ($current->phase === 'REVOKING_SESSIONS') {
            $this->executeSessionRevocationPhase($current, $workerId, $claimGen);
        }

        $final = $revTable->find()->where(['operation_id' => $operationId])->first();

        return [
            'operationId' => $operationId,
            'claimed' => true,
            'phase' => $final ? $final->phase : null,
            'executionStatus' => $final ? $final->execution_status : null,
            'aggregateStatus' => $final ? $final->aggregate_status : null,
        ];
    }

    /**
     * Re-open/invalidate coverage when an AP reconnects or topology/isolation evidence changes.
     */
    public function invalidateCoverageForNas(
        string $nasIdentifier,
        string $nasIp = '',
        string $reason = 'nas_reconnect_or_topology_change'
    ): int {
        $locator = TableRegistry::getTableLocator();
        $targetsTable = $locator->get('MduRevocationTargets');
        $revTable = $locator->get('MduRevocationOperations');

        $or = [];
        if ($nasIdentifier !== '') {
            $or[] = ['nasidentifier' => $nasIdentifier];
        }
        if ($nasIp !== '') {
            $or[] = ['nasipaddress' => $nasIp];
        }
        if ($or === []) {
            return 0;
        }

        $affectedOpIds = $targetsTable->find()
            ->select(['revocation_operation_id'])
            ->distinct(['revocation_operation_id'])
            ->where(['OR' => $or])
            ->all()
            ->extract('revocation_operation_id')
            ->toList();

        if ($affectedOpIds === []) {
            return 0;
        }

        $reopened = 0;
        /** @var Connection $conn */
        $conn = ConnectionManager::get('default');
        foreach ($affectedOpIds as $opId) {
            $conn->begin();
            $op = $revTable->find()->where(['operation_id' => $opId])->epilog('FOR UPDATE')->first();
            if (!$op) {
                $conn->rollback();
                continue;
            }
            // Mark matching offline/unconfirmed targets invalidated and reschedule unresolved work.
            $targetsTable->updateAll(
                ['evidence_invalidated' => 1, 'last_error' => $reason],
                ['revocation_operation_id' => $opId, 'OR' => $or, 'status !=' => 'CONFIRMED']
            );

            if ($op->execution_status === 'WAITING' || $op->execution_status === 'RETRY_PENDING') {
                $op->execution_status = 'PENDING';
                $op->next_retry_at = null;
                $revTable->saveOrFail($op);
                $reopened++;
            } elseif ($op->phase === 'COMPLETED' && $this->hasOpenSessionsForRevocation($op)) {
                // Newly discovered or unclosed sessions invalidate previous completion without clearing fence.
                $op->phase = 'REVOKING_SESSIONS';
                $op->execution_status = 'PENDING';
                $op->aggregate_status = 'PENDING';
                $op->evidence_valid = 0;
                $op->next_retry_at = null;
                $op->last_error = $reason;
                $revTable->saveOrFail($op);
                $reopened++;
            }
            $conn->commit();
        }

        return $reopened;
    }

    /**
     * Acquire exclusive fenced claim on an operation; releases nothing unless claim succeeds.
     */
    public function acquireClaim(string $operationId, string $workerId)
    {
        /** @var Connection $conn */
        $conn = ConnectionManager::get('default');
        $revTable = TableRegistry::getTableLocator()->get('MduRevocationOperations');
        $leaseSeconds = max(5, (int)Configure::read('Mdu.revocation.leaseSeconds', 60));

        $now = $this->ppskService->authoritativeNow($conn);
        $leaseUntil = $now->addSeconds($leaseSeconds);

        $affected = $conn->execute(
            "UPDATE mdu_revocation_operations
             SET execution_status = 'RUNNING',
                 worker_id = ?,
                 lease_expires_at = ?,
                 claim_generation = claim_generation + 1,
                 modified = ?
             WHERE operation_id = ?
               AND phase != 'COMPLETED'
               AND (
                   execution_status = 'PENDING'
                   OR (execution_status IN ('RETRY_PENDING', 'WAITING') AND (next_retry_at IS NULL OR next_retry_at <= ?))
                   OR (execution_status = 'RUNNING' AND lease_expires_at < ?)
               )",
            [
                $workerId,
                $leaseUntil->format('Y-m-d H:i:s.u'),
                $now->format('Y-m-d H:i:s.u'),
                $operationId,
                $now->format('Y-m-d H:i:s.u'),
                $now->format('Y-m-d H:i:s.u'),
            ]
        )->rowCount();

        if ($affected === 0) {
            return null;
        }

        return $revTable->find()
            ->where(['operation_id' => $operationId, 'worker_id' => $workerId])
            ->first();
    }

    private function runFenceInstallationStep(string $operationId, string $workerId): void
    {
        $claim = $this->acquireClaim($operationId, $workerId);
        if ($claim === null) {
            return;
        }
        $claimGen = (int)$claim->claim_generation;
        if ($this->installFenceWithClaim($operationId, $workerId, $claimGen)) {
            // Release back to PENDING in REVOKING_SESSIONS for async session enforcement worker.
            /** @var Connection $conn */
            $conn = ConnectionManager::get('default');
            $now = $this->ppskService->authoritativeNow($conn);
            $conn->execute(
                "UPDATE mdu_revocation_operations
                 SET execution_status = 'PENDING',
                     worker_id = NULL,
                     lease_expires_at = NULL,
                     modified = ?
                 WHERE operation_id = ?
                   AND worker_id = ?
                   AND claim_generation = ?
                   AND phase = 'REVOKING_SESSIONS'",
                [$now->format('Y-m-d H:i:s.u'), $operationId, $workerId, $claimGen]
            );
        }
    }

    private function installFenceWithClaim(string $operationId, string $workerId, int $claimGen): bool
    {
        /** @var Connection $conn */
        $conn = ConnectionManager::get('default');
        $locator = TableRegistry::getTableLocator();
        $revTable = $locator->get('MduRevocationOperations');
        $fencesTable = $locator->get('MduOccupancyFences');
        $credsTable = $locator->get('MduCredentials');
        $opsTable = $locator->get('MduPpskOperations');

        $conn->begin();
        try {
            $revOp = $revTable->find()
                ->where(['operation_id' => $operationId])
                ->epilog('FOR UPDATE')
                ->first();

            $now = $this->ppskService->authoritativeNow($conn);
            if (!$this->isClaimValid($revOp, $workerId, $claimGen, $now)) {
                $conn->rollback();

                return false;
            }

            if ($revOp->phase === 'REVOKING_SESSIONS' || $revOp->phase === 'COMPLETED') {
                $conn->commit();

                return true;
            }

            $revOp->phase = 'REVOKING_CREDENTIAL';
            $revTable->saveOrFail($revOp);

            $this->ppskService->acquireOccupancyFenceLock($conn, (string)$revOp->occupancy_id);
            $fence = $fencesTable->find()
                ->where(['occupancy_id' => $revOp->occupancy_id])
                ->epilog('FOR UPDATE')
                ->first();

            $credDisabled = false;
            $credAbsent = false;

            if ($revOp->revocation_scope === 'TERMINAL_OCCUPANCY') {
                if ($fence->authorization_state === 'AUTHORIZED'
                    && (int)$revOp->access_generation < (int)$fence->access_generation
                ) {
                    $this->transitionClaimToFailed(
                        $revTable,
                        $revOp,
                        'STALE_GENERATION: revocation generation is older than authorized fence.',
                        $now
                    );
                    $conn->commit();

                    return false;
                }

                $fence->authorization_state = 'REVOKED';
                $fence->access_generation = max((int)$fence->access_generation, (int)$revOp->access_generation);
                $fence->revoked_at = $fence->revoked_at ?? $now;
                $fence->revocation_operation_id = $fence->revocation_operation_id ?? $revOp->operation_id;
                $fence->active_credential_id = null;
                $fencesTable->saveOrFail($fence);

                $creds = $credsTable->find()
                    ->where(['occupancy_id' => $revOp->occupancy_id, 'status !=' => 'REVOKED'])
                    ->all();
                foreach ($creds as $cred) {
                    $this->ppskService->disableCredentialEntity($locator, $cred, $revOp->operation_id, $now, 'terminated');
                    $credDisabled = true;
                }
                if (!$credDisabled) {
                    $existingAny = $credsTable->find()->where(['occupancy_id' => $revOp->occupancy_id])->count();
                    $credAbsent = $existingAny === 0;
                    $credDisabled = $existingAny > 0;
                }
            } else {
                // CORRECTIVE_CREDENTIAL: fence/revoke only invalid credential/operation while occupancy remains non-terminal.
                $targetCreds = [];
                if (!empty($revOp->target_credential_ref)) {
                    $c = $credsTable->find()
                        ->where([
                            'occupancy_id' => $revOp->occupancy_id,
                            'credential_ref' => $revOp->target_credential_ref,
                        ])
                        ->first();
                    if ($c) {
                        $targetCreds[] = $c;
                    }
                } elseif (!empty($revOp->target_operation_id)) {
                    $targetCreds = $credsTable->find()
                        ->where([
                            'occupancy_id' => $revOp->occupancy_id,
                            'created_operation_id' => $revOp->target_operation_id,
                        ])
                        ->all()
                        ->toList();
                }

                foreach ($targetCreds as $cred) {
                    if ($cred->status !== 'REVOKED') {
                        $this->ppskService->disableCredentialEntity($locator, $cred, $revOp->operation_id, $now, 'suspended');
                    }
                    $credDisabled = true;
                    if ((int)$fence->active_credential_id === (int)$cred->id) {
                        $fence->active_credential_id = null;
                        $fencesTable->saveOrFail($fence);
                    }
                }
                if (!$credDisabled) {
                    $credAbsent = true;
                }

                // Fence any PENDING_UNKNOWN target operation so it can never later resolve as usable.
                if (!empty($revOp->target_operation_id)) {
                    $opsTable->updateAll(
                        [
                            'logical_result' => 'DEFINITIVE_FAILURE',
                            'error_code' => 'CORRECTIVELY_REVOKED',
                            'error_message' => 'Operation fenced by corrective revocation ' . $revOp->operation_id,
                        ],
                        [
                            'operation_id' => $revOp->target_operation_id,
                            'logical_result' => 'PENDING_UNKNOWN',
                        ]
                    );
                }
            }

            $revOp->fence_confirmed = 1;
            $revOp->fence_confirmed_at = $revOp->fence_confirmed_at ?? $now;
            $revOp->credential_disabled = $credDisabled ? 1 : 0;
            $revOp->credential_absent = $credAbsent ? 1 : 0;
            $revOp->phase = 'REVOKING_SESSIONS';
            $revTable->saveOrFail($revOp);

            $conn->commit();

            return true;
        } catch (Throwable $e) {
            if ($conn->inTransaction()) {
                $conn->rollback();
            }
            throw $e;
        }
    }

    private function executeSessionRevocationPhase($revOp, string $workerId, int $claimGen): void
    {
        /** @var Connection $conn */
        $conn = ConnectionManager::get('default');
        $locator = TableRegistry::getTableLocator();
        $revTable = $locator->get('MduRevocationOperations');
        $targetsTable = $locator->get('MduRevocationTargets');

        // Never dispatch session termination before durable fence confirmation.
        if (!(bool)$revOp->fence_confirmed) {
            return;
        }

        // 1. Discover any open sessions in radacct scoped strictly to the revoked credential(s).
        $this->discoverOpenSessionsForRevocation($revOp);

        $targets = $targetsTable->find()
            ->where(['revocation_operation_id' => $revOp->operation_id])
            ->order(['id' => 'ASC'])
            ->all();

        $hadRetryableFailure = false;
        $hadPermanentFailure = false;
        $hadWaiting = false;
        $lastError = null;

        foreach ($targets as $target) {
            if ($target->status === 'CONFIRMED' && !(bool)$target->evidence_invalidated) {
                continue;
            }

            // Verify worker lease & fencing before each external action.
            $now = $this->ppskService->authoritativeNow($conn);
            $freshOp = $revTable->find()->where(['operation_id' => $revOp->operation_id])->first();
            if (!$this->isClaimValid($freshOp, $workerId, $claimGen, $now)) {
                return;
            }

            // Safety check: ensure target username does NOT belong to a currently ACTIVE replacement credential.
            if ($this->isUsernameCurrentlyActiveCredential($target->username)) {
                $target->status = 'FAILED';
                $target->last_error = 'Safety abort: username belongs to an active replacement credential.';
                $targetsTable->saveOrFail($target);
                $hadPermanentFailure = true;
                $lastError = $target->last_error;
                continue;
            }

            $targetArr = $target->toArray();

            // Reconcile actual session state before dispatching/repeating disconnect.
            $verify = $this->executor->verifyEnforcement($targetArr);
            if ($verify['confirmed']) {
                $this->markTargetConfirmed($targetsTable, $target, $verify, $now);
                continue;
            }

            // If we already got Disconnect-ACK and are waiting for radacct stop / isolation verification:
            if ($target->status === 'DISCONNECT_SENT' && (bool)$target->disconnect_ack && !(bool)$target->evidence_invalidated) {
                $hadWaiting = true;
                $target->last_error = $verify['reason'];
                $targetsTable->saveOrFail($target);
                continue;
            }

            $endpoint = $this->executor->resolveEndpoint($targetArr);
            $target->delivery_method = (string)($endpoint['deliveryMethod'] ?? $target->delivery_method);
            $target->enforcement_endpoint = (string)($endpoint['endpoint'] ?? $target->enforcement_endpoint);

            if (empty($endpoint['reachable'])) {
                $target->status = 'WAITING_OFFLINE';
                $target->last_error = (string)($endpoint['reason'] ?? 'ap_offline_or_unreachable');
                $targetsTable->saveOrFail($target);
                $hadWaiting = true;
                $lastError = $target->last_error;
                continue;
            }

            $dispatch = $this->executor->dispatchDisconnect($targetArr, $endpoint);

            // Fence late external results: re-verify our worker claim is STILL active & not expired/superseded.
            $afterNow = $this->ppskService->authoritativeNow($conn);
            $freshAfter = $revTable->find()->where(['operation_id' => $revOp->operation_id])->first();
            if (!$this->isClaimValid($freshAfter, $workerId, $claimGen, $afterNow)) {
                return;
            }

            $target->attempt_count = (int)$target->attempt_count + 1;
            $target->evidence_invalidated = 0;

            if (!empty($dispatch['ack'])) {
                $target->disconnect_ack = 1;
                $target->status = 'DISCONNECT_SENT';
                $target->last_error = null;
                $target->evidence_json = json_encode($dispatch);
                $targetsTable->saveOrFail($target);

                // Re-check actual confirmation immediately (Disconnect-ACK alone is NOT complete!).
                $postVerify = $this->executor->verifyEnforcement($target->toArray());
                if ($postVerify['confirmed']) {
                    $this->markTargetConfirmed($targetsTable, $target, $postVerify, $afterNow);
                } else {
                    $hadWaiting = true;
                }
            } else {
                // Timeout, NAK, or transient error: reconcile before deciding retry.
                $reconcile = $this->executor->verifyEnforcement($target->toArray());
                if ($reconcile['confirmed']) {
                    $this->markTargetConfirmed($targetsTable, $target, $reconcile, $afterNow);
                    continue;
                }

                $err = (string)($dispatch['error'] ?? 'disconnect_failed');
                $target->last_error = $err;
                $target->evidence_json = json_encode($dispatch);

                if (empty($dispatch['retryable'])) {
                    $target->status = 'FAILED';
                    $targetsTable->saveOrFail($target);
                    $hadPermanentFailure = true;
                } else {
                    $target->status = 'PENDING';
                    $targetsTable->saveOrFail($target);
                    $hadRetryableFailure = true;
                }
                $lastError = $err;
            }
        }

        // Re-discover in case concurrent auth/roaming wrote a new open radacct row while disconnects ran.
        $newlyDiscovered = $this->discoverOpenSessionsForRevocation($revOp);
        if ($newlyDiscovered > 0) {
            $hadWaiting = true;
        }

        // Persist final state for this pass under strict worker claim fencing.
        $conn->begin();
        try {
            $lockedOp = $revTable->find()
                ->where(['operation_id' => $revOp->operation_id])
                ->epilog('FOR UPDATE')
                ->first();
            $now = $this->ppskService->authoritativeNow($conn);
            if (!$this->isClaimValid($lockedOp, $workerId, $claimGen, $now)) {
                $conn->rollback();

                return;
            }

            $allTargets = $targetsTable->find()
                ->where(['revocation_operation_id' => $lockedOp->operation_id])
                ->all()
                ->toList();

            $totalTargets = count($allTargets);
            $confirmedTargets = 0;
            foreach ($allTargets as $t) {
                if ($t->status === 'CONFIRMED' && !(bool)$t->evidence_invalidated) {
                    $confirmedTargets++;
                }
            }

            $lockedOp->sessions_discovered_count = $totalTargets;
            $lockedOp->sessions_confirmed_count = $confirmedTargets;
            $lockedOp->worker_id = null;
            $lockedOp->lease_expires_at = null;

            if ($hadPermanentFailure) {
                $this->transitionClaimToFailed($revTable, $lockedOp, $lastError ?? 'Permanent enforcement failure.', $now);
            } elseif ($hadRetryableFailure) {
                $nextRetryCount = (int)$lockedOp->retry_count + 1;
                $lockedOp->retry_count = $nextRetryCount;
                if ($nextRetryCount >= (int)$lockedOp->max_retries) {
                    $this->transitionClaimToFailed(
                        $revTable,
                        $lockedOp,
                        $lastError ?? 'Automatic retry limit exhausted.',
                        $now
                    );
                } else {
                    $lockedOp->execution_status = 'RETRY_PENDING';
                    $lockedOp->aggregate_status = 'PENDING';
                    $lockedOp->next_retry_at = $now->addSeconds($this->computeBackoffSeconds($nextRetryCount));
                    $this->appendError($lockedOp, $lastError ?? 'Retryable enforcement failure.', $now);
                    $revTable->saveOrFail($lockedOp);
                }
            } elseif ($hadWaiting || $confirmedTargets < $totalTargets) {
                $waitSeconds = max(1, (int)Configure::read('Mdu.revocation.waitingReconcileSeconds', 15));
                $lockedOp->execution_status = 'WAITING';
                $lockedOp->aggregate_status = 'PENDING';
                $lockedOp->next_retry_at = $now->addSeconds($waitSeconds);
                if ($lastError !== null) {
                    $this->appendError($lockedOp, $lastError, $now);
                }
                $revTable->saveOrFail($lockedOp);
            } else {
                // All discovered targets confirmed AND fence + credential disablement/absence verified.
                $lockedOp->phase = 'COMPLETED';
                $lockedOp->execution_status = 'SUCCEEDED';
                $lockedOp->aggregate_status = 'COMPLETED';
                $lockedOp->evidence_valid = 1;
                $lockedOp->next_retry_at = null;
                $lockedOp->completed_at = $now;
                $revTable->saveOrFail($lockedOp);
            }

            $conn->commit();
        } catch (Throwable $e) {
            if ($conn->inTransaction()) {
                $conn->rollback();
            }
            throw $e;
        }
    }

    private function discoverOpenSessionsForRevocation($revOp): int
    {
        $locator = TableRegistry::getTableLocator();
        $credsTable = $locator->get('MduCredentials');
        $radaccts = $locator->get('Radaccts');
        $targetsTable = $locator->get('MduRevocationTargets');

        $credQuery = $credsTable->find()->where(['occupancy_id' => $revOp->occupancy_id]);
        if ($revOp->revocation_scope === 'CORRECTIVE_CREDENTIAL') {
            if (!empty($revOp->target_credential_ref)) {
                $credQuery->where(['credential_ref' => $revOp->target_credential_ref]);
            } elseif (!empty($revOp->target_operation_id)) {
                $credQuery->where(['created_operation_id' => $revOp->target_operation_id]);
            } else {
                return 0;
            }
        }

        $creds = $credQuery->all()->toList();
        if ($creds === []) {
            return 0;
        }

        $usernamesToCredRef = [];
        foreach ($creds as $cred) {
            if ($cred->status === 'ACTIVE') {
                continue;
            }
            $usernamesToCredRef[$cred->username] = $cred->credential_ref;
        }
        if ($usernamesToCredRef === []) {
            return 0;
        }

        $openSessions = $radaccts->find()
            ->where([
                'Radaccts.username IN' => array_keys($usernamesToCredRef),
                'Radaccts.acctstoptime IS' => null,
            ])
            ->all();

        $inserted = 0;
        /** @var Connection $conn */
        $conn = ConnectionManager::get('default');
        foreach ($openSessions as $session) {
            $correlation = sprintf('radacct:%d:%s', (int)$session->radacctid, (string)$session->acctsessionid);
            $stmt = $conn->prepare(
                "INSERT IGNORE INTO mdu_revocation_targets
                 (revocation_operation_id, target_correlation, occupancy_id, credential_ref, radacctid,
                  username, acctsessionid, acctuniqueid, callingstationid, calledstationid,
                  nasidentifier, nasipaddress, operator_name, delivery_method, enforcement_endpoint,
                  status, created, modified)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'RADIUS_COA', '', 'PENDING', UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))"
            );
            $stmt->execute([
                $revOp->operation_id,
                $correlation,
                $revOp->occupancy_id,
                $usernamesToCredRef[$session->username] ?? null,
                (int)$session->radacctid,
                (string)$session->username,
                (string)$session->acctsessionid,
                (string)$session->acctuniqueid,
                (string)$session->callingstationid,
                (string)$session->calledstationid,
                (string)$session->nasidentifier,
                (string)$session->nasipaddress,
                (string)($session->operator_name ?? ''),
            ]);
            if ($stmt->rowCount() > 0) {
                $inserted++;
            }
        }

        return $inserted;
    }

    private function hasOpenSessionsForRevocation($revOp): bool
    {
        return $this->discoverOpenSessionsForRevocation($revOp) > 0;
    }

    private function isUsernameCurrentlyActiveCredential(string $username): bool
    {
        if ($username === '') {
            return false;
        }
        $count = TableRegistry::getTableLocator()->get('MduCredentials')->find()
            ->where(['username' => $username, 'status' => 'ACTIVE'])
            ->count();

        return $count > 0;
    }

    private function markTargetConfirmed($targetsTable, $target, array $verify, FrozenTime $now): void
    {
        $target->status = 'CONFIRMED';
        $target->session_closed_confirmed = !empty($verify['sessionClosed']) ? 1 : 0;
        $target->isolation_verified = !empty($verify['isolationVerified']) ? 1 : 0;
        $target->evidence_invalidated = 0;
        $target->last_error = null;
        $target->confirmed_at = $now;
        $target->evidence_json = json_encode($verify);
        $targetsTable->saveOrFail($target);
    }

    private function isClaimValid($revOp, string $workerId, int $claimGen, FrozenTime $now): bool
    {
        if (!$revOp) {
            return false;
        }
        if ($revOp->execution_status !== 'RUNNING') {
            return false;
        }
        if ($revOp->worker_id !== $workerId || (int)$revOp->claim_generation !== $claimGen) {
            return false;
        }
        if ($revOp->lease_expires_at instanceof FrozenTime && $revOp->lease_expires_at <= $now) {
            return false;
        }

        return true;
    }

    private function transitionClaimToFailed($revTable, $revOp, string $error, FrozenTime $now): void
    {
        $revOp->execution_status = 'FAILED';
        $revOp->aggregate_status = 'FAILED';
        $revOp->worker_id = null;
        $revOp->lease_expires_at = null;
        $revOp->next_retry_at = null;
        $this->appendError($revOp, $error, $now);
        $revTable->saveOrFail($revOp);
    }

    private function appendError($revOp, string $error, FrozenTime $now): void
    {
        $revOp->last_error = $error;
        $history = [];
        if (!empty($revOp->error_history_json)) {
            $decoded = json_decode((string)$revOp->error_history_json, true);
            if (is_array($decoded)) {
                $history = $decoded;
            }
        }
        $history[] = [
            'at' => $now->setTimezone('UTC')->format('Y-m-d\TH:i:s.u\Z'),
            'phase' => $revOp->phase,
            'error' => $error,
        ];
        if (count($history) > 50) {
            $history = array_slice($history, -50);
        }
        $revOp->error_history_json = json_encode($history);
    }

    private function computeBackoffSeconds(int $retryCount): int
    {
        $table = Configure::read('Mdu.revocation.retryBackoffSeconds', [5, 15, 30, 60, 120]);
        if (!is_array($table) || $table === []) {
            return 15;
        }
        $idx = min(max(0, $retryCount - 1), count($table) - 1);

        return max(1, (int)$table[$idx]);
    }

    private function parseRevokePayload(array $payload): array
    {
        $operationId = trim((string)($payload['operationId'] ?? ''));
        $occupancyId = trim((string)($payload['occupancyId'] ?? ''));
        $accessGeneration = $payload['accessGeneration'] ?? null;
        $scope = strtoupper(trim((string)($payload['scope'] ?? 'TERMINAL_OCCUPANCY')));
        $targetCredentialRef = isset($payload['targetCredentialRef']) ? trim((string)$payload['targetCredentialRef']) : null;
        $targetOperationId = isset($payload['targetOperationId']) ? trim((string)$payload['targetOperationId']) : null;
        $reason = trim((string)($payload['reason'] ?? ''));

        if ($operationId === '' || strlen($operationId) > 128) {
            return ['valid' => false, 'errorCode' => 'INVALID_OPERATION_ID', 'message' => 'operationId is required (max 128 chars).'];
        }
        if ($occupancyId === '' || strlen($occupancyId) > 128) {
            return ['valid' => false, 'errorCode' => 'INVALID_OCCUPANCY_ID', 'message' => 'occupancyId is required (max 128 chars).'];
        }
        if (!is_numeric($accessGeneration) || (int)$accessGeneration < 1) {
            return ['valid' => false, 'errorCode' => 'INVALID_ACCESS_GENERATION', 'message' => 'accessGeneration must be a positive integer.'];
        }
        if (!in_array($scope, ['TERMINAL_OCCUPANCY', 'CORRECTIVE_CREDENTIAL'], true)) {
            return ['valid' => false, 'errorCode' => 'INVALID_REVOCATION_SCOPE', 'message' => 'scope must be TERMINAL_OCCUPANCY or CORRECTIVE_CREDENTIAL.'];
        }
        if ($scope === 'CORRECTIVE_CREDENTIAL' && ($targetCredentialRef === null || $targetCredentialRef === '') && ($targetOperationId === null || $targetOperationId === '')) {
            return [
                'valid' => false,
                'errorCode' => 'MISSING_CORRECTIVE_TARGET',
                'message' => 'CORRECTIVE_CREDENTIAL revocation requires targetCredentialRef or targetOperationId.',
            ];
        }

        return [
            'valid' => true,
            'data' => [
                'operationId' => $operationId,
                'occupancyId' => $occupancyId,
                'accessGeneration' => (int)$accessGeneration,
                'scope' => $scope,
                'targetCredentialRef' => $targetCredentialRef !== '' ? $targetCredentialRef : null,
                'targetOperationId' => $targetOperationId !== '' ? $targetOperationId : null,
                'reason' => $reason,
            ],
        ];
    }

    private function errorResult(int $status, string $errorCode, string $message): array
    {
        return [
            'status' => $status,
            'body' => [
                'success' => false,
                'logicalResult' => $status === 409 ? 'CONFLICT' : 'REJECTED',
                'errorCode' => $errorCode,
                'message' => $message,
            ],
        ];
    }
}
