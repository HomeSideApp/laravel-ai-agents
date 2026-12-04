<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Console\Commands;

use Carbon\Carbon;
use HomeSide\AiAgents\Jobs\ResumeWorkflowRunJob;
use HomeSide\AiAgents\Models\AiWorkflowRun;
use Illuminate\Console\Command;

class ResumeDueWorkflowsCommand extends Command
{
    protected $signature = 'ai-agents:workflow:resume-due
        {--limit=50 : Max scheduled waits to dispatch per pass}';

    protected $description = 'Dispatch queued resumes for workflow runs whose scheduled wake time has arrived';

    /**
     * Find paused runs with an expired wait_wake_at in metadata and
     * dispatch the resume job with the recorded wake payload. Idempotent:
     * the job itself is a no-op if the run already moved on, and the
     * metadata marker (wait_wake_at) disappears when the engine resumes
     * (a paused run gets a new wait record or a terminal status).
     */
    public function handle(): int
    {
        $limit = max(1, (int) $this->option('limit'));

        // JSON comparison is driver-dependent (sqlite lacks JSON_UNQUOTE);
        // fetch candidates by marker only, then compare the wake time in
        // PHP. The paused+marker combination is small by construction.
        $candidates = AiWorkflowRun::query()
            ->where('status', AiWorkflowRun::STATUS_PAUSED)
            ->whereNotNull('metadata->wait_wake_at')
            ->orderBy('updated_at')
            ->limit(max(200, $limit * 4))
            ->get();

        $now = now();
        $dispatched = 0;

        foreach ($candidates as $run) {
            $metadata = (array) ($run->metadata ?? []);
            $wakeAtRaw = $metadata['wait_wake_at'] ?? null;

            if (! is_string($wakeAtRaw)) {
                continue;
            }

            $wakeAt = Carbon::parse($wakeAtRaw);

            if ($wakeAt->greaterThan($now)) {
                continue;
            }

            ResumeWorkflowRunJob::dispatch($run->id, $run->metadata['wait_wake_payload'] ?? null);
            $dispatched++;

            if ($dispatched >= $limit) {
                break;
            }
        }

        $this->info(sprintf('Dispatched %d scheduled resume(s).', $dispatched));

        return self::SUCCESS;
    }
}
