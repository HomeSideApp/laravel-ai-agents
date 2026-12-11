<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Tests\Feature\Workflow;

use HomeSide\AiAgents\Models\AiWorkflowBranchState;
use HomeSide\AiAgents\Models\AiWorkflowRun;
use HomeSide\AiAgents\Tests\TestCase;
use HomeSide\AiAgents\Workflow\StateStore\DatabaseStateStore;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * DatabaseStateStore: idempotent put per (run, branch), reference
 * resolution with integrity verification, deletion.
 */
final class DatabaseStateStoreTest extends TestCase
{
    private AiWorkflowRun $run;

    private DatabaseStateStore $store;

    protected function setUp(): void
    {
        parent::setUp();

        $this->run = AiWorkflowRun::create([
            'user_id' => 1,
            'definition_key' => 'test.store',
            'definition_hash' => hash('sha256', 'plan'),
            'status' => 'running',
        ]);

        $this->store = new DatabaseStateStore;
    }

    public function test_table_exists_under_package_conventions(): void
    {
        $this->assertTrue(Schema::hasTable('ai_workflow_branch_states'));
    }

    public function test_put_assigns_a_reference_and_get_returns_the_state(): void
    {
        $reference = $this->store->put($this->run->id, 'left', '{"heavy": true}');

        $this->assertNotSame('', $reference);
        $this->assertSame('{"heavy": true}', $this->store->get($reference));
    }

    public function test_put_is_idempotent_per_run_and_branch(): void
    {
        $first = $this->store->put($this->run->id, 'left', 'v1');
        $second = $this->store->put($this->run->id, 'left', 'v2');

        $this->assertSame($first, $second, 'Re-puting replaces, not duplicates.');
        $this->assertSame('v2', $this->store->get($first));
        $this->assertSame(1, AiWorkflowBranchState::query()->where('ai_workflow_run_id', $this->run->id)->count());
    }

    public function test_get_fails_loudly_on_a_tampered_row(): void
    {
        $reference = $this->store->put($this->run->id, 'left', 'original');

        $row = AiWorkflowBranchState::query()->findOrFail($reference);
        $row->state = 'forged';
        $row->save();

        $this->expectException(\RuntimeException::class);

        $this->store->get($reference);
    }

    public function test_unknown_reference_fails_loudly(): void
    {
        $this->expectException(\RuntimeException::class);

        $this->store->get('00000000-0000-0000-0000-000000000000');
    }

    public function test_delete_is_a_noop_for_unknown_references(): void
    {
        $reference = $this->store->put($this->run->id, 'left', 'state');

        $this->store->delete($reference);
        $this->store->delete($reference); // Idempotent.

        $this->assertSame(0, AiWorkflowBranchState::query()->where('ai_workflow_run_id', $this->run->id)->count());
    }

    public function test_states_reference_their_run_with_a_cascade_fk(): void
    {
        // Behavior (SQL cascade) is driver-dependent in sqlite testbench;
        // the migration declares the cascade, and that declaration is the
        // contract this test pins.
        $fk = DB::selectOne(
            "SELECT \"sql\" FROM sqlite_master WHERE type = 'table' AND name = 'ai_workflow_branch_states'",
        );

        $this->assertNotNull($fk);
        $this->assertStringContainsString('cascade', strtolower((string) $fk->sql));
    }
}
