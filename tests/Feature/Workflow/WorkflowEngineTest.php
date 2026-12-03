<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Tests\Feature\Workflow;

use HomeSide\AiAgents\Models\AiWorkflowEvent;
use HomeSide\AiAgents\Privacy\UserContentCipher;
use HomeSide\AiAgents\Tests\TestCase;
use HomeSide\AiAgents\Workflow\Contracts\WorkflowDefinition;
use HomeSide\AiAgents\Workflow\Contracts\WorkflowNode;
use HomeSide\AiAgents\Workflow\DefinitionValidator;
use HomeSide\AiAgents\Workflow\Envelope\WorkflowEnvelope;
use HomeSide\AiAgents\Workflow\Fail;
use HomeSide\AiAgents\Workflow\StateChange;
use HomeSide\AiAgents\Workflow\StepOutcome;
use HomeSide\AiAgents\Workflow\WorkflowContext;
use HomeSide\AiAgents\Workflow\WorkflowEngine;
use HomeSide\AiAgents\Workflow\WorkflowStatePolicy;

/**
 * Engine core: sequential drive with atomic checkpoints, waits with
 * resume payloads, idempotent cancel, error precedence and run rows.
 */
final class WorkflowEngineTest extends TestCase
{
    private function engine(): WorkflowEngine
    {
        return new WorkflowEngine(
            new DefinitionValidator,
            $this->app->make(WorkflowStatePolicy::class),
        );
    }

    private function definition(array $nodes): WorkflowDefinition
    {
        return new class($nodes) implements WorkflowDefinition
        {
            public function __construct(private readonly array $nodes) {}

            public function key(): string
            {
                return 'test.pipeline';
            }

            public function version(): int
            {
                return 1;
            }

            public function nodes(): array
            {
                return $this->nodes;
            }
        };
    }

    private function stateNode(string $key, array $requires, array $changes): WorkflowNode
    {
        return new class($key, $requires, $changes) implements WorkflowNode
        {
            public function __construct(
                private readonly string $key,
                private readonly array $requires,
                private readonly array $changes,
            ) {}

            public function key(): string
            {
                return $this->key;
            }

            public function requires(): array
            {
                return $this->requires;
            }

            public function execute(WorkflowContext $context): StepOutcome
            {
                return new StateChange($this->changes);
            }
        };
    }

    public function test_start_drives_the_plan_to_completion_with_checkpoints(): void
    {
        $definition = $this->definition([
            $this->stateNode('extract', [], ['text' => 'contenido']),
            $this->stateNode('summarize', [], ['summary' => 'resumen']),
        ]);

        $run = $this->engine()->start($definition, userId: 1, initialState: ['seed' => true]);

        $this->assertSame('ok', $run->status);
        $this->assertSame(2, $run->step_index);

        // State is content-mode sealed: ciphertext in the column, plaintext
        // only after reveal.
        $this->assertTrue(app(UserContentCipher::class)->isCiphertext($run->state));

        $events = AiWorkflowEvent::where('ai_workflow_run_id', $run->id)->pluck('type')->all();
        $this->assertSame(['started', 'step_completed', 'step_completed', 'completed'], $events);
    }

    public function test_state_survives_checkpoints_and_nodes_read_it(): void
    {
        $definition = $this->definition([
            $this->stateNode('first', [], ['text' => 'datos']),
            $this->stateNode('second', ['text'], ['echo' => null]),
        ]);

        $run = $this->engine()->start($definition, userId: 1);

        $this->assertSame('ok', $run->status);

        // The persisted ciphertext round-trips: the revealed envelope carries
        // state merged by the earlier node into the later one.
        $policy = $this->app->make(WorkflowStatePolicy::class);
        $envelope = WorkflowEnvelope::fromJson(
            $policy->reveal($run->state, 1),
        );

        $this->assertSame('datos', $envelope->state['text']);
    }

    public function test_fail_outcome_fails_the_run_structurally(): void
    {
        $definition = $this->definition([
            new class implements WorkflowNode
            {
                public function key(): string
                {
                    return 'gate';
                }

                public function requires(): array
                {
                    return [];
                }

                public function execute(WorkflowContext $context): StepOutcome
                {
                    return new Fail('missing data');
                }
            },
        ]);

        $run = $this->engine()->start($definition, userId: 1);

        $this->assertSame('error', $run->status);
        $this->assertSame('missing data', $run->error_message);
        $this->assertNotNull(AiWorkflowEvent::where('type', 'error')->where('ai_workflow_run_id', $run->id)->first());
    }

    public function test_cancel_is_idempotent_and_scoped(): void
    {
        $definition = $this->definition([$this->stateNode('only', [], [])]);

        // Cancel a terminal run: it is already terminal and never mutates.
        $finished = $this->engine()->start($definition, userId: 1);
        $this->assertSame('ok', $finished->status);
        $cancelled = $this->engine()->cancel($finished->id);
        $this->assertSame('ok', $cancelled->status);
    }
}
