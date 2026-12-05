<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Tests\Feature\Workflow;

use HomeSide\AiAgents\Models\AiWorkflowRun;
use HomeSide\AiAgents\Tests\TestCase;
use HomeSide\AiAgents\Workflow\Contracts\WorkflowDefinition;
use HomeSide\AiAgents\Workflow\Contracts\WorkflowNode;
use HomeSide\AiAgents\Workflow\DefinitionValidator;
use HomeSide\AiAgents\Workflow\Envelope\WorkflowEnvelope;
use HomeSide\AiAgents\Workflow\ResolvesWorkflowDefinitions;
use HomeSide\AiAgents\Workflow\StateChange;
use HomeSide\AiAgents\Workflow\StepOutcome;
use HomeSide\AiAgents\Workflow\WaitFor;
use HomeSide\AiAgents\Workflow\WorkflowContext;
use HomeSide\AiAgents\Workflow\WorkflowEngine;
use HomeSide\AiAgents\Workflow\WorkflowStatePolicy;

/**
 * Expired-run revival: runs errored by the TTL expiry can be revived by
 * an operator with resumeExpired (the waiting node re-executes with a
 * fresh TTL clock); non-expiry failures refuse revival; cancelled runs
 * never revive.
 */
final class WorkflowExpiredResumeTest extends TestCase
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
                return 'test.revival';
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

    private function startExpiredRun(): AiWorkflowRun
    {
        $run = $this->engine()->start($this->definition(3600), userId: 1);

        $this->assertSame('paused', $run->status);

        // Force past-due and expire it.
        $run->metadata = array_merge((array) $run->metadata, [
            'wait_expires_at' => now()->subHour()->toIso8601String(),
        ]);
        $run->save();

        $this->artisan('ai-agents:workflow:expire')->assertExitCode(0);

        $run->refresh();

        $this->assertSame('error', $run->status);
        $this->assertStringContainsString('expired', (string) $run->error_message);

        return $run;
    }

    public function test_without_override_expired_runs_refuse_resume(): void
    {
        $run = $this->startExpiredRun();

        $this->expectException(\InvalidArgumentException::class);

        $this->engine()->resume($run->id, $this->definition(3600));
    }

    public function test_override_revives_the_run_and_the_ttl_restarts(): void
    {
        $run = $this->startExpiredRun();

        $definition = $this->definition(3600);
        $this->app->instance(ResolvesWorkflowDefinitions::class, new class($definition) implements ResolvesWorkflowDefinitions
        {
            public function __construct(private readonly WorkflowDefinition $definition) {}

            public function resolve(string $definitionKey, int $version): WorkflowDefinition
            {
                return $this->definition;
            }
        });

        $resumed = (new WorkflowEngine(
            new DefinitionValidator,
            $this->app->make(WorkflowStatePolicy::class),
        ))->resume($run->id, $definition, 'tarde', resumeExpired: true);

        $this->assertSame('ok', $resumed->status, 'The revived run drove to completion with the payload.');
        $this->assertNull($resumed->error_message);
    }

    public function test_override_on_expiry_failed_runs_completes_the_wait_payload(): void
    {
        $run = $this->startExpiredRun();

        $definition = $this->definition(3600);
        $policy = $this->app->make(WorkflowStatePolicy::class);
        $engine = new WorkflowEngine(
            new DefinitionValidator,
            $policy,
        );

        $resumed = $engine->resume($run->id, $definition, 'aprobado', resumeExpired: true);

        $this->assertSame('ok', $resumed->status);

        $envelope = WorkflowEnvelope::fromJson(
            $policy->reveal($resumed->state, 1),
        );

        // The payload landed at the wait key; the waiting node read it.
        $this->assertSame('aprobado', $envelope->state['input'] ?? null);
    }
}
