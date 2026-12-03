<?php
declare(strict_types=1);

namespace App\Command;

use Cake\Command\Command;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Console\ConsoleOptionParser;
use Cake\I18n\FrozenTime;

/**
 * CLI utility to manage scoped MDU service authentication clients.
 *
 * Examples:
 *   bin/cake mdu:service-client create --client-id=mdu-core --name="MDU Core"
 *   bin/cake mdu:service-client list
 *   bin/cake mdu:service-client revoke --client-id=mdu-core
 */
class MduServiceClientCommand extends Command
{
    public static function defaultName(): string
    {
        return 'mdu:service-client';
    }

    public function buildOptionParser(ConsoleOptionParser $parser): ConsoleOptionParser
    {
        $parser
            ->setDescription('Create, list, or revoke scoped MDU API service clients.')
            ->addArgument('action', [
                'help' => 'Action: create, list, or revoke',
                'required' => true,
                'choices' => ['create', 'list', 'revoke'],
            ])
            ->addOption('client-id', [
                'help' => 'Unique client_id',
                'default' => '',
            ])
            ->addOption('name', [
                'help' => 'Human-readable service client name',
                'default' => 'MDU Service Client',
            ])
            ->addOption('scopes', [
                'help' => 'Comma-separated scopes',
                'default' => 'mdu:ppsk:read,mdu:ppsk:write,mdu:ppsk:revoke,mdu:ppsk:secret:read',
            ])
            ->addOption('cloud-id', [
                'help' => 'Optional cloud_id tenant restriction',
                'default' => '',
            ])
            ->addOption('realm-id', [
                'help' => 'Optional realm_id tenant restriction',
                'default' => '',
            ]);

        return $parser;
    }

    public function execute(Arguments $args, ConsoleIo $io): int
    {
        $action = (string)$args->getArgument('action');
        $table = $this->fetchTable('MduServiceClients');

        if ($action === 'list') {
            $rows = $table->find()->order(['id' => 'ASC'])->all();
            foreach ($rows as $row) {
                $io->out(sprintf(
                    '%s | active=%d | prefix=%s | scopes=%s',
                    $row->client_id,
                    (int)$row->active,
                    $row->token_prefix,
                    $row->scopes
                ));
            }

            return self::CODE_SUCCESS;
        }

        $clientId = trim((string)$args->getOption('client-id'));
        if ($clientId === '') {
            $io->err('--client-id is required.');

            return self::CODE_ERROR;
        }

        if ($action === 'revoke') {
            $updated = $table->updateAll(['active' => 0, 'modified' => FrozenTime::now('UTC')], ['client_id' => $clientId]);
            $io->out(sprintf('Revoked %d service client(s) matching "%s".', $updated, $clientId));

            return self::CODE_SUCCESS;
        }

        $rawToken = 'mdu_svc_' . bin2hex(random_bytes(24));
        $scopes = array_values(array_filter(array_map('trim', explode(',', (string)$args->getOption('scopes')))));
        $cloudIdOpt = trim((string)$args->getOption('cloud-id'));
        $realmIdOpt = trim((string)$args->getOption('realm-id'));

        $entity = $table->newEntity([
            'client_id' => $clientId,
            'name' => (string)$args->getOption('name'),
            'token_hash' => hash('sha256', $rawToken),
            'token_prefix' => substr($rawToken, 0, 14),
            'scopes' => json_encode($scopes),
            'cloud_id' => $cloudIdOpt !== '' ? (int)$cloudIdOpt : null,
            'realm_id' => $realmIdOpt !== '' ? (int)$realmIdOpt : null,
            'active' => 1,
        ]);

        if (!$table->save($entity)) {
            $io->err('Failed to save service client: ' . json_encode($entity->getErrors()));

            return self::CODE_ERROR;
        }

        $io->out('Created MDU service client "' . $clientId . '". Store this bearer token securely (shown once):');
        $io->out($rawToken);

        return self::CODE_SUCCESS;
    }
}
