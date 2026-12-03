<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Tests\Feature\Workflow;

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
 * Semantic drift: the definition's version() participates in the run's
 * definition hash, so changed NODE CODE (not just structure) refuses to
 * resume an in-flight run. Node idempotency stays a host contract.
 */
final class WorkflowSemanticDriftTest extends TestCase
{
    private function engine(): WorkflowEngine
    {
        return new WorkflowEngine(
            new DefinitionValidator,
            $this->app->make(WorkflowStatePolicy::class),
        );
    }

    /**
     * A definition whose node's execute() reads a version from
     * construction, and whose version() returns it: bumping changes the
     * semantic fingerprint without touching the structure.
     */
    private function definition(int $version): WorkflowDefinition
    {
        $node = new class implements WorkflowNode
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
                if (! array_key_exists('decision', $context->state)) {
                    return new WaitFor('decision', '¿?');
                }

                return new StateChange;
            }
        };

        return new class([$node], $version) implements WorkflowDefinition
        {
            public function __construct(
                private readonly array $nodes,
                private readonly int $version,
            ) {}

            public function key(): string
            {
                return 'test.semantic';
            }

            public function version(): int
            {
                return $this->version;
            }

            public function nodes(): array
            {
                return $this->nodes;
            }
        };
    }

    public function test_version_bump_refuses_to_resume_a_live_run(): void
    {
        $engine = $this->engine();
        $run = $engine->start($this->definition(1), userId: 1);

        $this->assertSame('paused', $run->status);

        // Same structure, node code changed, version incremented: refuse.
        $this->expectException(\RuntimeException::class);

        $engine->resume($run->id, $this->definition(2), 'approved');
    }

    public function test_same_version_same_structure_resumes(): void
    {
        $engine = $this->engine();
        $run = $engine->start($this->definition(1), userId: 1);

        $resumed = $engine->resume($run->id, $this->definition(1), 'approved');

        $this->assertSame('ok', $resumed->status);
    }
}
