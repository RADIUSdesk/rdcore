<?php
declare(strict_types=1);

namespace App\Test\TestCase\Service\Mdu;

use App\Service\Mdu\MduPpskService;
use App\Service\Mdu\MduRevocationService;
use App\Service\Mdu\MduSessionEnforcementInterface;
use Cake\Datasource\ConnectionManager;
use Cake\I18n\FrozenTime;
use Cake\ORM\TableRegistry;
use Cake\TestSuite\TestCase;

class MduRevocationServiceTest extends TestCase
{
    private int $realmId;
    private int $realmVlanId;
    private int $profileId;

    public function setUp(): void
    {
        parent::setUp();
        $conn = ConnectionManager::get('default');
        $conn->execute('DELETE FROM mdu_revocation_targets');
        $conn->execute('DELETE FROM mdu_revocation_operations');
        $conn->execute('DELETE FROM mdu_ppsk_operations');
        $conn->execute('DELETE FROM mdu_credentials');
        $conn->execute('DELETE FROM mdu_occupancy_fences');
        $conn->execute('DELETE FROM radacct');
        $conn->execute('DELETE FROM realm_pmks');
        $conn->execute('DELETE FROM realm_ssids');
        $conn->execute('DELETE FROM realm_vlans');
        $conn->execute('DELETE FROM radcheck');
        $conn->execute('DELETE FROM radreply');
        $conn->execute('DELETE FROM permanent_users');
        $conn->execute('DELETE FROM profiles');
        $conn->execute('DELETE FROM realms');
        $conn->execute('DELETE FROM clouds');

        $clouds = TableRegistry::getTableLocator()->get('Clouds');
        $cloud = $clouds->newEntity(['name' => 'Rev Test Cloud', 'description' => 'Test']);
        $clouds->saveOrFail($cloud);

        $realms = TableRegistry::getTableLocator()->get('Realms');
        $realm = $realms->newEntity(['name' => 'rev-prop', 'cloud_id' => $cloud->id, 't_c_content' => '']);
        $realms->saveOrFail($realm);
        $this->realmId = (int)$realm->id;

        $vlans = TableRegistry::getTableLocator()->get('RealmVlans');
        $rv = $vlans->newEntity(['realm_id' => $this->realmId, 'vlan' => 2201, 'name' => 'Apt 201', 'comment' => 'Unit']);
        $vlans->saveOrFail($rv);
        $this->realmVlanId = (int)$rv->id;

        $profiles = TableRegistry::getTableLocator()->get('Profiles');
        $profile = $profiles->newEntity(['name' => 'Rev Profile', 'cloud_id' => $cloud->id]);
        $profiles->saveOrFail($profile);
        $this->profileId = (int)$profile->id;
    }

    public function testDisconnectAckRequiresActualSessionClosureAndPreservesUnrelatedSessions(): void
    {
        $ppskSvc = new MduPpskService();
        $res1 = $ppskSvc->ensureActive($this->ensurePayload('op-r1', 'occ-r1'));
        $res2 = $ppskSvc->ensureActive($this->ensurePayload('op-r2', 'occ-unrelated'));
        $this->assertSame(201, $res1['status']);
        $this->assertSame(201, $res2['status']);

        $creds = TableRegistry::getTableLocator()->get('MduCredentials');
        $cred1 = $creds->find()->where(['credential_ref' => $res1['body']['credentialRef']])->first();
        $cred2 = $creds->find()->where(['credential_ref' => $res2['body']['credentialRef']])->first();

        $radaccts = TableRegistry::getTableLocator()->get('Radaccts');
        $sess1 = $radaccts->newEntity([
            'acctsessionid' => 'sess-rev-1',
            'acctuniqueid' => 'uniq-rev-1',
            'username' => $cred1->username,
            'nasipaddress' => '10.20.0.10',
            'nasidentifier' => 'ap-ax835-1',
            'callingstationid' => 'AA-BB-CC-DD-EE-01',
            'calledstationid' => '00-11-22-33-44-55:Mango-MDU',
            'acctinputoctets' => 0,
            'acctoutputoctets' => 0,
            'acctstarttime' => FrozenTime::now('UTC')->subMinutes(10),
        ]);
        $radaccts->saveOrFail($sess1);

        $sessUnrelated = $radaccts->newEntity([
            'acctsessionid' => 'sess-unrelated-2',
            'acctuniqueid' => 'uniq-unrelated-2',
            'username' => $cred2->username,
            'nasipaddress' => '10.20.0.10',
            'nasidentifier' => 'ap-ax835-1',
            'callingstationid' => 'AA-BB-CC-DD-EE-02',
            'calledstationid' => '00-11-22-33-44-55:Mango-MDU',
            'acctinputoctets' => 0,
            'acctoutputoctets' => 0,
            'acctstarttime' => FrozenTime::now('UTC')->subMinutes(10),
        ]);
        $radaccts->saveOrFail($sessUnrelated);

        $executor = new FakeEnforcementExecutor();
        $revSvc = new MduRevocationService($executor, null, $ppskSvc);

        $init = $revSvc->initiateRevocation([
            'operationId' => 'rev-ack-test',
            'occupancyId' => 'occ-r1',
            'accessGeneration' => 2,
            'scope' => 'TERMINAL_OCCUPANCY',
        ]);
        $this->assertSame(202, $init['status']);
        $this->assertTrue($init['body']['fenceConfirmation']['fenceConfirmed']);
        $this->assertSame('PENDING', $init['body']['aggregateStatus']);

        // Pass 1: Disconnect-ACK received, but acctstoptime is STILL NULL -> MUST stay WAITING / PENDING!
        $pass1 = $revSvc->processOperation('rev-ack-test', 'worker-1');
        $this->assertSame('REVOKING_SESSIONS', $pass1['phase']);
        $this->assertSame('WAITING', $pass1['executionStatus']);
        $this->assertSame('PENDING', $pass1['aggregateStatus']);
        $this->assertSame([$cred1->username], $executor->dispatchedUsernames);

        // Now AP sends Accounting-Stop -> next pass confirms and completes!
        $sess1->acctstoptime = FrozenTime::now('UTC');
        $radaccts->saveOrFail($sess1);

        $conn = ConnectionManager::get('default');
        $conn->execute("UPDATE mdu_revocation_operations SET next_retry_at = NULL WHERE operation_id = 'rev-ack-test'");
        $pass2 = $revSvc->processOperation('rev-ack-test', 'worker-2');
        $this->assertSame('COMPLETED', $pass2['phase']);
        $this->assertSame('SUCCEEDED', $pass2['executionStatus']);
        $this->assertSame('COMPLETED', $pass2['aggregateStatus']);

        // Unrelated session was never touched.
        $this->assertNotContains($cred2->username, $executor->dispatchedUsernames);
    }

    public function testOfflineApWaitsRetryExhaustionFailsAndManualRetryResumesWithoutClearingFence(): void
    {
        $ppskSvc = new MduPpskService();
        $res = $ppskSvc->ensureActive($this->ensurePayload('op-off-1', 'occ-off-1'));
        $cred = TableRegistry::getTableLocator()->get('MduCredentials')->find()
            ->where(['credential_ref' => $res['body']['credentialRef']])
            ->first();

        $radaccts = TableRegistry::getTableLocator()->get('Radaccts');
        $sess = $radaccts->newEntity([
            'acctsessionid' => 'sess-off-1',
            'acctuniqueid' => 'uniq-off-1',
            'username' => $cred->username,
            'nasipaddress' => '10.20.0.11',
            'nasidentifier' => 'ap-offline-1',
            'callingstationid' => 'AA-BB-CC-DD-EE-11',
            'acctinputoctets' => 0,
            'acctoutputoctets' => 0,
            'acctstarttime' => FrozenTime::now('UTC')->subMinutes(5),
        ]);
        $radaccts->saveOrFail($sess);

        $executor = new FakeEnforcementExecutor();
        $executor->reachable = false;
        $revSvc = new MduRevocationService($executor, null, $ppskSvc);

        $revSvc->initiateRevocation([
            'operationId' => 'rev-off-1',
            'occupancyId' => 'occ-off-1',
            'accessGeneration' => 2,
            'scope' => 'TERMINAL_OCCUPANCY',
        ]);

        // Offline AP enters WAITING (not COMPLETED, not FAILED).
        $p1 = $revSvc->processOperation('rev-off-1', 'w1');
        $this->assertSame('WAITING', $p1['executionStatus']);
        $this->assertSame('PENDING', $p1['aggregateStatus']);

        // AP comes online but returns transient NAK/timeout until retries exhausted -> FAILED.
        $executor->reachable = true;
        $executor->ackNext = false;
        $conn = ConnectionManager::get('default');
        $conn->execute("UPDATE mdu_revocation_operations SET max_retries = 2, next_retry_at = NULL WHERE operation_id = 'rev-off-1'");

        $p2 = $revSvc->processOperation('rev-off-1', 'w1');
        $this->assertSame('RETRY_PENDING', $p2['executionStatus']);
        $conn->execute("UPDATE mdu_revocation_operations SET next_retry_at = NULL WHERE operation_id = 'rev-off-1'");
        $p3 = $revSvc->processOperation('rev-off-1', 'w1');
        $this->assertSame('FAILED', $p3['executionStatus']);
        $this->assertSame('FAILED', $p3['aggregateStatus']);

        // Fence remains REVOKED and credential remains REVOKED even while FAILED!
        $fence = TableRegistry::getTableLocator()->get('MduOccupancyFences')->find()
            ->where(['occupancy_id' => 'occ-off-1'])->first();
        $this->assertSame('REVOKED', $fence->authorization_state);

        // Authorized manual retry schedules PENDING without clearing fence/phase, and succeeds when session stops.
        $retryRes = $revSvc->retryRevocation('rev-off-1');
        $this->assertSame(202, $retryRes['status']);
        $this->assertSame('REVOKING_SESSIONS', $retryRes['body']['execution']['phase']);
        $this->assertTrue($retryRes['body']['fenceConfirmation']['fenceConfirmed']);

        $executor->ackNext = true;
        $sess->acctstoptime = FrozenTime::now('UTC');
        $radaccts->saveOrFail($sess);
        $p4 = $revSvc->processOperation('rev-off-1', 'w2');
        $this->assertSame('COMPLETED', $p4['aggregateStatus']);
    }

    public function testCorrectiveRevocationDoesNotTerminallyRevokeOccupancyAndAbandonedClaimRecovers(): void
    {
        $ppskSvc = new MduPpskService();
        $res = $ppskSvc->ensureActive($this->ensurePayload('op-corr-1', 'occ-corr-1'));
        $credRef = $res['body']['credentialRef'];

        $executor = new FakeEnforcementExecutor();
        $revSvc = new MduRevocationService($executor, null, $ppskSvc);

        // Defer fence install to simulate abandoned RUNNING worker claim recovery.
        $revSvc->initiateRevocation([
            'operationId' => 'rev-corr-1',
            'occupancyId' => 'occ-corr-1',
            'accessGeneration' => 1,
            'scope' => 'CORRECTIVE_CREDENTIAL',
            'targetCredentialRef' => $credRef,
        ], null, true);

        // Simulate crashed worker holding an expired lease.
        $conn = ConnectionManager::get('default');
        $conn->execute(
            "UPDATE mdu_revocation_operations
             SET execution_status = 'RUNNING',
                 worker_id = 'crashed-worker',
                 lease_expires_at = DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 10 SECOND),
                 claim_generation = 1
             WHERE operation_id = 'rev-corr-1'"
        );

        // While corrective revocation is unresolved, new ensure-active is blocked.
        $blocked = $ppskSvc->ensureActive($this->ensurePayload('op-corr-2', 'occ-corr-1', 2));
        $this->assertSame(409, $blocked['status']);
        $this->assertSame('REVOCATION_UNRESOLVED', $blocked['body']['errorCode']);

        // Recovery worker claims expired lease (claim_generation increments to 2) and completes corrective revocation.
        $done = $revSvc->processOperation('rev-corr-1', 'recovery-worker');
        $this->assertSame('COMPLETED', $done['aggregateStatus']);

        // Occupancy fence is NOT terminally REVOKED, and the new authorized ensure-active succeeds with 1 active key!
        $fence = TableRegistry::getTableLocator()->get('MduOccupancyFences')->find()
            ->where(['occupancy_id' => 'occ-corr-1'])->first();
        $this->assertSame('AUTHORIZED', $fence->authorization_state);

        $allowed = $ppskSvc->ensureActive($this->ensurePayload('op-corr-3', 'occ-corr-1', 2));
        $this->assertSame(201, $allowed['status']);
        $this->assertNotSame($credRef, $allowed['body']['credentialRef']);
    }

    public function testReconnectInvalidatesStaleCoverageWithoutReopeningFence(): void
    {
        $ppskSvc = new MduPpskService();
        $res = $ppskSvc->ensureActive($this->ensurePayload('op-reconn-1', 'occ-reconn-1'));
        $cred = TableRegistry::getTableLocator()->get('MduCredentials')->find()
            ->where(['credential_ref' => $res['body']['credentialRef']])
            ->first();

        $radaccts = TableRegistry::getTableLocator()->get('Radaccts');
        $sess = $radaccts->newEntity([
            'acctsessionid' => 'sess-reconn-1',
            'acctuniqueid' => 'uniq-reconn-1',
            'username' => $cred->username,
            'nasipaddress' => '10.20.0.12',
            'nasidentifier' => 'ap-reconn-1',
            'callingstationid' => 'AA-BB-CC-DD-EE-22',
            'acctinputoctets' => 0,
            'acctoutputoctets' => 0,
            'acctstarttime' => FrozenTime::now('UTC')->subMinutes(5),
        ]);
        $radaccts->saveOrFail($sess);

        $executor = new FakeEnforcementExecutor();
        $executor->reachable = false;
        $revSvc = new MduRevocationService($executor, null, $ppskSvc);

        $revSvc->initiateRevocation([
            'operationId' => 'rev-reconn-1',
            'occupancyId' => 'occ-reconn-1',
            'accessGeneration' => 2,
            'scope' => 'TERMINAL_OCCUPANCY',
        ]);
        $waiting = $revSvc->processOperation('rev-reconn-1', 'w1');
        $this->assertSame('WAITING', $waiting['executionStatus']);

        // AP reconnects -> invalidateCoverageForNas moves WAITING back to PENDING immediately,
        // then worker disconnects & confirms once acctstoptime is recorded.
        $reopened = $revSvc->invalidateCoverageForNas('ap-reconn-1', '10.20.0.12');
        $this->assertSame(1, $reopened);

        $executor->reachable = true;
        $revSvc->processOperation('rev-reconn-1', 'w2');
        $sess->acctstoptime = FrozenTime::now('UTC');
        $radaccts->saveOrFail($sess);
        ConnectionManager::get('default')->execute("UPDATE mdu_revocation_operations SET next_retry_at = NULL WHERE operation_id = 'rev-reconn-1'");
        $done = $revSvc->processOperation('rev-reconn-1', 'w3');
        $this->assertSame('COMPLETED', $done['aggregateStatus']);

        // Fence stays terminally REVOKED.
        $fence = TableRegistry::getTableLocator()->get('MduOccupancyFences')->find()
            ->where(['occupancy_id' => 'occ-reconn-1'])->first();
        $this->assertSame('REVOKED', $fence->authorization_state);
    }

    private function ensurePayload(string $opId, string $occId, int $gen = 1): array
    {
        return [
            'operationId' => $opId,
            'occupancyId' => $occId,
            'accessGeneration' => $gen,
            'realmId' => $this->realmId,
            'realmVlanId' => $this->realmVlanId,
            'vlan' => 2201,
            'profileId' => $this->profileId,
            'billingResourceVersion' => 1,
            'accessValidUntil' => FrozenTime::now('UTC')->addHours(1)->format('Y-m-d\TH:i:s\Z'),
            'gatewayPolicyEvidence' => [
                'applied' => true,
                'policyRef' => 'gw-' . $opId,
                'appliedAt' => FrozenTime::now('UTC')->format('Y-m-d\TH:i:s\Z'),
                'isolationVerified' => true,
            ],
        ];
    }
}

class FakeEnforcementExecutor implements MduSessionEnforcementInterface
{
    public bool $reachable = true;
    public bool $ackNext = true;
    /** @var array<int,string> */
    public array $dispatchedUsernames = [];

    public function resolveEndpoint(array $target): array
    {
        return [
            'reachable' => $this->reachable,
            'deliveryMethod' => 'RADIUS_COA',
            'endpoint' => ($target['nasipaddress'] ?? '127.0.0.1') . ':3799',
            'reason' => $this->reachable ? null : 'ap_offline',
        ];
    }

    public function dispatchDisconnect(array $target, array $endpoint): array
    {
        $this->dispatchedUsernames[] = (string)($target['username'] ?? '');

        return [
            'dispatched' => true,
            'ack' => $this->ackNext,
            'retryable' => !$this->ackNext,
            'error' => $this->ackNext ? null : 'disconnect_timeout',
        ];
    }

    public function verifyEnforcement(array $target): array
    {
        $radaccts = TableRegistry::getTableLocator()->get('Radaccts');
        $row = $radaccts->find()->where(['radacctid' => $target['radacctid']])->first();
        if ($row && $row->acctstoptime !== null) {
            return [
                'confirmed' => true,
                'sessionClosed' => true,
                'isolationVerified' => false,
                'evidenceInvalidated' => false,
                'reason' => 'radacct_acctstoptime_recorded',
            ];
        }

        return [
            'confirmed' => false,
            'sessionClosed' => false,
            'isolationVerified' => false,
            'evidenceInvalidated' => false,
            'reason' => 'session_still_open_in_radacct',
        ];
    }
}
