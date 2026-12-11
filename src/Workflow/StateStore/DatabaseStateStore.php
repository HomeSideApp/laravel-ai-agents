<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Workflow\StateStore;

use HomeSide\AiAgents\Models\AiWorkflowBranchState;
use HomeSide\AiAgents\Models\AiWorkflowRun;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Database-backed BranchStateStore: one row per (run, branch), keyed
 * idempotently. The reference is the row UUID. Reads verify the stored
 * state_hash against the returned plaintext — a mismatch (tampered or
 * partially-written row) fails loudly instead of feeding the engine a
 * forged state.
 */
final class DatabaseStateStore implements BranchStateStore
{
    public function put(string $runId, string $branchKey, string $serializedState): string
    {
        return DB::transaction(function () use ($runId, $branchKey, $serializedState): string {
            $userId = AiWorkflowRun::query()->whereKey($runId)->value('user_id');

            $existing = AiWorkflowBranchState::query()
                ->where('ai_workflow_run_id', $runId)
                ->where('branch_key', $branchKey)
                ->first();

            if ($existing !== null) {
                $existing->state = $serializedState;
                $existing->state_hash = hash('sha256', $serializedState);
                $existing->save();

                return $existing->id;
            }

            $row = AiWorkflowBranchState::create([
                'ai_workflow_run_id' => $runId,
                'branch_key' => $branchKey,
                'user_id' => $userId,
                'state' => $serializedState,
                'state_hash' => hash('sha256', $serializedState),
            ]);

            return $row->id;
        });
    }

    public function get(string $reference): string
    {
        /** @var AiWorkflowBranchState|null $row */
        $row = AiWorkflowBranchState::query()->find($reference);

        if ($row === null) {
            throw new RuntimeException(sprintf('Branch state reference [%s] not found.', $reference));
        }

        if (! hash_equals($row->state_hash, hash('sha256', (string) $row->state))) {
            throw new RuntimeException(sprintf(
                'Branch state [%s] failed its integrity check; refusing to feed a forged state to the engine.',
                $reference,
            ));
        }

        return (string) $row->state;
    }

    public function delete(string $reference): void
    {
        AiWorkflowBranchState::query()->whereKey($reference)->delete();
    }
}
