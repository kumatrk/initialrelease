<?php

declare(strict_types=1);

namespace SimpleKuma\Honeycomb;

use SimpleKuma\Logger;
use Throwable;

/**
 * Runs CostSyncJob implementations from enabled addons. One crontab for all Honeycomb jobs.
 */
final class CronDispatcher
{
    public function __construct(
        private AddonLoader $loader,
        private ?Logger $logger = null
    ) {
        $this->logger = $logger ?? new Logger();
    }

    /**
     * @return array{jobs: int, ok: int, failed: int, messages: list<string>}
     */
    public function run(): array
    {
        $kernel = $this->loader->kernel();
        $jobs = $kernel->costSyncJobs();
        $messages = [];
        $ok = 0;
        $failed = 0;
        $jobCount = 0;

        foreach ($jobs as $job) {
            $jobCount++;
            try {
                $result = $job->run();
                $line = $job->slug() . ': ' . ($result['message'] ?? ($result['ok'] ? 'ok' : 'failed'));
                $messages[] = $line;
                if (!empty($result['ok'])) {
                    $ok++;
                } else {
                    $failed++;
                }
                $this->logger->logDetail('Honeycomb job ' . $job->slug(), $result);
            } catch (Throwable $e) {
                $failed++;
                $messages[] = $job->slug() . ': ' . $e->getMessage();
                $this->logger->logDetail('Honeycomb job exception', [
                    'slug' => $job->slug(),
                    'error' => $e->getMessage(),
                ]);
            }
        }

        if ($jobs === []) {
            $messages[] = 'No Honeycomb cost-sync jobs registered (no addons with cost_sync enabled).';
        }

        // Advance on-demand addon jobs (export/import, etc.)
        try {
            $store = new AddonJobStore($kernel->db());
            if ($store->tableReady() && $kernel->jobHandlers() !== []) {
                $worker = new AddonJobWorker($kernel, $store);
                $tick = $worker->tick(25.0, 5);
                $jobCount += (int) $tick['ticked'];
                $ok += (int) $tick['completed'];
                $failed += (int) $tick['failed'];
                foreach ($tick['messages'] as $line) {
                    $messages[] = 'addon_job: ' . $line;
                }
                $this->logger->logDetail('Honeycomb addon job worker', $tick);
            }
        } catch (Throwable $e) {
            $failed++;
            $messages[] = 'addon_job_worker: ' . $e->getMessage();
            $this->logger->logDetail('Honeycomb addon job worker exception', [
                'error' => $e->getMessage(),
            ]);
        }

        if ($jobCount === 0 && $messages === []) {
            $this->logger->logDetail('Honeycomb cron: no jobs', []);
        }

        return [
            'jobs' => $jobCount,
            'ok' => $ok,
            'failed' => $failed,
            'messages' => $messages,
        ];
    }
}
