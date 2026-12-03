<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Tests\Feature\Workflow;

use HomeSide\AiAgents\Models\AiWorkflowEvent;
use HomeSide\AiAgents\Models\AiWorkflowRun;
use HomeSide\AiAgents\Tests\TestCase;
use Illuminate\Support\Facades\Schema;

/**
 * Migration smoke: the workflow tables exist under the package's
 * migration conventions (and the tenant variant loads cleanly).
 */
final class WorkflowMigrationsSmokeTest extends TestCase
{
    public function test_tables_exist(): void
    {
        $this->assertTrue(Schema::hasTable('ai_workflow_runs'));
        $this->assertTrue(Schema::hasTable('ai_workflow_events'));
    }

    public function test_event_belongs_to_run(): void
    {
        $run = AiWorkflowRun::create([
            'definition_key' => 't.pipeline',
            'definition_hash' => hash('sha256', 'plan'),
            'status' => 'running',
        ]);

        AiWorkflowEvent::create([
            'ai_workflow_run_id' => $run->id,
            'type' => 'started',
        ]);

        $this->assertSame(1, AiWorkflowRun::count());
        $this->assertSame('started', AiWorkflowEvent::firstOrFail()->type);
        $this->assertSame($run->id, AiWorkflowEvent::firstOrFail()->run?->id);
    }
}
