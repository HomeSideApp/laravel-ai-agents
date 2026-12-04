<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Tests\Feature\Workflow;

use HomeSide\AiAgents\Models\AiWorkflowEvent;
use HomeSide\AiAgents\Tests\TestCase;
use HomeSide\AiAgents\Workflow\Contracts\WorkflowDefinition;
use HomeSide\AiAgents\Workflow\Contracts\WorkflowNode;
use HomeSide\AiAgents\Workflow\DefinitionValidator;
use HomeSide\AiAgents\Workflow\StateChange;
use HomeSide\AiAgents\Workflow\StepOutcome;
use HomeSide\AiAgents\Workflow\WaitFor;
use HomeSide\AiAgents\Workflow\WorkflowContext;
use HomeSide\AiAgents\Workflow\WorkflowEngine;
use HomeSide\AiAgents\Workflow\WorkflowStatePolicy;

/**
 * Wait expiry: WaitFor(ttlSeconds) records wait_expires_at; the expire
 * command marks stale paused runs as errors with a clear reason. Fresh
 * waits and terminal runs are untouchable.
 */
final class WorkflowExpiryTest extends TestCase
{
    private function engine(): WorkflowEngine
    {
        return new WorkflowEngine(
            new DefinitionValidator,
            $this->app->make(WorkflowStatePolicy::class),
        );
    }

    private function definition(?int $ttl): WorkflowDefinition
    {
        $waiter = new class($ttl) implements WorkflowNode
        {
            public function __construct(private readonly ?int $ttl) {}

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
                    return new WaitFor('input', 'Pasame el dato.', ttlSeconds: $this->ttl);
                }

                return new StateChange(['got' => true]);
            }
        };

        return new class([$waiter]) implements WorkflowDefinition
        {
            public function __construct(private readonly array $nodes) {}

            public function key(): string
            {
                return 'test.expiry';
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

    public function test_ttl_is_recorded_and_stale_wait_expires_to_error(): void
    {
        $run = $this->engine()->start($this->definition(3600), userId: 1);

        $this->assertSame('paused', $run->status);
        $this->assertNotNull($run->metadata['wait_expires_at']);

        // Force past-due.
        $run->metadata = array_merge((array) $run->metadata, [
            'wait_expires_at' => now()->subHour()->toIso8601String(),
        ]);
        $run->save();

        $this->artisan('ai-agents:workflow:expire')->assertExitCode(0);

        $run->refresh();

        $this->assertSame('error', $run->status);
        $this->assertStringContainsString('expired', (string) $run->error_message);
        $this->assertNotNull(AiWorkflowEvent::where('ai_workflow_run_id', $run->id)->where('type', 'error')->first());
    }

    public function test_fresh_ttl_is_not_touched(): void
    {
        $run = $this->engine()->start($this->definition(3600), userId: 1);

        $this->artisan('ai-agents:workflow:expire')->assertExitCode(0);

        $this->assertSame('paused', $run->refresh()->status);
    }

    public function test_wait_without_ttl_never_expires(): void
    {
        $run = $this->engine()->start($this->definition(null), userId: 1);

        $this->assertNull($run->metadata['wait_expires_at'] ?? null);

        $this->artisan('ai-agents:workflow:expire')->assertExitCode(0);

        $this->assertSame('paused', $run->refresh()->status);
    }

    public function test_negative_ttl_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new WaitFor('x', 'p', ttlSeconds: -5);
    }
}
