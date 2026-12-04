<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Tests\Feature\Workflow;

use HomeSide\AiAgents\Jobs\ResumeWorkflowRunJob;
use HomeSide\AiAgents\Models\AiWorkflowRun;
use HomeSide\AiAgents\Tests\TestCase;
use HomeSide\AiAgents\Workflow\Contracts\WorkflowDefinition;
use HomeSide\AiAgents\Workflow\Contracts\WorkflowNode;
use HomeSide\AiAgents\Workflow\DefinitionValidator;
use HomeSide\AiAgents\Workflow\ResolvesWorkflowDefinitions;
use HomeSide\AiAgents\Workflow\StateChange;
use HomeSide\AiAgents\Workflow\StepOutcome;
use HomeSide\AiAgents\Workflow\WaitFor;
use HomeSide\AiAgents\Workflow\WorkflowContext;
use HomeSide\AiAgents\Workflow\WorkflowEngine;
use HomeSide\AiAgents\Workflow\WorkflowStatePolicy;
use Illuminate\Support\Facades\Queue;

/**
 * Queued resume: the job re-drives a paused run with a payload through
 * the definition registry (drift refusal applies unchanged). Idempotent
 * on non-resumable statuses.
 */
final class ResumeWorkflowRunJobTest extends TestCase
{
    private function engine(): WorkflowEngine
    {
        return new WorkflowEngine(
            new DefinitionValidator,
            $this->app->make(WorkflowStatePolicy::class),
        );
    }

    private function startPausedRun(): AiWorkflowRun
    {
        $waiter = new class implements WorkflowNode
        {
            public function key(): string
            {
                return 'waiter';
            }

            public function requires(): array
            {
                return [];
            }

            public function execute(WorkflowContext $context): StepOutcome
            {
                if (! array_key_exists('input', $context->state)) {
                    return new WaitFor('input', 'Pasame el dato.');
                }

                return new StateChange(['received' => true]);
            }
        };

        $definition = new class([$waiter]) implements WorkflowDefinition
        {
            public function __construct(private readonly array $nodes) {}

            public function key(): string
            {
                return 'test.resume-job';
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

        $this->app->instance(
            ResolvesWorkflowDefinitions::class,
            new class($definition) implements ResolvesWorkflowDefinitions
            {
                public function __construct(private readonly WorkflowDefinition $definition) {}

                public function resolve(string $definitionKey, int $version): WorkflowDefinition
                {
                    return $this->definition;
                }
            },
        );

        return $this->engine()->start($definition, userId: 1);
    }

    public function test_job_dispatches_and_resumes_the_run(): void
    {
        Queue::fake();

        $run = $this->startPausedRun();

        ResumeWorkflowRunJob::dispatch($run->id, ['payload' => 'dato']);

        Queue::assertPushed(ResumeWorkflowRunJob::class);
    }

    public function test_job_resumes_the_paused_run_synchronously(): void
    {
        $run = $this->startPausedRun();

        (new ResumeWorkflowRunJob($run->id, ['payload' => 'dato'], null))
            ->handle(
                $this->app->make(ResolvesWorkflowDefinitions::class),
                $this->engine(),
            );

        $this->assertSame('ok', $run->refresh()->status);
    }

    public function test_job_is_a_noop_on_terminal_runs(): void
    {
        $run = $this->startPausedRun();
        $this->engine()->cancel($run->id);

        // Must not throw: terminal runs are simply skipped.
        (new ResumeWorkflowRunJob($run->id, ['payload' => 'dato'], null))
            ->handle(
                $this->app->make(ResolvesWorkflowDefinitions::class),
                $this->engine(),
            );

        $this->assertSame('cancelled', $run->refresh()->status);
    }
}
