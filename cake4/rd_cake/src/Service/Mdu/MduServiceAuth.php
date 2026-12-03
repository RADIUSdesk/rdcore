<?php
declare(strict_types=1);

namespace App\Service\Mdu;

use Cake\Core\Configure;
use Cake\Http\ServerRequest;
use Cake\I18n\FrozenTime;
use Cake\ORM\TableRegistry;

/**
 * Authenticates and scope-authorizes service-to-service MDU management API calls
 * and enforces secure transport requirements (MDU-RAD-08).
 */
class MduServiceAuth
{
    public const SCOPE_READ = 'mdu:ppsk:read';
    public const SCOPE_WRITE = 'mdu:ppsk:write';
    public const SCOPE_REVOKE = 'mdu:ppsk:revoke';
    public const SCOPE_SECRET_READ = 'mdu:ppsk:secret:read';

    /**
     * @return array{authorized:bool,status?:int,errorCode?:string,message?:string,client?:array}
     */
    public function authorizeRequest(ServerRequest $request, string $requiredScope): array
    {
        if (!$this->isTransportSecure($request)) {
            return [
                'authorized' => false,
                'status' => 426,
                'errorCode' => 'INSECURE_TRANSPORT',
                'message' => 'HTTPS transport is required for MDU management APIs.',
            ];
        }

        $token = $this->extractBearerToken($request);
        if ($token === null || $token === '') {
            return [
                'authorized' => false,
                'status' => 401,
                'errorCode' => 'AUTHENTICATION_REQUIRED',
                'message' => 'Missing Bearer service authentication token.',
            ];
        }

        $tokenHash = hash('sha256', $token);
        $client = $this->findDbClient($tokenHash) ?? $this->findConfiguredClient($tokenHash);

        if ($client === null) {
            return [
                'authorized' => false,
                'status' => 401,
                'errorCode' => 'INVALID_SERVICE_TOKEN',
                'message' => 'Service token is invalid, disabled, or expired.',
            ];
        }

        if (!$this->hasScope($client['scopes'], $requiredScope)) {
            return [
                'authorized' => false,
                'status' => 403,
                'errorCode' => 'INSUFFICIENT_SCOPE',
                'message' => sprintf('Service client lacks required scope "%s".', $requiredScope),
            ];
        }

        return [
            'authorized' => true,
            'client' => $client,
        ];
    }

    /**
     * Verify tenant (realm / cloud) scope if the service client is pinned to a cloud or realm.
     *
     * @return array{status:int,errorCode:string,message:string}|null
     */
    public function checkTenantScope(array $client, int $realmId, ?int $cloudId = null): ?array
    {
        if ($client['realmId'] !== null && (int)$client['realmId'] !== $realmId) {
            return [
                'status' => 403,
                'errorCode' => 'FORBIDDEN_REALM_SCOPE',
                'message' => 'Service client is not authorized for the target realm.',
            ];
        }

        if ($client['cloudId'] !== null && $cloudId !== null && (int)$client['cloudId'] !== $cloudId) {
            return [
                'status' => 403,
                'errorCode' => 'FORBIDDEN_CLOUD_SCOPE',
                'message' => 'Service client is not authorized for the target cloud.',
            ];
        }

        return null;
    }

    public function isTransportSecure(ServerRequest $request): bool
    {
        $requireHttps = (bool)Configure::read('Mdu.requireHttps', true);
        if (!$requireHttps) {
            return true;
        }

        if ($request->is('https')) {
            return true;
        }

        if ((bool)Configure::read('Mdu.trustForwardedProto', true)) {
            $proto = strtolower(trim((string)$request->getHeaderLine('X-Forwarded-Proto')));
            if ($proto === 'https') {
                return true;
            }
        }

        return false;
    }

    private function extractBearerToken(ServerRequest $request): ?string
    {
        $header = trim((string)$request->getHeaderLine('Authorization'));
        if ($header === '') {
            return null;
        }
        if (preg_match('/^Bearer\s+(.+)$/i', $header, $matches) === 1) {
            return trim($matches[1]);
        }

        return null;
    }

    private function findDbClient(string $tokenHash): ?array
    {
        $table = TableRegistry::getTableLocator()->get('MduServiceClients');
        $now = FrozenTime::now('UTC');

        $entity = $table->find()
            ->where([
                'MduServiceClients.token_hash' => $tokenHash,
                'MduServiceClients.active' => 1,
                'OR' => [
                    'MduServiceClients.expires_at IS' => null,
                    'MduServiceClients.expires_at >' => $now,
                ],
            ])
            ->first();

        if (!$entity) {
            return null;
        }

        $table->updateAll(
            ['last_used_at' => $now],
            ['id' => $entity->id]
        );

        return [
            'source' => 'db',
            'id' => (int)$entity->id,
            'clientId' => (string)$entity->client_id,
            'name' => (string)$entity->name,
            'scopes' => $entity->getScopeList(),
            'cloudId' => $entity->cloud_id !== null ? (int)$entity->cloud_id : null,
            'realmId' => $entity->realm_id !== null ? (int)$entity->realm_id : null,
        ];
    }

    private function findConfiguredClient(string $tokenHash): ?array
    {
        $rawJson = (string)Configure::read('Mdu.serviceClientsJson', '');
        $clients = Configure::read('Mdu.serviceClients');

        if (!is_array($clients) && $rawJson !== '') {
            $decoded = json_decode($rawJson, true);
            $clients = is_array($decoded) ? $decoded : [];
        }

        if (!is_array($clients)) {
            return null;
        }

        foreach ($clients as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $expectedHash = (string)($entry['tokenHash'] ?? '');
            if ($expectedHash === '' && !empty($entry['token'])) {
                $expectedHash = hash('sha256', (string)$entry['token']);
            }
            if ($expectedHash === '' || !hash_equals($expectedHash, $tokenHash)) {
                continue;
            }
            $scopes = $entry['scopes'] ?? [];
            if (is_string($scopes)) {
                $scopes = array_values(array_filter(array_map('trim', explode(',', $scopes))));
            }

            return [
                'source' => 'config',
                'id' => null,
                'clientId' => (string)($entry['clientId'] ?? 'env-client'),
                'name' => (string)($entry['name'] ?? 'Configured Service Client'),
                'scopes' => is_array($scopes) ? $scopes : [],
                'cloudId' => isset($entry['cloudId']) ? (int)$entry['cloudId'] : null,
                'realmId' => isset($entry['realmId']) ? (int)$entry['realmId'] : null,
            ];
        }

        return null;
    }

    private function hasScope(array $scopes, string $requiredScope): bool
    {
        if (in_array('*', $scopes, true) || in_array('mdu:ppsk:*', $scopes, true)) {
            return true;
        }

        return in_array($requiredScope, $scopes, true);
    }
}
