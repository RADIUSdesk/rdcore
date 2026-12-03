<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller\Api\V1;

use Cake\Core\Configure;
use Cake\Datasource\ConnectionManager;
use Cake\I18n\FrozenTime;
use Cake\ORM\TableRegistry;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;

class PpskControllerTest extends TestCase
{
    use IntegrationTestTrait;

    private int $realmId;
    private int $realmVlanId;
    private int $vlan = 2101;
    private int $profileId;
    private string $fullToken = 'mdu_svc_full_test_token_001';
    private string $readOnlyToken = 'mdu_svc_readonly_test_token_002';
    private string $otherTenantToken = 'mdu_svc_other_tenant_token_003';

    public function setUp(): void
    {
        parent::setUp();
        Configure::write('debug', true);
        Configure::write('Mdu.requireHttps', true);
        Configure::write('Mdu.trustForwardedProto', true);

        $conn = ConnectionManager::get('default');
        $conn->execute('DELETE FROM mdu_revocation_targets');
        $conn->execute('DELETE FROM mdu_revocation_operations');
        $conn->execute('DELETE FROM mdu_ppsk_operations');
        $conn->execute('DELETE FROM mdu_credentials');
        $conn->execute('DELETE FROM mdu_occupancy_fences');
        $conn->execute('DELETE FROM mdu_service_clients');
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
        $cloud = $clouds->newEntity(['name' => 'MDU Test Cloud', 'description' => 'Test']);
        $clouds->saveOrFail($cloud);

        $realms = TableRegistry::getTableLocator()->get('Realms');
        $realm = $realms->newEntity(['name' => 'mdu-prop-1', 'cloud_id' => $cloud->id, 't_c_content' => '']);
        $realms->saveOrFail($realm);
        $this->realmId = (int)$realm->id;

        $vlans = TableRegistry::getTableLocator()->get('RealmVlans');
        $rv = $vlans->newEntity([
            'realm_id' => $this->realmId,
            'vlan' => $this->vlan,
            'name' => 'Apt 101',
            'comment' => 'Unit 101',
        ]);
        $vlans->saveOrFail($rv);
        $this->realmVlanId = (int)$rv->id;

        $ssids = TableRegistry::getTableLocator()->get('RealmSsids');
        $ssid = $ssids->newEntity([
            'realm_id' => $this->realmId,
            'name' => 'Mango-MDU',
            'ssid_type' => 'standalone',
        ]);
        $ssids->saveOrFail($ssid);

        $profiles = TableRegistry::getTableLocator()->get('Profiles');
        $profile = $profiles->newEntity(['name' => 'MDU-LAN-Profile', 'cloud_id' => $cloud->id]);
        $profiles->saveOrFail($profile);
        $this->profileId = (int)$profile->id;

        $clients = TableRegistry::getTableLocator()->get('MduServiceClients');
        $clients->saveOrFail($clients->newEntity([
            'client_id' => 'mdu-full',
            'name' => 'MDU Full Client',
            'token_hash' => hash('sha256', $this->fullToken),
            'token_prefix' => 'mdu_svc_full',
            'scopes' => json_encode(['mdu:ppsk:read', 'mdu:ppsk:write', 'mdu:ppsk:revoke', 'mdu:ppsk:secret:read']),
            'cloud_id' => $cloud->id,
            'realm_id' => $this->realmId,
            'active' => 1,
        ]));
        $clients->saveOrFail($clients->newEntity([
            'client_id' => 'mdu-readonly',
            'name' => 'MDU ReadOnly Client',
            'token_hash' => hash('sha256', $this->readOnlyToken),
            'token_prefix' => 'mdu_svc_read',
            'scopes' => json_encode(['mdu:ppsk:read']),
            'active' => 1,
        ]));
        $clients->saveOrFail($clients->newEntity([
            'client_id' => 'mdu-other-tenant',
            'name' => 'Other Tenant Client',
            'token_hash' => hash('sha256', $this->otherTenantToken),
            'token_prefix' => 'mdu_svc_other',
            'scopes' => json_encode(['mdu:ppsk:read', 'mdu:ppsk:write', 'mdu:ppsk:revoke']),
            'realm_id' => $this->realmId + 999,
            'active' => 1,
        ]));
    }

    public function testTransportSecurityAndScopedAuth(): void
    {
        $payload = $this->validEnsurePayload('op-sec-1', 'occ-sec-1');

        // Plain HTTP rejected when Mdu.requireHttps = true
        $this->configRequest(['headers' => [
            'Authorization' => 'Bearer ' . $this->fullToken,
            'Content-Type' => 'application/json',
        ]]);
        $this->post('/api/v1/ppsk/ensure-active', json_encode($payload));
        $this->assertResponseCode(426);

        // Missing token rejected (401)
        $this->configRequest(['headers' => [
            'X-Forwarded-Proto' => 'https',
            'Content-Type' => 'application/json',
        ]]);
        $this->post('/api/v1/ppsk/ensure-active', json_encode($payload));
        $this->assertResponseCode(401);

        // Read-only scope cannot mutate (403)
        $this->setAuthHeaders($this->readOnlyToken);
        $this->post('/api/v1/ppsk/ensure-active', json_encode($payload));
        $this->assertResponseCode(403);

        // Wrong tenant realm scope rejected (403)
        $this->setAuthHeaders($this->otherTenantToken);
        $this->post('/api/v1/ppsk/ensure-active', json_encode($payload));
        $this->assertResponseCode(403);
    }

    public function testEnsureActiveIdempotencyConflictAndStatusIsolation(): void
    {
        $payload = $this->validEnsurePayload('op-init-1', 'occ-101');

        // 1. Unconfirmed gateway policy must fail-closed with 0 credentials created.
        $badGw = $payload;
        $badGw['operationId'] = 'op-bad-gw';
        $badGw['gatewayPolicyEvidence']['applied'] = false;
        $this->setAuthHeaders($this->fullToken);
        $this->post('/api/v1/ppsk/ensure-active', json_encode($badGw));
        $this->assertResponseCode(422);
        $this->assertSame(0, TableRegistry::getTableLocator()->get('MduCredentials')->find()->count());

        // 2. Valid ensure-active creates 1 PermanentUser, 1 MduCredential, 1 RealmPmk, 1 Fence.
        $this->setAuthHeaders($this->fullToken);
        $this->post('/api/v1/ppsk/ensure-active', json_encode($payload));
        $this->assertResponseCode(201);
        $created = json_decode((string)$this->_response->getBody(), true);
        $this->assertTrue($created['success']);
        $this->assertSame('SUCCEEDED', $created['logicalResult']);
        $this->assertNotEmpty($created['credentialRef']);
        $this->assertNotEmpty($created['ppsk']);
        $this->assertSame('AUTHORIZED', $created['currentStatus']['authorizationState']);
        $this->assertSame(1, TableRegistry::getTableLocator()->get('RealmPmks')->find()->count());

        // 3. Matching replay returns original outcome WITHOUT plaintext PPSK and WITHOUT new credential.
        $this->setAuthHeaders($this->fullToken);
        $this->post('/api/v1/ppsk/ensure-active', json_encode($payload));
        $this->assertResponseCode(200);
        $replay = json_decode((string)$this->_response->getBody(), true);
        $this->assertSame('SUCCEEDED', $replay['logicalResult']);
        $this->assertSame($created['credentialRef'], $replay['credentialRef']);
        $this->assertArrayNotHasKey('ppsk', $replay);
        $this->assertSame(1, TableRegistry::getTableLocator()->get('MduCredentials')->find()->count());

        // 4. Conflicting reuse of same operationId rejected with 409.
        $conflict = $payload;
        $conflict['billingResourceVersion'] = 99;
        $this->setAuthHeaders($this->fullToken);
        $this->post('/api/v1/ppsk/ensure-active', json_encode($conflict));
        $this->assertResponseCode(409);

        // 5. Distinct compatible initial request for same occupancy returns existing credential (no rotation).
        $distinct = $payload;
        $distinct['operationId'] = 'op-init-1-retry-fresh-id';
        $this->setAuthHeaders($this->fullToken);
        $this->post('/api/v1/ppsk/ensure-active', json_encode($distinct));
        $this->assertResponseCode(200);
        $distinctBody = json_decode((string)$this->_response->getBody(), true);
        $this->assertSame($created['credentialRef'], $distinctBody['credentialRef']);
        $this->assertTrue($distinctBody['existingCredential']);

        // 6. Read-only status lookup never exposes secret.
        $this->setAuthHeaders($this->readOnlyToken);
        $this->get('/api/v1/ppsk/operations/op-init-1');
        $this->assertResponseCode(200);
        $statusBody = json_decode((string)$this->_response->getBody(), true);
        $this->assertSame('SUCCEEDED', $statusBody['logicalResult']);
        $this->assertArrayNotHasKey('ppsk', $statusBody);
        $this->assertStringNotContainsString($created['ppsk'], (string)$this->_response->getBody());

        // 7. Secret retrieval works while active & authorized with secret:read scope, denied to read-only.
        $this->setAuthHeaders($this->readOnlyToken);
        $this->get('/api/v1/ppsk/credentials/' . $created['credentialRef'] . '/secret');
        $this->assertResponseCode(403);

        $this->setAuthHeaders($this->fullToken);
        $this->get('/api/v1/ppsk/credentials/' . $created['credentialRef'] . '/secret');
        $this->assertResponseCode(200);
        $secretBody = json_decode((string)$this->_response->getBody(), true);
        $this->assertSame($created['ppsk'], $secretBody['ppsk']);
    }

    public function testExpiredDeadlineAndSupersededResourceVersionRejected(): void
    {
        $expired = $this->validEnsurePayload('op-expired-1', 'occ-exp-1');
        $expired['accessValidUntil'] = FrozenTime::now('UTC')->subMinutes(5)->format('Y-m-d\TH:i:s\Z');

        $this->setAuthHeaders($this->fullToken);
        $this->post('/api/v1/ppsk/ensure-active', json_encode($expired));
        $this->assertResponseCode(422);
        $body = json_decode((string)$this->_response->getBody(), true);
        $this->assertSame('CREATION_DEADLINE_EXPIRED', $body['errorCode']);
        $this->assertTrue($body['authoritativeAbsence']);

        // Lookup confirms authoritative absence.
        $this->setAuthHeaders($this->readOnlyToken);
        $this->get('/api/v1/ppsk/operations/op-expired-1');
        $this->assertResponseCode(200);
        $status = json_decode((string)$this->_response->getBody(), true);
        $this->assertSame('DEFINITIVE_FAILURE', $status['logicalResult']);
        $this->assertTrue($status['authoritativeAbsence']);

        // Superseded Billing resourceVersion rejected.
        $superseded = $this->validEnsurePayload('op-sup-1', 'occ-sup-1');
        $superseded['billingResourceVersion'] = 3;
        $superseded['knownSupersedingResourceVersion'] = 5;
        $this->setAuthHeaders($this->fullToken);
        $this->post('/api/v1/ppsk/ensure-active', json_encode($superseded));
        $this->assertResponseCode(409);
        $supBody = json_decode((string)$this->_response->getBody(), true);
        $this->assertSame('SUPERSEDED_AUTHORIZATION', $supBody['errorCode']);
    }

    public function testTerminalRevocationBeforeAndAfterCreationAndHistoricalReplay(): void
    {
        // Case A: Revoke before any credential exists (fence persists even with no credential).
        $this->setAuthHeaders($this->fullToken);
        $this->post('/api/v1/ppsk/revoke', json_encode([
            'operationId' => 'rev-before-create',
            'occupancyId' => 'occ-rev-early',
            'accessGeneration' => 1,
            'scope' => 'TERMINAL_OCCUPANCY',
        ]));
        $this->assertResponseCode(202);
        $revBody = json_decode((string)$this->_response->getBody(), true);
        $this->assertTrue($revBody['fenceConfirmation']['fenceConfirmed']);
        $this->assertTrue($revBody['fenceConfirmation']['credentialAbsent']);
        $this->assertSame('REVOKED', $revBody['currentStatus']['authorizationState']);

        // Subsequent ensure-active even with higher generation MUST be rejected.
        $lateCreate = $this->validEnsurePayload('op-late-after-rev', 'occ-rev-early', 99);
        $this->setAuthHeaders($this->fullToken);
        $this->post('/api/v1/ppsk/ensure-active', json_encode($lateCreate));
        $this->assertResponseCode(409);
        $lateBody = json_decode((string)$this->_response->getBody(), true);
        $this->assertSame('OCCUPANCY_REVOKED', $lateBody['errorCode']);

        // Case B: Create, then revoke -> historical replay still returns SUCCEEDED + currentStatus REVOKED, secret blocked.
        $createPayload = $this->validEnsurePayload('op-occ2-create', 'occ-rev-after', 1);
        $this->setAuthHeaders($this->fullToken);
        $this->post('/api/v1/ppsk/ensure-active', json_encode($createPayload));
        $this->assertResponseCode(201);
        $created = json_decode((string)$this->_response->getBody(), true);

        $this->setAuthHeaders($this->fullToken);
        $this->post('/api/v1/ppsk/revoke', json_encode([
            'operationId' => 'rev-after-create',
            'occupancyId' => 'occ-rev-after',
            'accessGeneration' => 2,
            'scope' => 'TERMINAL_OCCUPANCY',
        ]));
        $this->assertResponseCode(202);

        // Replay of original create still returns SUCCEEDED evidence + current REVOKED status, without reactivating!
        $this->setAuthHeaders($this->fullToken);
        $this->post('/api/v1/ppsk/ensure-active', json_encode($createPayload));
        $this->assertResponseCode(200);
        $replay = json_decode((string)$this->_response->getBody(), true);
        $this->assertSame('SUCCEEDED', $replay['logicalResult']);
        $this->assertSame('REVOKED', $replay['currentStatus']['authorizationState']);
        $this->assertSame('REVOKED', $replay['currentStatus']['credentialStatus']);
        $this->assertFalse($replay['currentStatus']['permanentUserActive']);

        // Secret retrieval blocked after revocation.
        $this->setAuthHeaders($this->fullToken);
        $this->get('/api/v1/ppsk/credentials/' . $created['credentialRef'] . '/secret');
        $this->assertResponseCode(409);

        // New occupancy reusing same apartment VLAN succeeds cleanly!
        $newOcc = $this->validEnsurePayload('op-new-occ', 'occ-replacement-resident', 1);
        $this->setAuthHeaders($this->fullToken);
        $this->post('/api/v1/ppsk/ensure-active', json_encode($newOcc));
        $this->assertResponseCode(201);
    }

    public function testAuthorizedReplaceAndHttpManualRetry(): void
    {
        $init = $this->validEnsurePayload('op-rep-init', 'occ-replace-1', 1);
        $this->setAuthHeaders($this->fullToken);
        $this->post('/api/v1/ppsk/ensure-active', json_encode($init));
        $this->assertResponseCode(201);
        $first = json_decode((string)$this->_response->getBody(), true);

        // Authorized replacement issues new key and disables old credential.
        $replacePayload = $this->validEnsurePayload('op-rep-2', 'occ-replace-1', 2);
        $this->setAuthHeaders($this->fullToken);
        $this->post('/api/v1/ppsk/replace', json_encode($replacePayload));
        $this->assertResponseCode(201);
        $second = json_decode((string)$this->_response->getBody(), true);
        $this->assertNotSame($first['credentialRef'], $second['credentialRef']);
        $this->assertNotSame($first['ppsk'], $second['ppsk']);

        $creds = TableRegistry::getTableLocator()->get('MduCredentials');
        $oldCred = $creds->find()->where(['credential_ref' => $first['credentialRef']])->first();
        $newCred = $creds->find()->where(['credential_ref' => $second['credentialRef']])->first();
        $this->assertSame('REVOKED', $oldCred->status);
        $this->assertSame('ACTIVE', $newCred->status);

        // Secret retrieval denied for replaced credential, allowed for replacement credential.
        $this->setAuthHeaders($this->fullToken);
        $this->get('/api/v1/ppsk/credentials/' . $first['credentialRef'] . '/secret');
        $this->assertResponseCode(409);

        $this->setAuthHeaders($this->fullToken);
        $this->get('/api/v1/ppsk/credentials/' . $second['credentialRef'] . '/secret');
        $this->assertResponseCode(200);

        // Create a FAILED revocation and exercise POST /api/v1/ppsk/revocations/{operationId}/retry.
        $revTable = TableRegistry::getTableLocator()->get('MduRevocationOperations');
        $revTable->saveOrFail($revTable->newEntity([
            'operation_id' => 'rev-http-retry-1',
            'occupancy_id' => 'occ-replace-1',
            'access_generation' => 3,
            'revocation_scope' => 'TERMINAL_OCCUPANCY',
            'request_intent_hash' => hash('sha256', 'intent'),
            'phase' => 'REVOKING_SESSIONS',
            'execution_status' => 'FAILED',
            'aggregate_status' => 'FAILED',
            'fence_confirmed' => 1,
            'retry_count' => 5,
            'max_retries' => 5,
            'last_error' => 'simulated failure',
        ]));

        $this->setAuthHeaders($this->fullToken);
        $this->post('/api/v1/ppsk/revocations/rev-http-retry-1/retry');
        $this->assertResponseCode(202);
        $retryResp = json_decode((string)$this->_response->getBody(), true);
        $this->assertSame('PENDING', $retryResp['execution']['executionStatus']);
        $this->assertSame('REVOKING_SESSIONS', $retryResp['execution']['phase']);
    }

    private function validEnsurePayload(string $operationId, string $occupancyId, int $generation = 1): array
    {
        return [
            'operationId' => $operationId,
            'occupancyId' => $occupancyId,
            'accessGeneration' => $generation,
            'realmId' => $this->realmId,
            'realmVlanId' => $this->realmVlanId,
            'vlan' => $this->vlan,
            'profileId' => $this->profileId,
            'billingResourceVersion' => 10,
            'accessValidUntil' => FrozenTime::now('UTC')->addHours(2)->format('Y-m-d\TH:i:s\Z'),
            'gatewayPolicyEvidence' => [
                'applied' => true,
                'policyRef' => 'gw-pol-' . $operationId,
                'appliedAt' => FrozenTime::now('UTC')->subSeconds(5)->format('Y-m-d\TH:i:s\Z'),
                'isolationVerified' => true,
            ],
        ];
    }

    private function setAuthHeaders(string $token): void
    {
        $this->configRequest(['headers' => [
            'X-Forwarded-Proto' => 'https',
            'Authorization' => 'Bearer ' . $token,
            'Content-Type' => 'application/json',
        ]]);
    }
}
