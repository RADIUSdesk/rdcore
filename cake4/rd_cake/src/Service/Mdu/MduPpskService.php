<?php
declare(strict_types=1);

namespace App\Service\Mdu;

use Cake\Core\Configure;
use Cake\Database\Connection;
use Cake\Datasource\ConnectionManager;
use Cake\I18n\FrozenTime;
use Cake\ORM\TableRegistry;
use Cake\Utility\Text;
use DateTimeZone;
use Throwable;

/**
 * Core domain service for MDU occupancy-scoped PPSK lifecycle:
 * - Idempotent atomic create/ensure-active (MDU-RAD-01..05, 09)
 * - Authorized replacement (MDU-RAD-02, 06)
 * - Read-only operation reconciliation/status (MDU-RAD-07)
 * - Active-only secret retrieval (MDU-RAD-08)
 */
class MduPpskService
{
    private MduSecretCipher $cipher;
    /** @var callable|null */
    private $clockProvider;

    public function __construct(?MduSecretCipher $cipher = null, ?callable $clockProvider = null)
    {
        $this->cipher = $cipher ?? new MduSecretCipher();
        $this->clockProvider = $clockProvider;
    }

    /**
     * Atomically create or confirm an active occupancy PPSK credential.
     *
     * @return array{status:int,body:array}
     */
    public function ensureActive(array $payload, ?array $clientContext = null): array
    {
        return $this->executeCredentialMutation('ENSURE_ACTIVE', $payload, $clientContext);
    }

    /**
     * Atomically replace an active credential for a non-revoked eligible occupancy.
     *
     * @return array{status:int,body:array}
     */
    public function replace(array $payload, ?array $clientContext = null): array
    {
        return $this->executeCredentialMutation('REPLACE', $payload, $clientContext);
    }

    /**
     * Read-only lookup of operation outcome/evidence and separate current credential/fence status.
     * Never creates, reactivates, or mutates credentials and never discloses plaintext PPSKs.
     *
     * @return array{status:int,body:array}
     */
    public function getOperationStatus(string $operationId, array $options = [], ?array $clientContext = null): array
    {
        $operationId = trim($operationId);
        if ($operationId === '') {
            return $this->errorResult(400, 'INVALID_REQUEST', 'operationId is required.');
        }

        $locator = TableRegistry::getTableLocator();
        $opsTable = $locator->get('MduPpskOperations');
        $revTable = $locator->get('MduRevocationOperations');

        $op = $opsTable->find()->where(['MduPpskOperations.operation_id' => $operationId])->first();
        if ($op) {
            if ($clientContext !== null) {
                $realm = $locator->get('Realms')->find()->where(['Realms.id' => $op->realm_id])->first();
                $scopeErr = (new MduServiceAuth())->checkTenantScope(
                    $clientContext,
                    (int)$op->realm_id,
                    $realm ? (int)$realm->cloud_id : null
                );
                if ($scopeErr !== null) {
                    return $this->errorResult($scopeErr['status'], $scopeErr['errorCode'], $scopeErr['message']);
                }
            }

            return [
                'status' => 200,
                'body' => $this->formatPpskOperationResponse($op),
            ];
        }

        $revOp = $revTable->find()
            ->where(['MduRevocationOperations.operation_id' => $operationId])
            ->contain(['MduRevocationTargets'])
            ->first();
        if ($revOp) {
            $includeDiagnostics = !empty($options['diagnostics']);
            $fence = $locator->get('MduOccupancyFences')->find()
                ->where(['occupancy_id' => $revOp->occupancy_id])
                ->first();
            if ($clientContext !== null && $fence && $fence->realm_id !== null) {
                $realm = $locator->get('Realms')->find()->where(['Realms.id' => $fence->realm_id])->first();
                $scopeErr = (new MduServiceAuth())->checkTenantScope(
                    $clientContext,
                    (int)$fence->realm_id,
                    $realm ? (int)$realm->cloud_id : null
                );
                if ($scopeErr !== null) {
                    return $this->errorResult($scopeErr['status'], $scopeErr['errorCode'], $scopeErr['message']);
                }
            }

            return [
                'status' => 200,
                'body' => $this->formatRevocationStatusResponse($revOp, $fence, $includeDiagnostics),
            ];
        }

        // Missing record is not proof of absence or success (MDU-RAD-07).
        $body = [
            'success' => false,
            'operationId' => $operationId,
            'operationFound' => false,
            'logicalResult' => 'NOT_FOUND_UNCONFIRMED',
            'authoritativeAbsence' => false,
            'message' => 'Operation record not found; missing evidence is not proof of absence or success.',
        ];

        $occupancyId = trim((string)($options['occupancyId'] ?? ''));
        if ($occupancyId !== '') {
            $body['currentStatus'] = $this->readCurrentOccupancyStatus($occupancyId);
        }

        return [
            'status' => 404,
            'body' => $body,
        ];
    }

    /**
     * Retrieve plaintext PPSK only when the credential and occupancy fence are currently active/authorized.
     *
     * @return array{status:int,body:array}
     */
    public function getCredentialSecret(string $credentialRef, ?array $clientContext = null): array
    {
        $credentialRef = trim($credentialRef);
        if ($credentialRef === '') {
            return $this->errorResult(400, 'INVALID_REQUEST', 'credentialRef is required.');
        }

        $locator = TableRegistry::getTableLocator();
        $cred = $locator->get('MduCredentials')->find()
            ->where(['MduCredentials.credential_ref' => $credentialRef])
            ->contain(['PermanentUsers', 'Realms'])
            ->first();

        if (!$cred) {
            return $this->errorResult(404, 'CREDENTIAL_NOT_FOUND', 'Credential reference was not found.');
        }

        if ($clientContext !== null) {
            $scopeErr = (new MduServiceAuth())->checkTenantScope(
                $clientContext,
                (int)$cred->realm_id,
                $cred->realm ? (int)$cred->realm->cloud_id : null
            );
            if ($scopeErr !== null) {
                return $this->errorResult($scopeErr['status'], $scopeErr['errorCode'], $scopeErr['message']);
            }
        }

        $fence = $locator->get('MduOccupancyFences')->find()
            ->where(['occupancy_id' => $cred->occupancy_id])
            ->first();

        $puActive = $cred->permanent_user && (int)$cred->permanent_user->active === 1;
        $fenceAuthorized = $fence && $fence->authorization_state === 'AUTHORIZED';

        if ($cred->status !== 'ACTIVE' || !$puActive || !$fenceAuthorized || $cred->ppsk_ciphertext === '') {
            return $this->errorResult(
                409,
                'CREDENTIAL_NOT_ACTIVE',
                'Credential is disabled or revoked and its secret cannot be disclosed.'
            );
        }

        $aad = $cred->credential_ref . '|' . $cred->occupancy_id;
        $ppsk = $this->cipher->decrypt($cred->ppsk_ciphertext, $cred->ppsk_iv, $cred->ppsk_tag, $aad);

        return [
            'status' => 200,
            'body' => [
                'success' => true,
                'credentialRef' => $cred->credential_ref,
                'occupancyId' => $cred->occupancy_id,
                'accessGeneration' => (int)$cred->access_generation,
                'realmId' => (int)$cred->realm_id,
                'vlan' => (int)$cred->vlan,
                'ppsk' => $ppsk,
            ],
        ];
    }

    /**
     * Format a durable revocation operation status payload for GET /operations/{operationId} and POST /revoke.
     */
    public function formatRevocationStatusResponse($revOp, $fence = null, bool $includeDiagnostics = false): array
    {
        $locator = TableRegistry::getTableLocator();
        if ($fence === null) {
            $fence = $locator->get('MduOccupancyFences')->find()
                ->where(['occupancy_id' => $revOp->occupancy_id])
                ->first();
        }

        $targets = $revOp->mdu_revocation_targets ?? $locator->get('MduRevocationTargets')->find()
            ->where(['revocation_operation_id' => $revOp->operation_id])
            ->all()
            ->toArray();

        $counts = [
            'total' => 0,
            'confirmed' => 0,
            'waitingOffline' => 0,
            'disconnectSent' => 0,
            'pending' => 0,
            'failed' => 0,
        ];
        $diagTargets = [];
        foreach ($targets as $t) {
            $counts['total']++;
            if ($t->status === 'CONFIRMED') {
                $counts['confirmed']++;
            } elseif ($t->status === 'WAITING_OFFLINE') {
                $counts['waitingOffline']++;
            } elseif ($t->status === 'DISCONNECT_SENT') {
                $counts['disconnectSent']++;
            } elseif ($t->status === 'FAILED') {
                $counts['failed']++;
            } else {
                $counts['pending']++;
            }

            if ($includeDiagnostics) {
                $diagTargets[] = [
                    'targetCorrelation' => $t->target_correlation,
                    'username' => $t->username,
                    'acctSessionId' => $t->acctsessionid,
                    'callingStationId' => $t->callingstationid,
                    'nasIdentifier' => $t->nasidentifier,
                    'nasIpAddress' => $t->nasipaddress,
                    'deliveryMethod' => $t->delivery_method,
                    'enforcementEndpoint' => $t->enforcement_endpoint,
                    'status' => $t->status,
                    'disconnectAck' => (bool)$t->disconnect_ack,
                    'sessionClosedConfirmed' => (bool)$t->session_closed_confirmed,
                    'isolationVerified' => (bool)$t->isolation_verified,
                    'evidenceInvalidated' => (bool)$t->evidence_invalidated,
                    'attemptCount' => (int)$t->attempt_count,
                    'lastError' => $t->last_error,
                    'confirmedAt' => $this->formatTime($t->confirmed_at),
                ];
            }
        }

        $body = [
            'success' => true,
            'operationId' => $revOp->operation_id,
            'operationKind' => 'REVOCATION',
            'revocationScope' => $revOp->revocation_scope,
            'occupancyId' => $revOp->occupancy_id,
            'accessGeneration' => (int)$revOp->access_generation,
            'aggregateStatus' => $revOp->aggregate_status,
            'fenceConfirmation' => [
                'fenceConfirmed' => (bool)$revOp->fence_confirmed,
                'fenceConfirmedAt' => $this->formatTime($revOp->fence_confirmed_at),
                'credentialDisabled' => (bool)$revOp->credential_disabled,
                'credentialAbsent' => (bool)$revOp->credential_absent,
            ],
            'execution' => [
                'phase' => $revOp->phase,
                'executionStatus' => $revOp->execution_status,
                'evidenceValid' => (bool)$revOp->evidence_valid,
                'retryCount' => (int)$revOp->retry_count,
                'maxRetries' => (int)$revOp->max_retries,
                'nextRetryAt' => $this->formatTime($revOp->next_retry_at),
                'lastError' => $revOp->last_error,
                'completedAt' => $this->formatTime($revOp->completed_at),
            ],
            'targetsSummary' => $counts,
            'currentStatus' => $this->readCurrentOccupancyStatus((string)$revOp->occupancy_id, $fence),
        ];

        if ($includeDiagnostics) {
            $body['diagnostics'] = [
                'errorHistory' => $this->decodeJson($revOp->error_history_json) ?? [],
                'details' => $this->decodeJson($revOp->diagnostics_json) ?? [],
                'targets' => $diagTargets,
            ];
        }

        return $body;
    }

    /**
     * Read current credential/fence status separately from historical operation outcome.
     */
    public function readCurrentOccupancyStatus(string $occupancyId, $fence = null): array
    {
        $locator = TableRegistry::getTableLocator();
        if ($fence === null) {
            $fence = $locator->get('MduOccupancyFences')->find()
                ->where(['occupancy_id' => $occupancyId])
                ->first();
        }

        $cred = $locator->get('MduCredentials')->find()
            ->where(['MduCredentials.occupancy_id' => $occupancyId])
            ->order(['MduCredentials.id' => 'DESC'])
            ->contain(['PermanentUsers'])
            ->first();

        return [
            'occupancyId' => $occupancyId,
            'authorizationState' => $fence ? $fence->authorization_state : 'ABSENT',
            'accessGeneration' => $fence ? (int)$fence->access_generation : 0,
            'revokedAt' => $fence ? $this->formatTime($fence->revoked_at) : null,
            'revocationOperationId' => $fence ? $fence->revocation_operation_id : null,
            'credentialRef' => $cred ? $cred->credential_ref : null,
            'credentialStatus' => $cred ? $cred->status : 'ABSENT',
            'permanentUserActive' => ($cred && $cred->permanent_user) ? ((int)$cred->permanent_user->active === 1) : null,
            'vlan' => $cred ? (int)$cred->vlan : ($fence && $fence->vlan !== null ? (int)$fence->vlan : null),
        ];
    }

    /**
     * @return array{status:int,body:array}
     */
    private function executeCredentialMutation(string $operationType, array $payload, ?array $clientContext): array
    {
        $parsed = $this->parseMutationPayload($operationType, $payload);
        if (!$parsed['valid']) {
            return $this->errorResult(400, $parsed['errorCode'], $parsed['message']);
        }
        $input = $parsed['data'];

        /** @var Connection $conn */
        $conn = ConnectionManager::get('default');
        $locator = TableRegistry::getTableLocator();
        $realmsTable = $locator->get('Realms');
        $realmVlansTable = $locator->get('RealmVlans');
        $opsTable = $locator->get('MduPpskOperations');
        $fencesTable = $locator->get('MduOccupancyFences');
        $credsTable = $locator->get('MduCredentials');
        $puTable = $locator->get('PermanentUsers');
        $revTable = $locator->get('MduRevocationOperations');

        // Resolve realm outside or inside tx; check tenant scope first.
        $realm = $this->resolveRealm($realmsTable, $input['realmId'], $input['realmName']);
        if (!$realm) {
            return $this->errorResult(422, 'REALM_NOT_FOUND', 'Target realm does not exist.');
        }

        if ($clientContext !== null) {
            $scopeErr = (new MduServiceAuth())->checkTenantScope(
                $clientContext,
                (int)$realm->id,
                $realm->cloud_id !== null ? (int)$realm->cloud_id : null
            );
            if ($scopeErr !== null) {
                return $this->errorResult($scopeErr['status'], $scopeErr['errorCode'], $scopeErr['message']);
            }
        }

        $realmVlan = $this->resolveRealmVlan($realmVlansTable, (int)$realm->id, $input['realmVlanId'], $input['vlan']);
        if (!$realmVlan) {
            return $this->errorResult(422, 'VLAN_NOT_FOUND', 'Target apartment VLAN does not exist in realm.');
        }

        $intentHash = $this->buildIntentHash($operationType, $input, (int)$realm->id, (int)$realmVlan->id, (int)$realmVlan->vlan);

        $conn->begin();
        try {
            // 1. Check matching replay / conflicting operationId BEFORE mutation-only guards.
            $existingOp = $opsTable->find()
                ->where(['operation_id' => $input['operationId']])
                ->epilog('FOR UPDATE')
                ->first();

            if ($existingOp) {
                if (!hash_equals((string)$existingOp->request_intent_hash, $intentHash)) {
                    $conn->rollback();

                    return $this->errorResult(
                        409,
                        'OPERATION_INTENT_MISMATCH',
                        'operationId was already used with a different immutable authorization/request intent.'
                    );
                }

                $response = $this->formatPpskOperationResponse($existingOp);
                $status = (int)$existingOp->http_status;
                if ($status === 201) {
                    $status = 200;
                }
                $conn->commit();

                return ['status' => $status, 'body' => $response];
            }

            // 2. Atomically establish and lock occupancy fence row (prevents absent-row create/revoke races).
            $this->acquireOccupancyFenceLock($conn, $input['occupancyId']);
            $fence = $fencesTable->find()
                ->where(['occupancy_id' => $input['occupancyId']])
                ->epilog('FOR UPDATE')
                ->first();

            $authoritativeNow = $this->authoritativeNow($conn);

            // 3. Terminal revocation fence check (never reopen even with higher generation).
            if ($fence->authorization_state === 'REVOKED') {
                return $this->recordFailureAndCommit(
                    $conn,
                    $opsTable,
                    $operationType,
                    $input,
                    $realm,
                    $realmVlan,
                    $intentHash,
                    $authoritativeNow,
                    'REJECTED',
                    409,
                    'OCCUPANCY_REVOKED',
                    'Occupancy authorization has been terminally revoked.'
                );
            }

            // 4. Stale accessGeneration check.
            if ($fence->authorization_state === 'AUTHORIZED' && $input['accessGeneration'] < (int)$fence->access_generation) {
                return $this->recordFailureAndCommit(
                    $conn,
                    $opsTable,
                    $operationType,
                    $input,
                    $realm,
                    $realmVlan,
                    $intentHash,
                    $authoritativeNow,
                    'REJECTED',
                    409,
                    'STALE_GENERATION',
                    'Incoming accessGeneration is older than the current occupancy fence generation.'
                );
            }

            // 5. Superseding effective Billing resourceVersion check (MDU-RAD-03).
            if ($fence->latest_resource_version !== null && $input['billingResourceVersion'] < (int)$fence->latest_resource_version) {
                return $this->recordFailureAndCommit(
                    $conn,
                    $opsTable,
                    $operationType,
                    $input,
                    $realm,
                    $realmVlan,
                    $intentHash,
                    $authoritativeNow,
                    'REJECTED',
                    409,
                    'SUPERSEDED_AUTHORIZATION',
                    'Billing resourceVersion has been superseded by a newer effective authorization.'
                );
            }
            if ($input['knownSupersedingResourceVersion'] !== null
                && $input['billingResourceVersion'] < $input['knownSupersedingResourceVersion']
            ) {
                return $this->recordFailureAndCommit(
                    $conn,
                    $opsTable,
                    $operationType,
                    $input,
                    $realm,
                    $realmVlan,
                    $intentHash,
                    $authoritativeNow,
                    'REJECTED',
                    409,
                    'SUPERSEDED_AUTHORIZATION',
                    'Billing resourceVersion is superseded by knownSupersedingResourceVersion.'
                );
            }

            // 6. Gateway policy application and isolation verification evidence (MDU-RAD-01, MDU-RAD-03).
            if (!$input['gatewayApplied'] || !$input['isolationVerified']) {
                return $this->recordFailureAndCommit(
                    $conn,
                    $opsTable,
                    $operationType,
                    $input,
                    $realm,
                    $realmVlan,
                    $intentHash,
                    $authoritativeNow,
                    'REJECTED',
                    422,
                    'GATEWAY_POLICY_UNCONFIRMED',
                    'Confirmed applied gateway policy and verified isolation evidence are required before PPSK creation.'
                );
            }

            // 7. Reliable mutation-boundary deadline enforcement (MDU-RAD-03, AC-RAD-13).
            if ($input['accessValidUntil'] === null) {
                return $this->recordFailureAndCommit(
                    $conn,
                    $opsTable,
                    $operationType,
                    $input,
                    $realm,
                    $realmVlan,
                    $intentHash,
                    $authoritativeNow,
                    'DEFINITIVE_FAILURE',
                    422,
                    'INVALID_DEADLINE',
                    'accessValidUntil timestamp is invalid.'
                );
            }
            if ($authoritativeNow >= $input['accessValidUntil']) {
                return $this->recordFailureAndCommit(
                    $conn,
                    $opsTable,
                    $operationType,
                    $input,
                    $realm,
                    $realmVlan,
                    $intentHash,
                    $authoritativeNow,
                    'DEFINITIVE_FAILURE',
                    422,
                    'CREATION_DEADLINE_EXPIRED',
                    'Initial credential creation authorization deadline (accessValidUntil) has expired.'
                );
            }

            // 8. Do not create a competing credential while an uncertain operation or unresolved revocation exists.
            $pendingUnknown = $opsTable->find()
                ->where([
                    'occupancy_id' => $input['occupancyId'],
                    'logical_result' => 'PENDING_UNKNOWN',
                    'operation_id !=' => $input['operationId'],
                ])
                ->first();
            if ($pendingUnknown) {
                return $this->recordFailureAndCommit(
                    $conn,
                    $opsTable,
                    $operationType,
                    $input,
                    $realm,
                    $realmVlan,
                    $intentHash,
                    $authoritativeNow,
                    'REJECTED',
                    409,
                    'PENDING_OPERATION_IN_FLIGHT',
                    'Cannot start a new credential operation while an uncertain operation exists for this occupancy.'
                );
            }

            $unresolvedRevocation = $revTable->find()
                ->where([
                    'occupancy_id' => $input['occupancyId'],
                    'aggregate_status !=' => 'COMPLETED',
                ])
                ->first();
            if ($unresolvedRevocation) {
                return $this->recordFailureAndCommit(
                    $conn,
                    $opsTable,
                    $operationType,
                    $input,
                    $realm,
                    $realmVlan,
                    $intentHash,
                    $authoritativeNow,
                    'REJECTED',
                    409,
                    'REVOCATION_UNRESOLVED',
                    'Unresolved revocation/corrective enforcement must complete before provisioning.'
                );
            }

            // 9. Handle existing active credential on this occupancy.
            $existingActiveCred = $credsTable->find()
                ->where(['occupancy_id' => $input['occupancyId'], 'status' => 'ACTIVE'])
                ->epilog('FOR UPDATE')
                ->first();

            if ($operationType === 'ENSURE_ACTIVE' && $existingActiveCred) {
                if ((int)$existingActiveCred->realm_id === (int)$realm->id
                    && (int)$existingActiveCred->realm_vlan_id === (int)$realmVlan->id
                ) {
                    $op = $this->persistOperationRecord($opsTable, [
                        'operation_id' => $input['operationId'],
                        'operation_type' => $operationType,
                        'occupancy_id' => $input['occupancyId'],
                        'access_generation' => $input['accessGeneration'],
                        'realm_id' => (int)$realm->id,
                        'realm_vlan_id' => (int)$realmVlan->id,
                        'vlan' => (int)$realmVlan->vlan,
                        'billing_resource_version' => $input['billingResourceVersion'],
                        'access_valid_until' => $input['accessValidUntil'],
                        'gateway_policy_ref' => $input['gatewayPolicyRef'],
                        'gateway_applied_at' => $input['gatewayAppliedAt'],
                        'gateway_evidence_hash' => $input['gatewayEvidenceHash'],
                        'request_intent_hash' => $intentHash,
                        'logical_result' => 'SUCCEEDED',
                        'http_status' => 200,
                        'credential_id' => (int)$existingActiveCred->id,
                        'credential_ref' => $existingActiveCred->credential_ref,
                        'committed_at' => $authoritativeNow,
                        'evidence_json' => json_encode([
                            'existingCredentialReturned' => true,
                            'originalCreationOperationId' => $existingActiveCred->created_operation_id,
                            'authoritativeCommitTime' => $this->formatTime($authoritativeNow),
                            'gatewayPolicyRef' => $input['gatewayPolicyRef'],
                            'gatewayAppliedAt' => $this->formatTime($input['gatewayAppliedAt']),
                            'isolationVerified' => true,
                        ]),
                    ]);

                    $fence->access_generation = max((int)$fence->access_generation, $input['accessGeneration']);
                    $fence->latest_resource_version = max(
                        (int)($fence->latest_resource_version ?? 0),
                        $input['billingResourceVersion']
                    );
                    $fencesTable->saveOrFail($fence);

                    $conn->commit();
                    $body = $this->formatPpskOperationResponse($op, $fence, $existingActiveCred);
                    $body['existingCredential'] = true;

                    return ['status' => 200, 'body' => $body];
                }

                return $this->recordFailureAndCommit(
                    $conn,
                    $opsTable,
                    $operationType,
                    $input,
                    $realm,
                    $realmVlan,
                    $intentHash,
                    $authoritativeNow,
                    'REJECTED',
                    409,
                    'CREDENTIAL_ALREADY_EXISTS_CONFLICT',
                    'An active credential with a different realm/VLAN binding already exists for this occupancy.'
                );
            }

            // 10. For authorized REPLACE, disable the prior active credential and schedule scoped session cleanup if open sessions exist.
            $oldReplacedCred = null;
            if ($operationType === 'REPLACE' && $existingActiveCred) {
                $oldReplacedCred = $existingActiveCred;
                $this->disableCredentialEntity($locator, $existingActiveCred, $input['operationId'], $authoritativeNow, 'terminated');
                $fence->active_credential_id = null;
                $fencesTable->saveOrFail($fence);
            }

            // 11. Provision PermanentUser + MduCredential + Fence + Operation Outcome atomically.
            $profile = $this->resolveProfile($locator, $realm, $input['profileId'], $input['profileName']);
            $ppskPlain = $this->resolveOrGeneratePpsk($puTable, (int)$realm->id, $input['requestedPpsk']);
            $username = $this->generateUniqueUsername($puTable);
            $credRef = 'cred_' . Text::uuid();
            $randomPassword = $this->cipher->generatePassword();

            $puEntity = $puTable->newEntity([
                'username' => $username,
                'password' => $randomPassword,
                'token' => '',
                'name' => 'MDU',
                'surname' => substr($input['occupancyId'], 0, 50),
                'address' => '',
                'phone' => '',
                'email' => '',
                'auth_type' => 'sql',
                'active' => 1,
                'admin_state' => 'active',
                'realm_id' => (int)$realm->id,
                'realm' => (string)$realm->name,
                'profile_id' => $profile ? (int)$profile->id : null,
                'profile' => $profile ? (string)$profile->name : '',
                'realm_vlan_id' => (int)$realmVlan->id,
                'cloud_id' => $realm->cloud_id !== null ? (int)$realm->cloud_id : null,
                'ppsk' => $ppskPlain,
                'session_limit' => $input['sessionLimit'],
                'track_auth' => 0,
                'track_acct' => 1,
            ]);
            $puTable->saveOrFail($puEntity);

            $encrypted = $this->cipher->encrypt($ppskPlain, $credRef . '|' . $input['occupancyId']);
            $credEntity = $credsTable->newEntity([
                'credential_ref' => $credRef,
                'occupancy_id' => $input['occupancyId'],
                'active_occupancy_guard' => $input['occupancyId'],
                'access_generation' => $input['accessGeneration'],
                'realm_id' => (int)$realm->id,
                'realm_vlan_id' => (int)$realmVlan->id,
                'vlan' => (int)$realmVlan->vlan,
                'permanent_user_id' => (int)$puEntity->id,
                'username' => $username,
                'status' => 'ACTIVE',
                'ppsk_ciphertext' => $encrypted['ciphertext'],
                'ppsk_iv' => $encrypted['iv'],
                'ppsk_tag' => $encrypted['tag'],
                'ppsk_hmac' => $encrypted['hmac'],
                'created_operation_id' => $input['operationId'],
            ]);
            $credsTable->saveOrFail($credEntity);

            $fence->authorization_state = 'AUTHORIZED';
            $fence->access_generation = $input['accessGeneration'];
            $fence->realm_id = (int)$realm->id;
            $fence->realm_vlan_id = (int)$realmVlan->id;
            $fence->vlan = (int)$realmVlan->vlan;
            $fence->active_credential_id = (int)$credEntity->id;
            $fence->latest_resource_version = max(
                (int)($fence->latest_resource_version ?? 0),
                $input['billingResourceVersion']
            );
            $fencesTable->saveOrFail($fence);

            $op = $this->persistOperationRecord($opsTable, [
                'operation_id' => $input['operationId'],
                'operation_type' => $operationType,
                'occupancy_id' => $input['occupancyId'],
                'access_generation' => $input['accessGeneration'],
                'realm_id' => (int)$realm->id,
                'realm_vlan_id' => (int)$realmVlan->id,
                'vlan' => (int)$realmVlan->vlan,
                'billing_resource_version' => $input['billingResourceVersion'],
                'access_valid_until' => $input['accessValidUntil'],
                'gateway_policy_ref' => $input['gatewayPolicyRef'],
                'gateway_applied_at' => $input['gatewayAppliedAt'],
                'gateway_evidence_hash' => $input['gatewayEvidenceHash'],
                'request_intent_hash' => $intentHash,
                'logical_result' => 'SUCCEEDED',
                'http_status' => 201,
                'credential_id' => (int)$credEntity->id,
                'credential_ref' => $credRef,
                'committed_at' => $authoritativeNow,
                'evidence_json' => json_encode([
                    'authoritativeCommitTime' => $this->formatTime($authoritativeNow),
                    'gatewayPolicyRef' => $input['gatewayPolicyRef'],
                    'gatewayAppliedAt' => $this->formatTime($input['gatewayAppliedAt']),
                    'isolationVerified' => true,
                    'replacedCredentialRef' => $oldReplacedCred ? $oldReplacedCred->credential_ref : null,
                ]),
            ]);

            $conn->commit();
        } catch (Throwable $e) {
            if ($conn->inTransaction()) {
                $conn->rollback();
            }
            throw $e;
        }

        // If REPLACE disabled a prior credential that has open RADIUS sessions, enqueue scoped cleanup for the old credential only.
        $cleanupRevocationOpId = null;
        if ($oldReplacedCred !== null) {
            $openSessions = $locator->get('Radaccts')->find()
                ->where(['username' => $oldReplacedCred->username, 'acctstoptime IS' => null])
                ->count();
            if ($openSessions > 0) {
                $revService = new MduRevocationService();
                $revResult = $revService->initiateRevocation([
                    'operationId' => 'replace-cleanup:' . $input['operationId'],
                    'occupancyId' => $input['occupancyId'],
                    'accessGeneration' => $input['accessGeneration'],
                    'scope' => 'CORRECTIVE_CREDENTIAL',
                    'targetCredentialRef' => $oldReplacedCred->credential_ref,
                    'reason' => 'Disconnect sessions for replaced credential',
                ]);
                $cleanupRevocationOpId = $revResult['body']['operationId'] ?? null;
            }
        }

        $body = $this->formatPpskOperationResponse($op, $fence, $credEntity);
        // Secret returned only upon initial authorized creation while active (never on status/replay).
        $body['ppsk'] = $ppskPlain;
        if ($cleanupRevocationOpId !== null) {
            $body['priorCredentialCleanupOperationId'] = $cleanupRevocationOpId;
        }

        return ['status' => 201, 'body' => $body];
    }

    /**
     * Disable a credential and its underlying PermanentUser + PMKs cleanly inside an active transaction.
     */
    public function disableCredentialEntity($locator, $cred, string $revocationOpId, FrozenTime $now, string $adminState = 'terminated'): void
    {
        $puTable = $locator->get('PermanentUsers');
        $credsTable = $locator->get('MduCredentials');

        $pu = $puTable->find()->where(['PermanentUsers.id' => $cred->permanent_user_id])->first();
        if ($pu) {
            $pu->active = 0;
            $pu->admin_state = $adminState;
            // Clearing ppsk triggers PpskBehavior to remove realm_pmks entries for this credential.
            $pu->ppsk = '';
            $puTable->saveOrFail($pu);
        }

        $cred->status = 'REVOKED';
        $cred->active_occupancy_guard = null;
        $cred->ppsk_ciphertext = '';
        $cred->ppsk_iv = '';
        $cred->ppsk_tag = '';
        $cred->revocation_operation_id = $revocationOpId;
        $cred->revoked_at = $now;
        $credsTable->saveOrFail($cred);
    }

    public function acquireOccupancyFenceLock(Connection $conn, string $occupancyId): void
    {
        $stmt = $conn->prepare(
            "INSERT INTO mdu_occupancy_fences (occupancy_id, access_generation, authorization_state, created, modified)
             VALUES (?, 0, 'ABSENT', UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))
             ON DUPLICATE KEY UPDATE id = id"
        );
        $stmt->execute([$occupancyId]);
    }

    public function authoritativeNow(Connection $conn): FrozenTime
    {
        if ($this->clockProvider !== null) {
            $provided = ($this->clockProvider)();
            if ($provided instanceof FrozenTime) {
                return $provided->setTimezone('UTC');
            }

            return new FrozenTime((string)$provided, new DateTimeZone('UTC'));
        }

        $row = $conn->execute('SELECT UTC_TIMESTAMP(6) AS now_utc')->fetch('assoc');
        $ts = $row['now_utc'] ?? null;
        if ($ts === null) {
            return FrozenTime::now('UTC');
        }

        return new FrozenTime((string)$ts, new DateTimeZone('UTC'));
    }

    private function formatPpskOperationResponse($op, $fence = null, $cred = null): array
    {
        $locator = TableRegistry::getTableLocator();
        if ($fence === null) {
            $fence = $locator->get('MduOccupancyFences')->find()
                ->where(['occupancy_id' => $op->occupancy_id])
                ->first();
        }
        if ($cred === null && $op->credential_id !== null) {
            $cred = $locator->get('MduCredentials')->find()
                ->where(['MduCredentials.id' => $op->credential_id])
                ->contain(['PermanentUsers'])
                ->first();
        }

        return [
            'success' => $op->logical_result === 'SUCCEEDED',
            'operationId' => $op->operation_id,
            'operationKind' => 'CREDENTIAL_PROVISIONING',
            'operationType' => $op->operation_type,
            'logicalResult' => $op->logical_result,
            'authoritativeAbsence' => in_array($op->logical_result, ['DEFINITIVE_FAILURE', 'REJECTED'], true) && $op->credential_id === null,
            'credentialRef' => $op->credential_ref,
            'committedAt' => $this->formatTime($op->committed_at),
            'errorCode' => $op->error_code,
            'errorMessage' => $op->error_message,
            'authorizationBinding' => [
                'occupancyId' => $op->occupancy_id,
                'accessGeneration' => (int)$op->access_generation,
                'realmId' => (int)$op->realm_id,
                'realmVlanId' => $op->realm_vlan_id !== null ? (int)$op->realm_vlan_id : null,
                'vlan' => (int)$op->vlan,
                'billingResourceVersion' => (int)$op->billing_resource_version,
                'accessValidUntil' => $this->formatTime($op->access_valid_until),
                'gatewayPolicyRef' => $op->gateway_policy_ref,
                'gatewayAppliedAt' => $this->formatTime($op->gateway_applied_at),
            ],
            'evidence' => $this->decodeJson($op->evidence_json) ?? [],
            'currentStatus' => $this->readCurrentOccupancyStatus((string)$op->occupancy_id, $fence),
        ];
    }

    private function recordFailureAndCommit(
        Connection $conn,
        $opsTable,
        string $operationType,
        array $input,
        $realm,
        $realmVlan,
        string $intentHash,
        FrozenTime $authoritativeNow,
        string $logicalResult,
        int $httpStatus,
        string $errorCode,
        string $errorMessage
    ): array {
        $op = $this->persistOperationRecord($opsTable, [
            'operation_id' => $input['operationId'],
            'operation_type' => $operationType,
            'occupancy_id' => $input['occupancyId'],
            'access_generation' => $input['accessGeneration'],
            'realm_id' => (int)$realm->id,
            'realm_vlan_id' => (int)$realmVlan->id,
            'vlan' => (int)$realmVlan->vlan,
            'billing_resource_version' => $input['billingResourceVersion'],
            'access_valid_until' => $input['accessValidUntil'] ?? $authoritativeNow,
            'gateway_policy_ref' => $input['gatewayPolicyRef'],
            'gateway_applied_at' => $input['gatewayAppliedAt'],
            'gateway_evidence_hash' => $input['gatewayEvidenceHash'],
            'request_intent_hash' => $intentHash,
            'logical_result' => $logicalResult,
            'http_status' => $httpStatus,
            'credential_id' => null,
            'credential_ref' => null,
            'committed_at' => null,
            'error_code' => $errorCode,
            'error_message' => $errorMessage,
            'evidence_json' => json_encode([
                'evaluatedAt' => $this->formatTime($authoritativeNow),
                'gatewayApplied' => $input['gatewayApplied'],
                'isolationVerified' => $input['isolationVerified'],
            ]),
        ]);

        $conn->commit();

        return [
            'status' => $httpStatus,
            'body' => $this->formatPpskOperationResponse($op),
        ];
    }

    private function persistOperationRecord($opsTable, array $data)
    {
        $entity = $opsTable->newEntity($data);
        $opsTable->saveOrFail($entity);

        return $entity;
    }

    private function parseMutationPayload(string $operationType, array $payload): array
    {
        $operationId = trim((string)($payload['operationId'] ?? ''));
        $occupancyId = trim((string)($payload['occupancyId'] ?? ''));
        $accessGeneration = $payload['accessGeneration'] ?? null;
        $realmId = isset($payload['realmId']) ? (int)$payload['realmId'] : null;
        $realmName = isset($payload['realm']) ? trim((string)$payload['realm']) : null;
        $realmVlanId = isset($payload['realmVlanId']) ? (int)$payload['realmVlanId'] : null;
        $vlan = isset($payload['vlan']) ? (int)$payload['vlan'] : null;
        $billingVersion = $payload['billingResourceVersion'] ?? null;
        $accessValidUntilRaw = $payload['accessValidUntil'] ?? null;
        $gw = is_array($payload['gatewayPolicyEvidence'] ?? null) ? $payload['gatewayPolicyEvidence'] : [];

        if ($operationId === '' || strlen($operationId) > 128) {
            return ['valid' => false, 'errorCode' => 'INVALID_OPERATION_ID', 'message' => 'operationId is required (max 128 chars).'];
        }
        if ($occupancyId === '' || strlen($occupancyId) > 128) {
            return ['valid' => false, 'errorCode' => 'INVALID_OCCUPANCY_ID', 'message' => 'occupancyId is required (max 128 chars).'];
        }
        if (!is_numeric($accessGeneration) || (int)$accessGeneration < 1) {
            return ['valid' => false, 'errorCode' => 'INVALID_ACCESS_GENERATION', 'message' => 'accessGeneration must be a positive integer.'];
        }
        if (($realmId === null || $realmId <= 0) && ($realmName === null || $realmName === '')) {
            return ['valid' => false, 'errorCode' => 'INVALID_REALM', 'message' => 'realmId or realm is required.'];
        }
        if (($realmVlanId === null || $realmVlanId <= 0) && ($vlan === null || $vlan <= 0)) {
            return ['valid' => false, 'errorCode' => 'INVALID_VLAN', 'message' => 'vlan or realmVlanId is required.'];
        }
        if (!is_numeric($billingVersion) || (int)$billingVersion < 0) {
            return ['valid' => false, 'errorCode' => 'INVALID_RESOURCE_VERSION', 'message' => 'billingResourceVersion must be a non-negative integer.'];
        }

        $gatewayPolicyRef = trim((string)($gw['policyRef'] ?? ($payload['gatewayPolicyRef'] ?? '')));
        if ($gatewayPolicyRef === '') {
            return ['valid' => false, 'errorCode' => 'MISSING_GATEWAY_POLICY_REF', 'message' => 'gatewayPolicyEvidence.policyRef is required.'];
        }

        $accessValidUntil = $this->parseUtcTime($accessValidUntilRaw);
        $gatewayAppliedAt = $this->parseUtcTime($gw['appliedAt'] ?? null);
        $gatewayApplied = ($gw['applied'] ?? false) === true;
        $isolationVerified = ($gw['isolationVerified'] ?? false) === true;

        $knownSuperseding = isset($payload['knownSupersedingResourceVersion']) && is_numeric($payload['knownSupersedingResourceVersion'])
            ? (int)$payload['knownSupersedingResourceVersion']
            : null;

        $requestedPpsk = null;
        if (isset($payload['ppsk']) && (string)$payload['ppsk'] !== '') {
            if (!(bool)Configure::read('Mdu.allowCallerProvidedPpsk', false)) {
                return ['valid' => false, 'errorCode' => 'CALLER_PPSK_DISABLED', 'message' => 'Caller-supplied PPSK is not permitted by policy.'];
            }
            $candidate = (string)$payload['ppsk'];
            if (strlen($candidate) < 8 || strlen($candidate) > 63) {
                return ['valid' => false, 'errorCode' => 'INVALID_PPSK', 'message' => 'PPSK length must be between 8 and 63 characters.'];
            }
            $requestedPpsk = $candidate;
        }

        return [
            'valid' => true,
            'data' => [
                'operationType' => $operationType,
                'operationId' => $operationId,
                'occupancyId' => $occupancyId,
                'accessGeneration' => (int)$accessGeneration,
                'realmId' => $realmId,
                'realmName' => $realmName,
                'realmVlanId' => $realmVlanId,
                'vlan' => $vlan,
                'billingResourceVersion' => (int)$billingVersion,
                'knownSupersedingResourceVersion' => $knownSuperseding,
                'accessValidUntil' => $accessValidUntil,
                'accessValidUntilRaw' => (string)$accessValidUntilRaw,
                'gatewayPolicyRef' => $gatewayPolicyRef,
                'gatewayAppliedAt' => $gatewayAppliedAt,
                'gatewayApplied' => $gatewayApplied,
                'isolationVerified' => $isolationVerified,
                'gatewayEvidenceHash' => $this->cipher->canonicalHash($gw),
                'profileId' => isset($payload['profileId']) ? (int)$payload['profileId'] : null,
                'profileName' => isset($payload['profile']) ? trim((string)$payload['profile']) : null,
                'sessionLimit' => isset($payload['sessionLimit']) ? max(0, (int)$payload['sessionLimit']) : 0,
                'requestedPpsk' => $requestedPpsk,
            ],
        ];
    }

    private function buildIntentHash(string $operationType, array $input, int $realmId, int $realmVlanId, int $vlan): string
    {
        return $this->cipher->canonicalHash([
            'operationType' => $operationType,
            'occupancyId' => $input['occupancyId'],
            'accessGeneration' => $input['accessGeneration'],
            'realmId' => $realmId,
            'realmVlanId' => $realmVlanId,
            'vlan' => $vlan,
            'billingResourceVersion' => $input['billingResourceVersion'],
            'accessValidUntil' => $input['accessValidUntil'] ? $this->formatTime($input['accessValidUntil']) : $input['accessValidUntilRaw'],
            'gatewayPolicyRef' => $input['gatewayPolicyRef'],
            'gatewayEvidenceHash' => $input['gatewayEvidenceHash'],
        ]);
    }

    private function resolveRealm($realmsTable, ?int $realmId, ?string $realmName)
    {
        if ($realmId !== null && $realmId > 0) {
            return $realmsTable->find()->where(['Realms.id' => $realmId])->first();
        }
        if ($realmName !== null && $realmName !== '') {
            return $realmsTable->find()->where(['Realms.name' => $realmName])->first();
        }

        return null;
    }

    private function resolveRealmVlan($realmVlansTable, int $realmId, ?int $realmVlanId, ?int $vlan)
    {
        $conditions = ['RealmVlans.realm_id' => $realmId];
        if ($realmVlanId !== null && $realmVlanId > 0) {
            $conditions['RealmVlans.id'] = $realmVlanId;
        } else {
            $conditions['RealmVlans.vlan'] = $vlan;
        }

        return $realmVlansTable->find()->where($conditions)->first();
    }

    private function resolveProfile($locator, $realm, ?int $profileId, ?string $profileName)
    {
        $profiles = $locator->get('Profiles');
        if ($profileId !== null && $profileId > 0) {
            return $profiles->find()->where(['Profiles.id' => $profileId])->first();
        }
        if ($profileName !== null && $profileName !== '') {
            return $profiles->find()->where(['Profiles.name' => $profileName])->first();
        }

        $cfgId = Configure::read('Mdu.defaultProfileId');
        if ($cfgId !== null && (int)$cfgId > 0) {
            $found = $profiles->find()->where(['Profiles.id' => (int)$cfgId])->first();
            if ($found) {
                return $found;
            }
        }

        $cfgName = Configure::read('Mdu.defaultProfileName');
        if (is_string($cfgName) && $cfgName !== '') {
            $found = $profiles->find()->where(['Profiles.name' => $cfgName])->first();
            if ($found) {
                return $found;
            }
        }

        if ($realm->cloud_id !== null) {
            return $profiles->find()->where(['Profiles.cloud_id' => $realm->cloud_id])->order(['Profiles.id' => 'ASC'])->first();
        }

        return null;
    }

    private function resolveOrGeneratePpsk($puTable, int $realmId, ?string $requestedPpsk): string
    {
        if ($requestedPpsk !== null) {
            return $requestedPpsk;
        }

        for ($attempt = 0; $attempt < 10; $attempt++) {
            $candidate = $this->cipher->generatePpsk();
            $exists = $puTable->find()
                ->where(['PermanentUsers.realm_id' => $realmId, 'PermanentUsers.ppsk' => $candidate])
                ->count();
            if ($exists === 0) {
                return $candidate;
            }
        }

        throw new \RuntimeException('Failed to generate a unique PPSK within realm.');
    }

    private function generateUniqueUsername($puTable): string
    {
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $candidate = 'mdu_' . bin2hex(random_bytes(10));
            $exists = $puTable->find()->where(['PermanentUsers.username' => $candidate])->count();
            if ($exists === 0) {
                return $candidate;
            }
        }

        throw new \RuntimeException('Failed to generate a unique RADIUS username.');
    }

    private function parseUtcTime($value): ?FrozenTime
    {
        if ($value === null || $value === '') {
            return null;
        }
        try {
            $dt = new FrozenTime((string)$value, new DateTimeZone('UTC'));

            return $dt->setTimezone('UTC');
        } catch (Throwable $e) {
            return null;
        }
    }

    private function formatTime($value): ?string
    {
        if ($value === null) {
            return null;
        }
        if ($value instanceof FrozenTime) {
            return $value->setTimezone('UTC')->format('Y-m-d\TH:i:s.u\Z');
        }

        return (string)$value;
    }

    private function decodeJson(?string $raw): ?array
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : null;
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
