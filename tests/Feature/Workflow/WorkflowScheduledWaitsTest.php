<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Tests\Feature\Workflow;

use HomeSide\AiAgents\Jobs\ResumeWorkflowRunJob;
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
 * Scheduled waits: WaitFor(wakeAt) pauses with a wake record; the due
 * command dispatches queued resumes carrying the wake payload once the
 * moment arrives; the waiting node reads the wake payload at its key.
 */
final class WorkflowScheduledWaitsTest extends TestCase
{
    private function engine(): WorkflowEngine
    {
        return new WorkflowEngine(
            new DefinitionValidator,
            $this->app->make(WorkflowStatePolicy::class),
        );
    }

    private function definition(): WorkflowDefinition
    {
        $waiter = new class implements WorkflowNode
        {
            public function key(): string
            {
                return 'cooldown';
            }

            public function requires(): array
            {
                return [];
            }

            public function execute(WorkflowContext $context): StepOutcome
            {
                if (! array_key_exists('cooldown', $context->state)) {
                    // Scheduled wait: nothing external must answer; the
                    // wake loop resumes the run with the wake payload.
                    return new WaitFor(
                        'cooldown',
                        'Esperando la ventana.',
                        wakeAt: new \DateTimeImmutable('+2 hours'),
                        wakePayload: ['window' => 'open'],
                    );
                }

                return new StateChange(['awake' => $context->state['cooldown']]);
            }
        };

        return new class([$waiter]) implements WorkflowDefinition
        {
            public function __construct(private readonly array $nodes) {}

            public function key(): string
            {
                return 'test.scheduled';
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

    private function bindResolver(): void
    {
        $definition = $this->definition();
        $this->app->instance(ResolvesWorkflowDefinitions::class, new class($definition) implements ResolvesWorkflowDefinitions
        {
            public function __construct(private readonly WorkflowDefinition $definition) {}

            public function resolve(string $definitionKey, int $version): WorkflowDefinition
            {
                return $this->definition;
            }
        });
    }

    public function test_scheduled_wait_pauses_with_a_future_wake_record(): void
    {
        $run = $this->engine()->start($this->definition(), userId: 1);

        $this->assertSame('paused', $run->status);
        $this->assertSame('cooldown', $run->wait_key);
        $this->assertNotNull($run->metadata['wait_wake_at']);
        $this->assertArrayHasKey('window', (array) $run->metadata['wait_wake_payload']);
    }

    public function test_wake_at_in_the_past_is_rejected_at_construction(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new WaitFor('x', 'prompt', wakeAt: new \DateTimeImmutable('-1 hour'));
    }

    public function test_due_command_dispatches_only_due_runs_with_the_wake_payload(): void
    {
        Queue::fake();

        $this->bindResolver();
        $run = $this->engine()->start($this->definition(), userId: 1);

        // Force due: the run's wake time is +2h; pretend it passed.
        $run->metadata = array_merge((array) $run->metadata, [
            'wait_wake_at' => now()->subMinute()->toIso8601String(),
        ]);
        $run->save();

        $this->artisan('ai-agents:workflow:resume-due')->assertExitCode(0);

        Queue::assertPushed(ResumeWorkflowRunJob::class, function (ResumeWorkflowRunJob $job) use ($run): bool {
            return $job->runId === $run->id
                && ($job->payload['window'] ?? null) === 'open';
        });
    }

    public function test_due_command_skips_future_wakes(): void
    {
        Queue::fake();

        $this->bindResolver();
        $this->engine()->start($this->definition(), userId: 1);

        $this->artisan('ai-agents:workflow:resume-due')->assertExitCode(0);

        Queue::assertNothingPushed();
    }

    public function test_the_wake_payload_lands_on_the_wait_key_and_the_node_reads_it(): void
    {
        $this->bindResolver();
        $run = $this->engine()->start($this->definition(), userId: 1);

        // Simulate the due loop: the queued resume carries the wake payload.
        (new ResumeWorkflowRunJob(
            $run->id,
            (array) $run->metadata['wait_wake_payload'],
            null,
        ))->handle(
            $this->app->make(ResolvesWorkflowDefinitions::class),
            $this->engine(),
        );

        $this->assertSame('ok', $run->refresh()->status);
    }
}
