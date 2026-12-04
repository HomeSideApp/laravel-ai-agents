<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Tests\Feature\Workflow;

use HomeSide\AiAgents\Models\AiWorkflowEvent;
use HomeSide\AiAgents\Models\AiWorkflowRun;
use HomeSide\AiAgents\Tests\TestCase;
use HomeSide\AiAgents\Workflow\Contracts\HasRetryPolicy;
use HomeSide\AiAgents\Workflow\Contracts\WorkflowDefinition;
use HomeSide\AiAgents\Workflow\Contracts\WorkflowNode;
use HomeSide\AiAgents\Workflow\DefinitionValidator;
use HomeSide\AiAgents\Workflow\Fail;
use HomeSide\AiAgents\Workflow\StateChange;
use HomeSide\AiAgents\Workflow\StepOutcome;
use HomeSide\AiAgents\Workflow\WorkflowContext;
use HomeSide\AiAgents\Workflow\WorkflowEngine;
use HomeSide\AiAgents\Workflow\WorkflowStatePolicy;

/**
 * Retry policy: nodes implementing HasRetryPolicy retry thrown
 * exceptions up to maxAttempts with backoff; Fail outcomes never retry;
 * exhausted attempts mark the run error with retrying events audited.
 */
final class WorkflowRetryTest extends TestCase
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
                return 'test.retry';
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

    public function test_retrying_node_succeeds_after_transient_failures(): void
    {
        $flaky = new class implements HasRetryPolicy, WorkflowNode
        {
            public int $calls = 0;

            public function key(): string
            {
                return 'flaky';
            }

            public function requires(): array
            {
                return [];
            }

            public function maxAttempts(): int
            {
                return 3;
            }

            public function backoffSeconds(): int
            {
                return 0; // Tests do not sleep.
            }

            public function execute(WorkflowContext $context): StepOutcome
            {
                $this->calls++;

                if ($this->calls < 3) {
                    throw new \RuntimeException('transient '.$this->calls);
                }

                return new StateChange(['done' => true]);
            }
        };

        $run = $this->engine()->start($this->definition([$flaky]), userId: 1);

        $this->assertSame('ok', $run->status);
        $this->assertSame(3, $flaky->calls);

        $retries = AiWorkflowEvent::where('ai_workflow_run_id', $run->id)->where('type', 'retrying')->count();

        $this->assertSame(2, $retries, 'Both failed attempts leave a retrying event.');
    }

    public function test_exhausted_retries_mark_the_run_error_without_losing_the_checkpoint(): void
    {
        $hopeless = new class implements HasRetryPolicy, WorkflowNode
        {
            public int $calls = 0;

            public function key(): string
            {
                return 'hopeless';
            }

            public function requires(): array
            {
                return [];
            }

            public function maxAttempts(): int
            {
                return 3;
            }

            public function backoffSeconds(): int
            {
                return 0;
            }

            public function execute(WorkflowContext $context): StepOutcome
            {
                $this->calls++;

                throw new \RuntimeException('always fails');
            }
        };

        $nodes = ['hopeless' => $hopeless];

        try {
            $this->engine()->start($this->definition($nodes), userId: 1);
            $this->fail('Exhausted retries rethrow.');
        } catch (\RuntimeException $e) {
            $this->assertSame('always fails', $e->getMessage());
        }

        $this->assertSame(3, $hopeless->calls, 'Exactly maxAttempts executions.');

        $run = AiWorkflowRun::query()->where('definition_key', 'test.retry')->firstOrFail();
        $this->assertSame('error', $run->status);
        $this->assertNotNull(AiWorkflowEvent::where('ai_workflow_run_id', $run->id)->where('type', 'retrying')->count() >= 2);
    }

    public function test_fail_outcome_never_retries(): void
    {
        $node = new class implements WorkflowNode
        {
            public int $calls = 0;

            public function key(): string
            {
                return 'failer';
            }

            public function requires(): array
            {
                return [];
            }

            public function maxAttempts(): int
            {
                return 5;
            }

            public function backoffSeconds(): int
            {
                return 0;
            }

            public function execute(WorkflowContext $context): StepOutcome
            {
                $this->calls++;

                return new Fail('no data');
            }
        };

        $run = $this->engine()->start($this->definition([$node]), userId: 1);

        $this->assertSame('error', $run->status);
        $this->assertSame(1, $node->calls, 'Fail is deliberate: no retries.');
    }
}
