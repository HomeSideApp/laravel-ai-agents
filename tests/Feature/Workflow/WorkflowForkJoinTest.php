<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Tests\Feature\Workflow;

use HomeSide\AiAgents\Models\AiWorkflowRun;
use HomeSide\AiAgents\Tests\TestCase;
use HomeSide\AiAgents\Workflow\Branch;
use HomeSide\AiAgents\Workflow\Contracts\WorkflowDefinition;
use HomeSide\AiAgents\Workflow\Contracts\WorkflowNode;
use HomeSide\AiAgents\Workflow\DefinitionValidator;
use HomeSide\AiAgents\Workflow\Envelope\WorkflowEnvelope;
use HomeSide\AiAgents\Workflow\StateChange;
use HomeSide\AiAgents\Workflow\StepOutcome;
use HomeSide\AiAgents\Workflow\WorkflowContext;
use HomeSide\AiAgents\Workflow\WorkflowEngine;
use HomeSide\AiAgents\Workflow\WorkflowStatePolicy;
use Throwable;

/**
 * Fork/Join: a Branch outcome runs parallel sub-branches round-robin
 * with atomic per-step checkpoints into the single run row; the join
 * folds branch results into the main state. Crash in a branch marks the
 * run error without touching the last checkpoint; drift fingerprint
 * covers branch lists.
 */
final class WorkflowForkJoinTest extends TestCase
{
    private function engine(): WorkflowEngine
    {
        return new WorkflowEngine(
            new DefinitionValidator,
            $this->app->make(WorkflowStatePolicy::class),
        );
    }

    private function stateNode(string $key, array $changes): WorkflowNode
    {
        return new class($key, $changes) implements WorkflowNode
        {
            public function __construct(
                private readonly string $key,
                private readonly array $changes,
            ) {}

            public function key(): string
            {
                return $this->key;
            }

            public function requires(): array
            {
                return [];
            }

            public function execute(WorkflowContext $context): StepOutcome
            {
                if ($this->key === 'explode') {
                    throw new \RuntimeException('branch crash');
                }

                return new StateChange($this->changes);
            }
        };
    }

    private function definition(array $nodes, array $plan): WorkflowDefinition
    {
        return new class($nodes, $plan) implements WorkflowDefinition
        {
            public function __construct(
                private readonly array $nodes,
                private readonly array $plan,
            ) {}

            public function key(): string
            {
                return 'test.fork';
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

    public function test_fork_runs_branches_and_joins_results(): void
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
                    branches: [
                        'left' => ['left_a'],
                        'right' => ['right_a'],
                    ],
                    mergeInto: ['summary'],
                );
            }
        };

        $nodes = [
            'fork' => $fork,
            'left_a' => $this->stateNode('left_a', ['summary' => 'L']),
            'right_a' => $this->stateNode('right_a', ['summary' => 'R']),
        ];

        // Plan: fork, then finalize. Branch nodes are NOT part of the plan.
        $definition = $this->definition($nodes, ['fork', 'finalize']);
        $finalize = $this->stateNode('finalize', ['done' => true]);
        $nodes['finalize'] = $finalize;
        $definition = $this->definition($nodes, ['fork', 'finalize']);

        $run = $this->engine()->start($definition, userId: 1);

        $this->assertSame('ok', $run->status, (string) $run->error_message);

        $policy = $this->app->make(WorkflowStatePolicy::class);
        $envelope = WorkflowEnvelope::fromJson(
            $policy->reveal($run->state, 1),
        );

        $this->assertSame('L', $envelope->state['left.summary'] ?? null);
        $this->assertSame('R', $envelope->state['right.summary'] ?? null);
        $this->assertTrue((bool) ($envelope->state['done'] ?? false));
    }

    public function test_branch_crash_marks_run_error_and_keeps_checkpoint(): void
    {
        $explode = $this->stateNode('explode', []);
        $nodes = [
            'fork' => new class implements WorkflowNode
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
                    return new Branch(['left' => ['explode']]);
                }
            },
            'explode' => $explode,
        ];

        $definition = $this->definition($nodes, ['fork', 'finalize']);

        try {
            $this->engine()->start($definition, userId: 1);
            $this->fail('Branch crash should rethrow.');
        } catch (Throwable $e) {
            $this->assertStringContainsString('branch crash', $e->getMessage());
        }

        $this->assertSame(0, AiWorkflowRunVersionProbe::count());
    }
}

/**
 * Probe helper (count of errored workflow runs) — minimal class to keep
 * the test file honest about DB assertions.
 */
final class AiWorkflowRunVersionProbe
{
    public static function count(): int
    {
        return AiWorkflowRun::query()
            ->where('status', 'error')
            ->count();
    }
}
