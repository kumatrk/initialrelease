<?php

declare(strict_types=1);

namespace SimpleKuma\Honeycomb;

use Throwable;

/**
 * Time-boxed processor for honeycomb_addon_jobs.
 */
final class AddonJobWorker
{
    public function __construct(
        private HoneycombKernel $kernel,
        private AddonJobStore $store
    ) {
    }

    /**
     * Tick up to $maxJobs pending/running work. Returns summary.
     *
     * @return array{ticked: int, completed: int, failed: int, messages: list<string>}
     */
    public function tick(float $maxSeconds = 20.0, int $maxJobs = 3, ?string $addonSlug = null): array
    {
        $deadline = microtime(true) + max(1.0, $maxSeconds);
        $ticked = 0;
        $completed = 0;
        $failed = 0;
        $messages = [];

        while ($ticked < $maxJobs && microtime(true) < $deadline) {
            $job = $this->store->claimNext($addonSlug);
            if ($job === null) {
                break;
            }
            $ticked++;
            $handler = $this->findHandler((string) $job['addon_slug'], (string) $job['job_type']);
            if ($handler === null) {
                $this->store->updateProgress(
                    (int) $job['id'],
                    'failed',
                    (int) $job['progress_pct'],
                    'No job handler registered for this addon/type',
                    ['error' => 'no_handler']
                );
                $failed++;
                $messages[] = 'job#' . $job['id'] . ': no handler';
                continue;
            }
            try {
                $update = $handler->processTick($job, $deadline);
                $status = (string) ($update['status'] ?? 'running');
                $pct = (int) ($update['progress_pct'] ?? $job['progress_pct']);
                $msg = isset($update['progress_message']) ? (string) $update['progress_message'] : null;
                $result = isset($update['result']) && is_array($update['result']) ? $update['result'] : null;
                $this->store->updateProgress((int) $job['id'], $status, $pct, $msg, $result);
                if ($status === 'completed') {
                    $completed++;
                } elseif ($status === 'failed') {
                    $failed++;
                }
                $messages[] = 'job#' . $job['id'] . ': ' . $status . ' ' . ($msg ?? '');
            } catch (Throwable $e) {
                $this->store->updateProgress(
                    (int) $job['id'],
                    'failed',
                    (int) $job['progress_pct'],
                    'Exception: ' . $e->getMessage(),
                    ['error' => $e->getMessage()]
                );
                $failed++;
                $messages[] = 'job#' . $job['id'] . ': ' . $e->getMessage();
            }
        }

        return [
            'ticked' => $ticked,
            'completed' => $completed,
            'failed' => $failed,
            'messages' => $messages,
        ];
    }

    /**
     * Tick a specific job id (for poll-driven progress).
     *
     * @return array<string, mixed>|null Updated job row
     */
    public function tickJob(int $jobId, float $maxSeconds = 15.0): ?array
    {
        $job = $this->store->get($jobId);
        if ($job === null) {
            return null;
        }
        if (in_array((string) $job['status'], ['completed', 'failed', 'cancelled'], true)) {
            return $job;
        }
        $deadline = microtime(true) + max(1.0, $maxSeconds);
        $handler = $this->findHandler((string) $job['addon_slug'], (string) $job['job_type']);
        if ($handler === null) {
            $this->store->updateProgress(
                $jobId,
                'failed',
                (int) $job['progress_pct'],
                'No job handler registered',
                ['error' => 'no_handler']
            );

            return $this->store->get($jobId);
        }
        // Mark running
        $this->store->updateProgress(
            $jobId,
            'running',
            (int) $job['progress_pct'],
            (string) ($job['progress_message'] ?? 'Running')
        );
        $job = $this->store->get($jobId);
        if ($job === null) {
            return null;
        }
        try {
            $update = $handler->processTick($job, $deadline);
            $status = (string) ($update['status'] ?? 'running');
            $pct = (int) ($update['progress_pct'] ?? $job['progress_pct']);
            $msg = isset($update['progress_message']) ? (string) $update['progress_message'] : null;
            $result = isset($update['result']) && is_array($update['result']) ? $update['result'] : null;
            $this->store->updateProgress($jobId, $status, $pct, $msg, $result);
        } catch (Throwable $e) {
            $this->store->updateProgress(
                $jobId,
                'failed',
                (int) $job['progress_pct'],
                'Exception: ' . $e->getMessage(),
                ['error' => $e->getMessage()]
            );
        }

        return $this->store->get($jobId);
    }

    private function findHandler(string $slug, string $jobType): ?AddonJobHandler
    {
        foreach ($this->kernel->jobHandlers() as $handler) {
            if ($handler->addonSlug() === $slug && $handler->supports($jobType)) {
                return $handler;
            }
        }

        return null;
    }
}
