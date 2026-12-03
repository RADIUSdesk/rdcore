<?php
declare(strict_types=1);

namespace App\Service\Mdu;

use Cake\Core\Configure;
use Cake\Http\Client;
use Cake\I18n\FrozenTime;
use Cake\ORM\TableRegistry;

/**
 * Default RADIUSDesk session enforcement executor:
 * - Maps radacct NAS-Identifier / NAS-IP-Address / operator_name to DynamicClients, Nas, Aps, or Nodes.
 * - Dispatches targeted RFC 5176 Disconnect-Request via radclient (or hostapd action for APdesk/MESHdesk).
 * - Verifies actual session termination via radacct.acctstoptime (never treating Disconnect-ACK alone as complete).
 */
class RadiusDisconnectExecutor implements MduSessionEnforcementInterface
{
    public function resolveEndpoint(array $target): array
    {
        $locator = TableRegistry::getTableLocator();
        $nasIdentifier = trim((string)($target['nasidentifier'] ?? ''));
        $nasIp = trim((string)($target['nasipaddress'] ?? ''));
        $operatorName = trim((string)($target['operator_name'] ?? ''));

        $dcTable = $locator->get('DynamicClients');
        $dc = $nasIdentifier !== ''
            ? $dcTable->find()->where(['DynamicClients.nasidentifier' => $nasIdentifier])->contain(['DynamicClientSettings'])->first()
            : null;

        if ($dc) {
            if ((int)$dc->active === 0) {
                return [
                    'reachable' => false,
                    'deliveryMethod' => 'DYNAMIC_CLIENT',
                    'endpoint' => $nasIp !== '' ? $nasIp : $nasIdentifier,
                    'reason' => 'dynamic_client_disabled',
                ];
            }

            if ($dc->type === 'private_psk' && preg_match('/^(a_hosta_|m_hosta_)/', $operatorName) === 1) {
                return $this->resolveHostapdApEndpoint($operatorName, $nasIdentifier, $nasIp);
            }

            $coa = $this->extractCoaEndpointFromDynamicClient($dc, $nasIp);
            if ($coa !== null) {
                return $coa;
            }
        }

        // Check NAS table by nasidentifier or nasname (IP)
        $nasTable = $locator->get('Nas');
        $orConditions = [];
        if ($nasIdentifier !== '') {
            $orConditions[] = ['Nas.nasidentifier' => $nasIdentifier];
        }
        if ($nasIp !== '') {
            $orConditions[] = ['Nas.nasname' => $nasIp];
        }

        if ($orConditions !== []) {
            $nas = $nasTable->find()
                ->where(['OR' => $orConditions])
                ->contain(['NaSettings'])
                ->first();

            if ($nas) {
                if ($this->isNasOffline($nas)) {
                    return [
                        'reachable' => false,
                        'deliveryMethod' => 'RADIUS_COA',
                        'endpoint' => sprintf('%s:%d', $nas->nasname ?: $nasIp, (int)($nas->coa_port ?: 3799)),
                        'reason' => 'nas_offline',
                    ];
                }

                $targetIp = $nasIp !== '' ? $nasIp : (string)$nas->nasname;
                $port = (int)($nas->coa_port ?: Configure::read('Mdu.revocation.defaultCoaPort', 3799));
                $secret = (string)($nas->secret ?: '');
                if ($targetIp !== '' && $secret !== '') {
                    return [
                        'reachable' => true,
                        'deliveryMethod' => 'RADIUS_COA',
                        'endpoint' => sprintf('%s:%d', $targetIp, $port),
                        'ip' => $targetIp,
                        'port' => $port,
                        'secret' => $secret,
                    ];
                }
            }
        }

        // Optional conditional OWPROV endpoint lookup if configured
        $owprovUrl = trim((string)Configure::read('Mdu.revocation.owprovBaseUrl', ''));
        if ($owprovUrl !== '' && ($nasIdentifier !== '' || $nasIp !== '')) {
            return [
                'reachable' => true,
                'deliveryMethod' => 'OWPROV_DISCONNECT',
                'endpoint' => rtrim($owprovUrl, '/'),
                'details' => ['nasidentifier' => $nasIdentifier, 'nasipaddress' => $nasIp],
            ];
        }

        return [
            'reachable' => false,
            'deliveryMethod' => 'UNMAPPED',
            'endpoint' => $nasIp !== '' ? $nasIp : $nasIdentifier,
            'reason' => 'no_reachable_enforcement_endpoint',
        ];
    }

    public function dispatchDisconnect(array $target, array $endpoint): array
    {
        if (empty($endpoint['reachable'])) {
            return [
                'dispatched' => false,
                'ack' => false,
                'retryable' => true,
                'error' => (string)($endpoint['reason'] ?? 'endpoint_unreachable'),
            ];
        }

        $method = (string)($endpoint['deliveryMethod'] ?? '');
        if ($method === 'APDESK_HOSTAPD' || $method === 'MESHDESK_HOSTAPD') {
            return $this->dispatchHostapdAction($target, $endpoint);
        }

        if ($method === 'OWPROV_DISCONNECT') {
            return $this->dispatchOwprovDisconnect($target, $endpoint);
        }

        if ($method === 'RADIUS_COA') {
            return $this->dispatchRadclientDisconnect($target, $endpoint);
        }

        return [
            'dispatched' => false,
            'ack' => false,
            'retryable' => true,
            'error' => 'unsupported_delivery_method_' . $method,
        ];
    }

    public function verifyEnforcement(array $target): array
    {
        $radaccts = TableRegistry::getTableLocator()->get('Radaccts');
        $radacctId = $target['radacctid'] ?? null;
        $acctUniqueId = (string)($target['acctuniqueid'] ?? '');
        $acctSessionId = (string)($target['acctsessionid'] ?? '');
        $username = (string)($target['username'] ?? '');

        $query = $radaccts->find();
        if ($radacctId !== null) {
            $query->where(['Radaccts.radacctid' => $radacctId]);
        } elseif ($acctUniqueId !== '') {
            $query->where(['Radaccts.acctuniqueid' => $acctUniqueId]);
        } elseif ($acctSessionId !== '' && $username !== '') {
            $query->where([
                'Radaccts.acctsessionid' => $acctSessionId,
                'Radaccts.username' => $username,
            ]);
        } else {
            return [
                'confirmed' => false,
                'sessionClosed' => false,
                'isolationVerified' => false,
                'evidenceInvalidated' => false,
                'reason' => 'insufficient_session_identifiers',
            ];
        }

        $row = $query->first();
        if (!$row) {
            // Check radacct_history in case accounting compacting moved a closed session.
            $histories = TableRegistry::getTableLocator()->get('RadacctHistories');
            $histWhere = $acctUniqueId !== ''
                ? ['RadacctHistories.acctuniqueid' => $acctUniqueId]
                : ['RadacctHistories.radacctid' => $radacctId];
            $histRow = $histories->find()->where($histWhere)->first();
            if ($histRow && $histRow->acctstoptime !== null) {
                return [
                    'confirmed' => true,
                    'sessionClosed' => true,
                    'isolationVerified' => false,
                    'evidenceInvalidated' => false,
                    'reason' => 'radacct_history_acctstoptime_recorded',
                ];
            }

            return [
                'confirmed' => false,
                'sessionClosed' => false,
                'isolationVerified' => false,
                'evidenceInvalidated' => false,
                'reason' => 'session_record_missing',
            ];
        }

        if ($row->acctstoptime !== null) {
            return [
                'confirmed' => true,
                'sessionClosed' => true,
                'isolationVerified' => false,
                'evidenceInvalidated' => false,
                'reason' => 'radacct_acctstoptime_recorded',
                'details' => [
                    'acctstoptime' => $row->acctstoptime instanceof FrozenTime
                        ? $row->acctstoptime->setTimezone('UTC')->format('Y-m-d\TH:i:s.u\Z')
                        : (string)$row->acctstoptime,
                    'acctterminatecause' => (string)($row->acctterminatecause ?? ''),
                ],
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

    private function extractCoaEndpointFromDynamicClient($dc, string $nasIp): ?array
    {
        $settings = [];
        foreach ((array)($dc->dynamic_client_settings ?? []) as $setting) {
            $settings[(string)$setting->name] = (string)$setting->value;
        }

        $secret = $settings['coa_secret']
            ?? $settings['ppsk_coa_secret']
            ?? (string)Configure::read('DynamicClients.shared_secret', '');
        $port = (int)($settings['coa_port'] ?? Configure::read('Mdu.revocation.defaultCoaPort', 3799));
        $ip = $nasIp !== '' ? $nasIp : (string)($dc->last_contact_ip ?? '');

        if ($ip === '' || $secret === '') {
            return null;
        }

        if (($dc->monitor ?? 'off') !== 'off' && $dc->last_contact instanceof FrozenTime) {
            $deadAfter = (int)($dc->session_dead_time ?: 3600);
            if ($dc->last_contact->addSeconds($deadAfter) < FrozenTime::now('UTC')) {
                return [
                    'reachable' => false,
                    'deliveryMethod' => 'RADIUS_COA',
                    'endpoint' => sprintf('%s:%d', $ip, $port),
                    'reason' => 'dynamic_client_stale_or_offline',
                ];
            }
        }

        return [
            'reachable' => true,
            'deliveryMethod' => 'RADIUS_COA',
            'endpoint' => sprintf('%s:%d', $ip, $port),
            'ip' => $ip,
            'port' => $port,
            'secret' => $secret,
        ];
    }

    private function isNasOffline($nas): bool
    {
        if (($nas->monitor ?? 'off') === 'off') {
            return false;
        }
        if (!($nas->last_contact instanceof FrozenTime)) {
            return true;
        }
        $deadAfter = (int)($nas->heartbeat_dead_after ?: 600);

        return $nas->last_contact->addSeconds($deadAfter) < FrozenTime::now('UTC');
    }

    private function resolveHostapdApEndpoint(string $operatorName, string $nasIdentifier, string $nasIp): array
    {
        $locator = TableRegistry::getTableLocator();
        if (preg_match('/^a_hosta_(\d+)_(\d+)_(\d+)_(\d+)$/', $operatorName, $m) === 1) {
            $entryId = (int)$m[2];
            $apId = (int)$m[4];
            $ap = $locator->get('Aps')->find()->where(['Aps.id' => $apId])->first();
            if (!$ap) {
                return [
                    'reachable' => false,
                    'deliveryMethod' => 'APDESK_HOSTAPD',
                    'endpoint' => 'ap:' . $apId,
                    'reason' => 'ap_not_found',
                ];
            }
            if (isset($ap->state) && $ap->state === 'down') {
                return [
                    'reachable' => false,
                    'deliveryMethod' => 'APDESK_HOSTAPD',
                    'endpoint' => 'ap:' . $apId,
                    'reason' => 'ap_offline',
                ];
            }

            return [
                'reachable' => true,
                'deliveryMethod' => 'APDESK_HOSTAPD',
                'endpoint' => 'ap:' . $apId,
                'details' => ['ap_id' => $apId, 'entry_id' => $entryId],
            ];
        }

        if (preg_match('/^m_hosta_(\d+)_(\d+)_(\d+)_(\d+)$/', $operatorName, $m) === 1) {
            $entryId = (int)$m[2];
            $nodeId = (int)$m[4];
            $node = $locator->get('Nodes')->find()->where(['Nodes.id' => $nodeId])->first();
            if (!$node) {
                return [
                    'reachable' => false,
                    'deliveryMethod' => 'MESHDESK_HOSTAPD',
                    'endpoint' => 'node:' . $nodeId,
                    'reason' => 'node_not_found',
                ];
            }
            if (isset($node->state) && $node->state === 'down') {
                return [
                    'reachable' => false,
                    'deliveryMethod' => 'MESHDESK_HOSTAPD',
                    'endpoint' => 'node:' . $nodeId,
                    'reason' => 'node_offline',
                ];
            }

            return [
                'reachable' => true,
                'deliveryMethod' => 'MESHDESK_HOSTAPD',
                'endpoint' => 'node:' . $nodeId,
                'details' => ['node_id' => $nodeId, 'entry_id' => $entryId],
            ];
        }

        return [
            'reachable' => false,
            'deliveryMethod' => 'UNMAPPED',
            'endpoint' => $nasIp !== '' ? $nasIp : $nasIdentifier,
            'reason' => 'invalid_operator_name_mapping',
        ];
    }

    private function dispatchHostapdAction(array $target, array $endpoint): array
    {
        $locator = TableRegistry::getTableLocator();
        $details = $endpoint['details'] ?? [];
        $mac = (string)($target['callingstationid'] ?? '');
        $entryId = (int)($details['entry_id'] ?? 0);
        if ($mac === '' || $entryId <= 0) {
            return [
                'dispatched' => false,
                'ack' => false,
                'retryable' => false,
                'error' => 'missing_callingstationid_or_entry_id',
            ];
        }

        $command = sprintf('/etc/MESHdesk/utils/hostapd_disconnect.lua %s %d', escapeshellarg($mac), $entryId);
        if (($endpoint['deliveryMethod'] ?? '') === 'APDESK_HOSTAPD') {
            $apActions = $locator->get('ApActions');
            $entity = $apActions->newEntity([
                'ap_id' => (int)$details['ap_id'],
                'command' => $command,
                'action' => 'execute',
                'status' => 'awaiting',
            ]);
            $saved = $apActions->save($entity);

            return [
                'dispatched' => (bool)$saved,
                'ack' => (bool)$saved,
                'retryable' => !$saved,
                'details' => ['ap_action_id' => $saved ? $saved->id : null],
            ];
        }

        $nodeActions = $locator->get('NodeActions');
        $entity = $nodeActions->newEntity([
            'node_id' => (int)$details['node_id'],
            'command' => $command,
            'action' => 'execute',
            'status' => 'awaiting',
        ]);
        $saved = $nodeActions->save($entity);

        return [
            'dispatched' => (bool)$saved,
            'ack' => (bool)$saved,
            'retryable' => !$saved,
            'details' => ['node_action_id' => $saved ? $saved->id : null],
        ];
    }

    private function dispatchOwprovDisconnect(array $target, array $endpoint): array
    {
        $baseUrl = (string)$endpoint['endpoint'];
        $token = (string)Configure::read('Mdu.revocation.owprovToken', '');
        $http = new Client(['timeout' => 5]);
        $headers = ['Content-Type' => 'application/json'];
        if ($token !== '') {
            $headers['Authorization'] = 'Bearer ' . $token;
        }

        try {
            $response = $http->post(
                $baseUrl . '/api/v1/wifi/disconnect',
                json_encode([
                    'username' => $target['username'] ?? '',
                    'acctSessionId' => $target['acctsessionid'] ?? '',
                    'callingStationId' => $target['callingstationid'] ?? '',
                    'nasIdentifier' => $target['nasidentifier'] ?? '',
                    'nasIpAddress' => $target['nasipaddress'] ?? '',
                ]),
                ['headers' => $headers]
            );

            $ok = $response->isOk();

            return [
                'dispatched' => $ok,
                'ack' => $ok,
                'retryable' => !$ok,
                'error' => $ok ? null : ('owprov_http_' . $response->getStatusCode()),
            ];
        } catch (\Throwable $e) {
            return [
                'dispatched' => false,
                'ack' => false,
                'retryable' => true,
                'error' => 'owprov_exception: ' . $e->getMessage(),
            ];
        }
    }

    private function dispatchRadclientDisconnect(array $target, array $endpoint): array
    {
        $radclient = (string)Configure::read('Mdu.revocation.radclientPath', '/usr/bin/radclient');
        if (!is_executable($radclient)) {
            return [
                'dispatched' => false,
                'ack' => false,
                'retryable' => true,
                'error' => 'radclient_not_executable',
            ];
        }

        $attrs = [];
        if (!empty($target['acctsessionid'])) {
            $attrs[] = "Acct-Session-Id = '" . $this->escapeRadiusAttr((string)$target['acctsessionid']) . "'";
        }
        if (!empty($target['username'])) {
            $attrs[] = "User-Name = '" . $this->escapeRadiusAttr((string)$target['username']) . "'";
        }
        if (!empty($target['nasipaddress'])) {
            $attrs[] = "NAS-IP-Address = '" . $this->escapeRadiusAttr((string)$target['nasipaddress']) . "'";
        }
        if (!empty($target['nasidentifier'])) {
            $attrs[] = "NAS-Identifier = '" . $this->escapeRadiusAttr((string)$target['nasidentifier']) . "'";
        }
        if (!empty($target['callingstationid'])) {
            $attrs[] = "Calling-Station-Id = '" . $this->escapeRadiusAttr((string)$target['callingstationid']) . "'";
        }

        if ($attrs === []) {
            return [
                'dispatched' => false,
                'ack' => false,
                'retryable' => false,
                'error' => 'no_radius_disconnect_attributes',
            ];
        }

        $retries = max(1, (int)Configure::read('Mdu.revocation.coaRetries', 2));
        $timeout = max(1, (int)Configure::read('Mdu.revocation.coaTimeoutSeconds', 3));
        $dest = sprintf('%s:%d', (string)$endpoint['ip'], (int)$endpoint['port']);
        $secret = (string)$endpoint['secret'];

        $cmd = sprintf(
            '%s -c 1 -r %d -t %d -x %s disconnect %s',
            escapeshellcmd($radclient),
            $retries,
            $timeout,
            escapeshellarg($dest),
            escapeshellarg($secret)
        );

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $proc = proc_open($cmd, $descriptors, $pipes);
        if (!is_resource($proc)) {
            return [
                'dispatched' => false,
                'ack' => false,
                'retryable' => true,
                'error' => 'failed_to_spawn_radclient',
            ];
        }

        fwrite($pipes[0], implode(",\n", $attrs) . "\n");
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]) ?: '';
        $stderr = stream_get_contents($pipes[2]) ?: '';
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($proc);

        $combined = trim($stdout . "\n" . $stderr);
        if ($exitCode === 0 && preg_match('/Received\s+Disconnect-ACK/i', $combined) === 1) {
            return [
                'dispatched' => true,
                'ack' => true,
                'retryable' => false,
                'rawOutput' => substr($combined, 0, 1000),
            ];
        }

        if (preg_match('/Received\s+Disconnect-NAK/i', $combined) === 1) {
            return [
                'dispatched' => true,
                'ack' => false,
                'retryable' => true,
                'error' => 'disconnect_nak_received',
                'rawOutput' => substr($combined, 0, 1000),
            ];
        }

        return [
            'dispatched' => true,
            'ack' => false,
            'retryable' => true,
            'error' => 'disconnect_timeout_or_error',
            'rawOutput' => substr($combined, 0, 1000),
        ];
    }

    private function escapeRadiusAttr(string $value): string
    {
        return str_replace(["\\", "'", "\r", "\n"], ["\\\\", "\\'", '', ''], $value);
    }
}
