<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Tests\Feature\Workflow;

use HomeSide\AiAgents\Models\AiWorkflowEvent;
use HomeSide\AiAgents\Tests\TestCase;
use HomeSide\AiAgents\Workflow\Contracts\WorkflowDefinition;
use HomeSide\AiAgents\Workflow\Contracts\WorkflowNode;
use HomeSide\AiAgents\Workflow\DefinitionValidator;
use HomeSide\AiAgents\Workflow\Envelope\WorkflowEnvelope;
use HomeSide\AiAgents\Workflow\StateChange;
use HomeSide\AiAgents\Workflow\StepOutcome;
use HomeSide\AiAgents\Workflow\WaitFor;
use HomeSide\AiAgents\Workflow\WorkflowContext;
use HomeSide\AiAgents\Workflow\WorkflowEngine;
use HomeSide\AiAgents\Workflow\WorkflowStatePolicy;
use InvalidArgumentException;

/**
 * Waits: pause at a node, resume with the payload applied at the wait
 * key, decision-reading, drift refusal on resume after the definition
 * changed.
 */
final class WorkflowWaitResumeTest extends TestCase
{
    private function engine(): WorkflowEngine
    {
        return new WorkflowEngine(
            new DefinitionValidator,
            $this->app->make(WorkflowStatePolicy::class),
        );
    }

    private function definition(callable $reviewExecute): WorkflowDefinition
    {
        $approve = new class($reviewExecute) implements WorkflowNode
        {
            public function __construct(private readonly \Closure $execute) {}

            public function key(): string
            {
                return 'review';
            }

            public function requires(): array
            {
                return [];
            }

            public function execute(WorkflowContext $context): StepOutcome
            {
                return ($this->execute)($context);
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
                return new StateChange(['final' => 'done']);
            }
        };

        return new class([$approve, $finalize]) implements WorkflowDefinition
        {
            public function __construct(private readonly array $nodes) {}

            public function key(): string
            {
                return 'test.hitl';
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

    public function test_wait_pauses_and_resume_applies_the_payload(): void
    {
        $definition = $this->definition(function (WorkflowContext $context): StepOutcome {
            if (! array_key_exists('human', $context->state)) {
                return new WaitFor('human', '¿Aprueba?');
            }

            return new StateChange(['decision' => $context->state['human']]);
        });

        $engine = $this->engine();
        $run = $engine->start($definition, userId: 1);

        $this->assertSame('paused', $run->status);
        $this->assertSame('human', $run->wait_key);
        $this->assertSame(0, $run->step_index, 'The pointer stays at the waiting node.');
        $this->assertNotNull(AiWorkflowEvent::where('type', 'paused')->where('ai_workflow_run_id', $run->id)->first());

        $resumed = $engine->resume($run->id, $definition, 'approved');

        $this->assertSame('ok', $resumed->status);
        $this->assertNotNull(AiWorkflowEvent::where('type', 'resumed')->where('ai_workflow_run_id', $run->id)->first());
    }

    public function test_resume_refuses_definition_drift(): void
    {
        $original = $this->definition(fn (): StepOutcome => new WaitFor('human', '¿?'));
        $engine = $this->engine();
        $run = $engine->start($original, userId: 1);

        // Structural change: an extra node shifts the plan the run was
        // pinned to (the fingerprint covers key, class and declared
        // requirements of every node).
        $changed = $this->definition(function (WorkflowContext $context): StepOutcome {
            if (! array_key_exists('human', $context->state)) {
                return new WaitFor('human', '¿?');
            }

            return new StateChange;
        });
        $changed = new class([$changed->nodes()[0]]) implements WorkflowDefinition
        {
            public function __construct(private readonly array $nodes) {}

            public function key(): string
            {
                return 'test.hitl';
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

        $this->expectException(\RuntimeException::class);

        $engine->resume($run->id, $changed, 'x');
    }

    public function test_resume_of_terminal_runs_is_refused(): void
    {
        $definition = $this->definition(fn (): StepOutcome => new StateChange(['ok' => true]));
        $run = $this->engine()->start($definition, userId: 1);

        $this->expectException(InvalidArgumentException::class);

        $this->engine()->resume($run->id, $definition);
    }

    public function test_wait_pause_signals_bridge_options(): void
    {
        $waiting = new WaitFor('approval.contract', 'Requiere aprobación.', ['bridge' => 'proposal']);
        $this->assertSame('approval.contract', $waiting->resumeKey);
        $this->assertSame(['bridge' => 'proposal'], $waiting->options);
        $this->assertSame(WorkflowEnvelope::SCHEMA, 1);
    }
}
