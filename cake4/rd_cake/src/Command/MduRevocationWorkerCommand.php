<?php
declare(strict_types=1);

namespace App\Command;

use App\Service\Mdu\MduRevocationService;
use Cake\Command\Command;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Console\ConsoleOptionParser;

/**
 * Durable worker command for processing asynchronous MDU Wi-Fi revocation operations.
 *
 * Usage:
 *   bin/cake mdu:revocation-worker --once
 *   bin/cake mdu:revocation-worker --operation-id=rev-123
 */
class MduRevocationWorkerCommand extends Command
{
    public static function defaultName(): string
    {
        return 'mdu:revocation-worker';
    }

    public function buildOptionParser(ConsoleOptionParser $parser): ConsoleOptionParser
    {
        $parser
            ->setDescription('Process pending and retryable MDU Wi-Fi revocation operations.')
            ->addOption('once', [
                'help' => 'Run one sweep and exit (suitable for cron).',
                'boolean' => true,
                'default' => false,
            ])
            ->addOption('operation-id', [
                'help' => 'Process a single revocation operationId.',
                'default' => '',
            ])
            ->addOption('limit', [
                'help' => 'Maximum operations per sweep.',
                'default' => '25',
            ])
            ->addOption('sleep', [
                'help' => 'Seconds to sleep between continuous sweeps.',
                'default' => '2',
            ])
            ->addOption('worker-id', [
                'help' => 'Explicit worker identifier.',
                'default' => '',
            ]);

        return $parser;
    }

    public function execute(Arguments $args, ConsoleIo $io): int
    {
        $service = new MduRevocationService();
        $workerId = trim((string)$args->getOption('worker-id'));
        if ($workerId === '') {
            $workerId = sprintf('worker-%s-%d-%s', gethostname() ?: 'rd', getmypid() ?: 0, bin2hex(random_bytes(3)));
        }

        $singleOpId = trim((string)$args->getOption('operation-id'));
        if ($singleOpId !== '') {
            $res = $service->processOperation($singleOpId, $workerId);
            $io->out((string)json_encode($res));

            return self::CODE_SUCCESS;
        }

        $limit = max(1, (int)$args->getOption('limit'));
        $once = (bool)$args->getOption('once');
        $sleepSeconds = max(1, (int)$args->getOption('sleep'));

        do {
            $results = $service->processPendingOperations($workerId, $limit);
            if ($results !== []) {
                $io->out(sprintf('Processed %d MDU revocation operation(s).', count($results)));
            }
            if ($once) {
                break;
            }
            sleep($sleepSeconds);
        } while (true);

        return self::CODE_SUCCESS;
    }
}
