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
 * Workflow commands: start (registered definition), resume (queued),
 * cancel (idempotent), show (status + event log).
 */
final class WorkflowCommandsTest extends TestCase
{
    private function engine(): WorkflowEngine
    {
        return new WorkflowEngine(
            new DefinitionValidator,
            $this->app->make(WorkflowStatePolicy::class),
        );
    }

    protected function setUp(): void
    {
        parent::setUp();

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
                return 'cmd.pipeline';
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

        $this->app->instance(ResolvesWorkflowDefinitions::class, new class($definition) implements ResolvesWorkflowDefinitions
        {
            public function __construct(private readonly WorkflowDefinition $definition) {}

            public function resolve(string $definitionKey, int $version): WorkflowDefinition
            {
                return $this->definition;
            }
        });
    }

    public function test_start_requires_a_user(): void
    {
        $this->artisan('ai-agents:workflow:start', ['definition' => 'cmd.pipeline'])
            ->expectsOutputToContain('--user is required')
            ->assertExitCode(1);
    }

    public function test_start_runs_the_definition_and_reports_the_pause(): void
    {
        $this->artisan('ai-agents:workflow:start', [
            'definition' => 'cmd.pipeline',
            '--user' => '1',
            '--state' => ['seed=ok'],
        ])->assertExitCode(0);

        $run = AiWorkflowRun::query()->where('definition_key', 'cmd.pipeline')->firstOrFail();

        $this->assertSame('paused', $run->status);
        $this->assertSame('input', $run->wait_key);
    }

    public function test_resume_dispatches_the_queued_job(): void
    {
        Queue::fake();

        $run = $this->engine()->start(
            $this->app->make(ResolvesWorkflowDefinitions::class)->resolve('cmd.pipeline', 1),
            userId: 1,
        );

        $this->artisan('ai-agents:workflow:resume', [
            'run' => $run->id,
            '--payload' => ['input=dato'],
        ])->assertExitCode(0);

        Queue::assertPushed(ResumeWorkflowRunJob::class);
    }

    public function test_cancel_is_idempotent_from_the_command(): void
    {
        $run = $this->engine()->start(
            $this->app->make(ResolvesWorkflowDefinitions::class)->resolve('cmd.pipeline', 1),
            userId: 1,
        );

        $this->artisan('ai-agents:workflow:cancel', ['run' => $run->id])->assertExitCode(0);
        $this->artisan('ai-agents:workflow:cancel', ['run' => $run->id])->assertExitCode(0);

        $this->assertSame('cancelled', $run->refresh()->status);
    }

    public function test_show_prints_the_event_log(): void
    {
        $run = $this->engine()->start(
            $this->app->make(ResolvesWorkflowDefinitions::class)->resolve('cmd.pipeline', 1),
            userId: 1,
        );

        $this->artisan('ai-agents:workflow:show', ['run' => $run->id])
            ->expectsOutputToContain($run->id)
            ->assertExitCode(0);
    }
}
