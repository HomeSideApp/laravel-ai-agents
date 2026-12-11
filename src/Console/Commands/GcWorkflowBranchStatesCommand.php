<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Console\Commands;

use HomeSide\AiAgents\Models\AiWorkflowBranchState;
use Illuminate\Console\Command;

class GcWorkflowBranchStatesCommand extends Command
{
    protected $signature = 'ai-agents:workflow:gc-branches
        {--older-than=7 : Delete states of runs terminal for at least this many days (or orphans of deleted runs)}
        {--dry-run : Report what would be deleted without deleting}';

    protected $description = 'Delete offloaded branch states that are orphaned or belong to long-terminal runs';

    /**
     * Two sweep criteria:
     *
     * 1. Orphans: states whose run row no longer exists (should be rare —
     *    the FK cascades — but covers deleted-run edge cases).
     * 2. Long-terminal runs: states of runs in ok/error/cancelled for
     *    older-than days (the engine cleans up at completion; this sweep
     *    catches runs that completed before the feature existed, plus
     *    evidence-retention discipline for OPS hosts).
     */
    public function handle(): int
    {
        $olderThan = max(0, (int) $this->option('older-than'));
        $dryRun = (bool) $this->option('dry-run');
        $cutoff = now()->subDays($olderThan);

        // Orphans: run row gone.
        $orphans = AiWorkflowBranchState::query()
            ->whereNotIn('ai_workflow_run_id', fn ($q) => $q->select('id')->from('ai_workflow_runs'))
            ->pluck('id');

        // Long-terminal runs.
        $terminal = AiWorkflowBranchState::query()
            ->whereIn('ai_workflow_run_id', fn ($q) => $q
                ->select('id')
                ->from('ai_workflow_runs')
                ->whereIn('status', ['ok', 'error', 'cancelled'])
                ->where('updated_at', '<=', $cutoff))
            ->pluck('id');

        $toDelete = $orphans->merge($terminal)->unique()->values();

        $this->info(sprintf(
            '%s: %d orphan(s), %d long-terminal state(s) — %d total.',
            $dryRun ? 'DRY RUN' : 'Sweep',
            $orphans->count(),
            $terminal->count(),
            $toDelete->count(),
        ));

        if ($toDelete->isEmpty() || $dryRun) {
            return self::SUCCESS;
        }

        AiWorkflowBranchState::query()->whereIn('id', $toDelete->all())->delete();

        $this->info(sprintf('Deleted %d branch state(s).', $toDelete->count()));

        return self::SUCCESS;
    }
}
