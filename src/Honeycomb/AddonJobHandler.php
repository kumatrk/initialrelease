<?php

declare(strict_types=1);

namespace SimpleKuma\Honeycomb;

/**
 * Processes one honeycomb_addon_jobs row in time-boxed ticks.
 * Addons register via HoneycombKernel::addJobHandler().
 */
interface AddonJobHandler
{
    public function addonSlug(): string;

    /**
     * Whether this handler owns the given job_type for its slug.
     */
    public function supports(string $jobType): bool;

    /**
     * Advance the job. May return before completion; worker re-queues while status=running/pending.
     *
     * @param array{
     *   id: int,
     *   addon_slug: string,
     *   job_type: string,
     *   status: string,
     *   progress_pct: int,
     *   progress_message: ?string,
     *   payload: array<string, mixed>,
     *   result: array<string, mixed>
     * } $job
     * @return array{
     *   status: 'running'|'completed'|'failed'|'cancelled',
     *   progress_pct: int,
     *   progress_message?: string,
     *   result?: array<string, mixed>
     * }
     */
    public function processTick(array $job, float $deadlineUnix): array;
}
