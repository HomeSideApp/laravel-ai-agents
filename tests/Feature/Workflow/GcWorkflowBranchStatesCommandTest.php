<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Tests\Feature\Workflow;

use HomeSide\AiAgents\Models\AiWorkflowBranchState;
use HomeSide\AiAgents\Models\AiWorkflowRun;
use HomeSide\AiAgents\Tests\TestCase;

/**
 * gc-branches: orphans (run row gone) and long-terminal states delete;
 * active or fresh-terminal states survive; --dry-run reports only.
 */
final class GcWorkflowBranchStatesCommandTest extends TestCase
{
    private function makeState(string $runStatus, string $runUpdatedAt): array
    {
        $run = AiWorkflowRun::create([
            'user_id' => 1,
            'definition_key' => 'test.gc',
            'definition_hash' => hash('sha256', 'plan'),
            'status' => $runStatus,
            'state' => '{}',
        ]);

        // Backdate the run's terminal timestamp.
        AiWorkflowRun::query()->whereKey($run->id)->update(['updated_at' => $runUpdatedAt]);

        $state = AiWorkflowBranchState::create([
            'ai_workflow_run_id' => $run->id,
            'branch_key' => 'heavy',
            'user_id' => 1,
            'state' => 'sealed',
            'state_hash' => hash('sha256', 'sealed'),
        ]);

        return [$run, $state];
    }

    public function test_orphans_delete_and_terminal_states_delete(): void
    {
        // Orphan: state whose run row never existed (simulate by creating then deleting).
        $run = AiWorkflowRun::create([
            'user_id' => 1,
            'definition_key' => 'test.gc',
            'definition_hash' => hash('sha256', 'plan'),
            'status' => 'ok',
        ]);
        $orphan = AiWorkflowBranchState::create([
            'ai_workflow_run_id' => $run->id,
            'branch_key' => 'orphaned',
            'user_id' => 1,
            'state' => 's',
            'state_hash' => hash('sha256', 's'),
        ]);
        AiWorkflowRun::query()->whereKey($run->id)->delete();

        // Long-terminal.
        [$longDone, $longDoneState] = $this->makeState('ok', now()->subDays(30)->toDateTimeString());

        // Fresh terminal: survives.
        [$freshDone, $freshDoneState] = $this->makeState('ok', now()->toDateTimeString());

        // Active: survives.
        [$active, $activeState] = $this->makeState('running', now()->toDateTimeString());

        $this->artisan('ai-agents:workflow:gc-branches')->assertExitCode(0);

        $this->assertSame(0, AiWorkflowBranchState::query()->whereKey($orphan->id)->count());
        $this->assertSame(0, AiWorkflowBranchState::query()->whereKey($longDoneState->id)->count());
        $this->assertSame(1, AiWorkflowBranchState::query()->whereKey($freshDoneState->id)->count());
        $this->assertSame(1, AiWorkflowBranchState::query()->whereKey($activeState->id)->count());

        // The deleted run cascade already removed the orphan row on SQL
        // delete; assert it was never double-counted as evidence.
        $this->assertSame(2, AiWorkflowBranchState::query()->count());
    }

    public function test_dry_run_deletes_nothing(): void
    {
        [$longDone, $state] = $this->makeState('error', now()->subDays(30)->toDateTimeString());

        $this->artisan('ai-agents:workflow:gc-branches', ['--dry-run' => true])->assertExitCode(0);

        $this->assertSame(1, AiWorkflowBranchState::query()->whereKey($state->id)->count());
    }
}
