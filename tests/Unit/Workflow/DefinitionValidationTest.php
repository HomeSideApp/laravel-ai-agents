<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Tests\Unit\Workflow;

use HomeSide\AiAgents\Tests\TestCase;
use HomeSide\AiAgents\Workflow\Contracts\WorkflowNode;
use HomeSide\AiAgents\Workflow\DefinitionValidator;
use HomeSide\AiAgents\Workflow\Fail;
use HomeSide\AiAgents\Workflow\StateChange;
use HomeSide\AiAgents\Workflow\StepOutcome;
use HomeSide\AiAgents\Workflow\WaitFor;
use HomeSide\AiAgents\Workflow\WorkflowContext;

/**
 * Definition strictness and the outcome shape: validation errors are
 * definition-time, never runtime surprises.
 */
final class DefinitionValidationTest extends TestCase
{
    private function node(string $key, array $requires = []): WorkflowNode
    {
        return new class($key, $requires) implements WorkflowNode
        {
            public function __construct(
                private readonly string $key,
                private readonly array $requires,
            ) {}

            public function key(): string
            {
                return $this->key;
            }

            public function requires(): array
            {
                return $this->requires;
            }

            public function execute(WorkflowContext $context): StepOutcome
            {
                return new StateChange;
            }
        };
    }

    public function test_valid_definition_yields_the_ordered_plan(): void
    {
        $plan = (new DefinitionValidator)->validate([
            $this->node('extract'),
            $this->node('review', ['text']),
            $this->node('store', ['text', 'summary']),
        ]);

        $this->assertSame(['extract', 'review', 'store'], $plan);
    }

    public function test_empty_definition_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new DefinitionValidator)->validate([]);
    }

    public function test_duplicate_keys_are_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new DefinitionValidator)->validate([
            $this->node('a'),
            $this->node('a'),
        ]);
    }

    public function test_empty_keys_are_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new DefinitionValidator)->validate([$this->node(' ')]);
    }

    public function test_invalid_state_requirements_are_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new DefinitionValidator)->validate([$this->node('a', ['ok', ''])]);
    }

    public function test_outcomes_carry_their_node_tag(): void
    {
        $change = (new StateChange(['text' => 'x']))->for('extract');
        $wait = (new WaitFor('human.review', 'Approve?'))->for('review');
        $fail = (new Fail('no data'))->for('store');

        $this->assertSame('extract', $change->nodeKey);
        $this->assertSame('review', $wait->nodeKey);
        $this->assertSame('human.review', $wait->resumeKey);
        $this->assertSame('store', $fail->nodeKey);
    }
}
