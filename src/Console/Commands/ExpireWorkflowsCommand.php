<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Console\Commands;

use Carbon\Carbon;
use HomeSide\AiAgents\Models\AiWorkflowEvent;
use HomeSide\AiAgents\Models\AiWorkflowRun;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ExpireWorkflowsCommand extends Command
{
    protected $signature = 'ai-agents:workflow:expire
        {--limit=100 : Max runs to expire per pass}';

    protected $description = 'Mark paused workflow runs whose wait TTL has expired as errors (stale waits never sit forever)';

    /**
     * Paused runs with wait_expires_at in the past become errors (stale
     * reason). Idempotent: already-terminal runs are untouchable, and
     * the metadata marker disappears once the engine transitions.
     */
    public function handle(): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $now = now();

        $candidates = AiWorkflowRun::query()
            ->where('status', AiWorkflowRun::STATUS_PAUSED)
            ->whereNotNull('metadata->wait_expires_at')
            ->orderBy('updated_at')
            ->limit(max(200, $limit * 2))
            ->get();

        $expired = 0;

        foreach ($candidates as $run) {
            $metadata = (array) ($run->metadata ?? []);
            $expiresRaw = $metadata['wait_expires_at'] ?? null;

            if (! is_string($expiresRaw)) {
                continue;
            }

            if (Carbon::parse($expiresRaw)->greaterThan($now)) {
                continue;
            }

            DB::transaction(function () use ($run, $expiresRaw): void {
                $run->status = AiWorkflowRun::STATUS_ERROR;
                $run->error_message = sprintf(
                    'Wait [%s] expired at %s without a resume.',
                    (string) $run->wait_key,
                    $expiresRaw,
                );
                $run->save();

                AiWorkflowEvent::create([
                    'ai_workflow_run_id' => $run->id,
                    'type' => 'error',
                    'node_key' => $run->node_key,
                    'message' => 'Wait TTL expired.',
                ]);
            });

            $expired++;

            if ($expired >= $limit) {
                break;
            }
        }

        $this->info(sprintf('Expired %d stale paused run(s).', $expired));

        return self::SUCCESS;
    }
}
