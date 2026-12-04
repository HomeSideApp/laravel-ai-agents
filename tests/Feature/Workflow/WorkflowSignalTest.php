<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Tests\Feature\Workflow;

use HomeSide\AiAgents\Models\AiWorkflowRun;
use HomeSide\AiAgents\Tests\TestCase;
use HomeSide\AiAgents\Workflow\AwaitSignal;
use HomeSide\AiAgents\Workflow\Contracts\WorkflowDefinition;
use HomeSide\AiAgents\Workflow\Contracts\WorkflowNode;
use HomeSide\AiAgents\Workflow\DefinitionValidator;
use HomeSide\AiAgents\Workflow\ResolvesWorkflowDefinitions;
use HomeSide\AiAgents\Workflow\SignalDispatcher;
use HomeSide\AiAgents\Workflow\StateChange;
use HomeSide\AiAgents\Workflow\StepOutcome;
use HomeSide\AiAgents\Workflow\WorkflowContext;
use HomeSide\AiAgents\Workflow\WorkflowEngine;
use HomeSide\AiAgents\Workflow\WorkflowStatePolicy;

/**
 * Cross-run coordination: AwaitSignal pauses with the SIGNAL key; the
 * dispatcher delivers scoped signals to awaiting runs, resuming each
 * with the payload at the declared state key.
 */
final class WorkflowSignalTest extends TestCase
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
        $awaiter = new class implements WorkflowNode
        {
            public function key(): string
            {
                return 'await';
            }

            public function requires(): array
            {
                return [];
            }

            public function execute(WorkflowContext $context): StepOutcome
            {
                if (! array_key_exists('signal.contracts.signed', $context->state)) {
                    return new AwaitSignal('contracts', 'signed');
                }

                return new StateChange(['got' => true]);
            }
        };

        return new class([$awaiter]) implements WorkflowDefinition
        {
            public function __construct(private readonly array $nodes) {}

            public function key(): string
            {
                return 'test.signal';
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

    private function startAwaitingRun(int $userId = 1): AiWorkflowRun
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

        return $this->engine()->start($definition, userId: $userId);
    }

    public function test_await_pauses_with_the_signal_key(): void
    {
        $run = $this->startAwaitingRun();

        $this->assertSame('paused', $run->status);
        $this->assertSame('signal.contracts.signed', $run->wait_key);
    }

    public function test_send_resumes_the_waiting_run_with_the_payload(): void
    {
        $run = $this->startAwaitingRun();

        $dispatcher = new SignalDispatcher($this->engine());

        $resumed = $dispatcher->send('signal.contracts.signed', 'contract-body', userId: 1);

        $this->assertSame(1, $resumed);
        $this->assertSame('ok', $run->refresh()->status);
    }

    public function test_send_is_scoped_to_the_sender_user(): void
    {
        $runOne = $this->startAwaitingRun(1);
        $runTwo = $this->startAwaitingRun(2);

        $dispatcher = new SignalDispatcher($this->engine());

        $resumed = $dispatcher->send('signal.contracts.signed', 'x', userId: 1);

        $this->assertSame(1, $resumed, 'Only user 1 run receives the signal');
        $this->assertSame('ok', $runOne->refresh()->status);
        $this->assertSame('paused', $runTwo->refresh()->status);
    }

    public function test_non_signal_keys_are_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $dispatcher = new SignalDispatcher($this->engine());

        $dispatcher->send('approval.contract', [], userId: 1);
    }
}
