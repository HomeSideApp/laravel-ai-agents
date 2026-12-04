<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Tests\Feature\Workflow;

use HomeSide\AiAgents\Models\AiWorkflowEvent;
use HomeSide\AiAgents\Models\AiWorkflowRun;
use HomeSide\AiAgents\Tests\TestCase;
use HomeSide\AiAgents\Workflow\Branch;
use HomeSide\AiAgents\Workflow\Contracts\WorkflowNode;
use HomeSide\AiAgents\Workflow\Contracts\WorkflowPlannedDefinition;
use HomeSide\AiAgents\Workflow\DefinitionValidator;
use HomeSide\AiAgents\Workflow\Envelope\WorkflowEnvelope;
use HomeSide\AiAgents\Workflow\StateChange;
use HomeSide\AiAgents\Workflow\StepOutcome;
use HomeSide\AiAgents\Workflow\WaitFor;
use HomeSide\AiAgents\Workflow\WorkflowContext;
use HomeSide\AiAgents\Workflow\WorkflowEngine;
use HomeSide\AiAgents\Workflow\WorkflowStatePolicy;

/**
 * Waits inside branches: a branch WaitFor pauses the whole family (the
 * other branch keeps its committed state/pointer in the envelope);
 * resume applies the payload at the branch-scoped key, re-drives only
 * the unfinished branch, and the join completes afterwards.
 */
final class WorkflowBranchWaitTest extends TestCase
{
    private function engine(): WorkflowEngine
    {
        return new WorkflowEngine(
            new DefinitionValidator,
            $this->app->make(WorkflowStatePolicy::class),
        );
    }

    private function plannedDefinition(): WorkflowPlannedDefinition
    {
        $fork = new class implements WorkflowNode
        {
            public function key(): string
            {
                return 'fork';
            }

            public function requires(): array
            {
                return [];
            }

            public function execute(WorkflowContext $context): StepOutcome
            {
                return new Branch(
                    branches: ['left' => ['left_a', 'left_b'], 'right' => ['right_a']],
                    mergeInto: ['summary'],
                );
            }
        };

        // 'right' finishes in one step; 'left' waits before its last step.
        $rightA = new class implements WorkflowNode
        {
            public function key(): string
            {
                return 'right_a';
            }

            public function requires(): array
            {
                return [];
            }

            public function execute(WorkflowContext $context): StepOutcome
            {
                return new StateChange(['summary' => 'R']);
            }
        };

        $leftA = new class implements WorkflowNode
        {
            public function key(): string
            {
                return 'left_a';
            }

            public function requires(): array
            {
                return [];
            }

            public function execute(WorkflowContext $context): StepOutcome
            {
                return new StateChange(['half' => 'done']);
            }
        };

        $leftB = new class implements WorkflowNode
        {
            public function key(): string
            {
                return 'left_b';
            }

            public function requires(): array
            {
                return [];
            }

            public function execute(WorkflowContext $context): StepOutcome
            {
                if (! array_key_exists('branch.left_b.decision', $context->state)) {
                    return new WaitFor('decision', '¿Aprueba la izquierda?');
                }

                return new StateChange(['summary' => 'L:'.$context->state['branch.left_b.decision']]);
            }
        };

        $finalize = new class implements WorkflowNode
        {
            public function key(): string
            {
                return 'finalize';
            }

            public function requires(): array
            {
                return [];
            }

            public function execute(WorkflowContext $context): StepOutcome
            {
                return new StateChange(['done' => true]);
            }
        };

        return new class([$fork, $rightA, $leftA, $leftB, $finalize], ['fork', 'finalize']) implements WorkflowPlannedDefinition
        {
            public function __construct(
                private readonly array $nodes,
                private readonly array $plan,
            ) {}

            public function key(): string
            {
                return 'test.branch-wait';
            }

            public function version(): int
            {
                return 1;
            }

            public function nodes(): array
            {
                return $this->nodes;
            }

            public function plan(): array
            {
                return $this->plan;
            }
        };
    }

    private function startPausedRun(): AiWorkflowRun
    {
        $definition = $this->plannedDefinition();

        return (new WorkflowEngine(
            new DefinitionValidator,
            $this->app->make(WorkflowStatePolicy::class),
        ))->start($definition, userId: 1);
    }

    public function test_branch_wait_pauses_the_family_freezing_the_pointer(): void
    {
        $run = $this->startPausedRun();

        $this->assertSame('paused', $run->status);
        $this->assertStringStartsWith('branch.left_b.', (string) $run->wait_key, 'The wait key is branch-scoped.');

        $policy = $this->app->make(WorkflowStatePolicy::class);
        $envelope = WorkflowEnvelope::fromJson(
            $policy->reveal($run->state, 1),
        );

        // The right branch completed and froze; the left branch retains its
        // committed step and waits at pointer 1 (its last step).
        $this->assertSame('R', $envelope->branches['right']['summary'] ?? null);
        $this->assertSame(1, $envelope->branchPointers['right'] ?? null);
        $this->assertSame(1, $envelope->branchPointers['left'] ?? null, 'The left branch froze before its final step.');
    }

    public function test_resume_reapplies_only_the_waiting_branch_and_joins(): void
    {
        $run = $this->startPausedRun();

        $resumed = $this->engine()->resume($run->id, $this->plannedDefinition(), 'approved');

        $events = AiWorkflowEvent::where('ai_workflow_run_id', $run->id)->orderBy('created_at')->get(['type', 'node_key', 'message'])->all();
        foreach ($events as $ev) {
        }

        $this->assertSame('ok', $resumed->status);

        $policy = $this->app->make(WorkflowStatePolicy::class);
        $envelope = WorkflowEnvelope::fromJson(
            $policy->reveal($resumed->state, 1),
        );

        $this->assertSame('L:approved', $envelope->state['left.summary'] ?? null, 'Merged from the resumed branch.');
        $this->assertSame('R', $envelope->state['right.summary'] ?? null);
        $this->assertArrayNotHasKey('fork_pause_node', $envelope->state);
    }

    public function test_waiting_branch_leaves_a_pause_event(): void
    {
        $run = $this->startPausedRun();

        $this->assertNotNull(
            AiWorkflowEvent::where('ai_workflow_run_id', $run->id)
                ->where('type', 'paused')
                ->first(),
        );
    }
}
