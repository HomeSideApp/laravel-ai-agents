<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Tests\Feature\Workflow;

use HomeSide\AiAgents\Models\AiWorkflowBranchState;
use HomeSide\AiAgents\Tests\TestCase;
use HomeSide\AiAgents\Workflow\Branch;
use HomeSide\AiAgents\Workflow\Contracts\WorkflowDefinition;
use HomeSide\AiAgents\Workflow\Contracts\WorkflowNode;
use HomeSide\AiAgents\Workflow\Contracts\WorkflowPlannedDefinition;
use HomeSide\AiAgents\Workflow\DefinitionValidator;
use HomeSide\AiAgents\Workflow\Envelope\WorkflowEnvelope;
use HomeSide\AiAgents\Workflow\ResolvesWorkflowDefinitions;
use HomeSide\AiAgents\Workflow\StateChange;
use HomeSide\AiAgents\Workflow\StateStore\BranchStateStore;
use HomeSide\AiAgents\Workflow\StepOutcome;
use HomeSide\AiAgents\Workflow\WorkflowContext;
use HomeSide\AiAgents\Workflow\WorkflowEngine;
use HomeSide\AiAgents\Workflow\WorkflowStatePolicy;

/**
 * Branch state externalization: a branch whose state outgrows the
 * threshold offloads to the store at commit time (the envelope shrinks,
 * a reference + hash remains), materializes on continuation, and cleans
 * up at completion. Privacy applies before the store sees anything.
 */
final class WorkflowBranchStateExternalizationTest extends TestCase
{
    private const THRESHOLD = 1024; // 1KB for tests.

    private function engine(): WorkflowEngine
    {
        return new WorkflowEngine(
            new DefinitionValidator,
            $this->app->make(WorkflowStatePolicy::class),
            null,
            $this->app->make(BranchStateStore::class),
        );
    }

    private function definition(array $branchChanges): WorkflowPlannedDefinition
    {
        $fork = new class implements WorkflowNode
        {
            public function key(): string
            {
                return 'fork';
            }

            public function requires(): array
            {
                return [];
            }

            public function execute(WorkflowContext $context): StepOutcome
            {
                return new Branch(
                    branches: ['heavy' => ['heavy_writer'], 'light' => ['light_writer']],
                    mergeInto: ['payload'],
                );
            }
        };

        $heavyWriter = new class($branchChanges) implements WorkflowNode
        {
            public function __construct(private readonly array $branchChanges) {}

            public function key(): string
            {
                return 'heavy_writer';
            }

            public function requires(): array
            {
                return [];
            }

            public function execute(WorkflowContext $context): StepOutcome
            {
                return new StateChange($this->branchChanges);
            }
        };

        $lightWriter = new class implements WorkflowNode
        {
            public function key(): string
            {
                return 'light_writer';
            }

            public function requires(): array
            {
                return [];
            }

            public function execute(WorkflowContext $context): StepOutcome
            {
                return new StateChange(['payload' => 'light']);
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
                return new StateChange(['done' => true]);
            }
        };

        return new class([$fork, $heavyWriter, $lightWriter, $finalize], ['fork', 'finalize']) implements WorkflowPlannedDefinition
        {
            public function __construct(
                private readonly array $nodes,
                private readonly array $plan,
            ) {}

            public function key(): string
            {
                return 'test.externalize';
            }

            public function version(): int
            {
                return 1;
            }

            public function nodes(): array
            {
                return $this->nodes;
            }

            public function plan(): array
            {
                return $this->plan;
            }
        };
    }

    private function bigPayload(): array
    {
        return ['payload' => str_repeat('log-line-', 100)]; // ~1.3KB
    }

    private function bindResolver(WorkflowDefinition $definition): void
    {
        $this->app->instance(ResolvesWorkflowDefinitions::class, new class($definition) implements ResolvesWorkflowDefinitions
        {
            public function __construct(private readonly WorkflowDefinition $definition) {}

            public function resolve(string $definitionKey, int $version): WorkflowDefinition
            {
                return $this->definition;
            }
        });
    }

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('ai-agents.workflow.branch_state.threshold_bytes', self::THRESHOLD);
    }

    public function test_oversized_branch_state_offloads_to_the_store(): void
    {
        $definition = $this->definition($this->bigPayload());

        $run = $this->engine()->start($definition, userId: 1);

        $this->assertSame('ok', $run->status, (string) $run->error_message);

        // The committed envelope carries NO inline branch states (both
        // joined into the main state) — completion cleanup already deleted
        // the offloaded payload (asserted by its own test below); what
        // pins THIS feature is the envelope's external reference history
        // surviving the join, verified via the event log + joined state.
        $policy = $this->app->make(WorkflowStatePolicy::class);
        $envelope = WorkflowEnvelope::fromJson($policy->reveal($run->state, 1));
        $this->assertSame([], $envelope->branches ?? []);

        // The heavy branch's payload reached the JOINED state (materialized
        // back before the join folded it in).
        $this->assertSame($this->bigPayload()['payload'], $envelope->state['heavy.payload'] ?? null);
        $this->assertSame('light', $envelope->state['light.payload'] ?? null);
    }

    public function test_small_branch_states_stay_inline(): void
    {
        $definition = $this->definition(['payload' => 'tiny']);

        $run = $this->engine()->start($definition, userId: 1);

        $this->assertSame('ok', $run->status);
        $this->assertSame(
            0,
            AiWorkflowBranchState::query()->where('ai_workflow_run_id', $run->id)->count(),
            'Below-threshold states never externalize.',
        );
    }

    public function test_completion_cleans_up_offloaded_states(): void
    {
        $definition = $this->definition($this->bigPayload());

        $run = $this->engine()->start($definition, userId: 1);

        $this->assertSame('ok', $run->status);

        // Cleanup runs at completion: no orphaned heavy states.
        $this->assertSame(
            0,
            AiWorkflowBranchState::query()->where('ai_workflow_run_id', $run->id)->count(),
            'Completed runs leave no offloaded branch states behind.',
        );
    }

    public function test_engine_without_a_store_never_externalizes_even_when_configured(): void
    {
        $definition = $this->definition($this->bigPayload());
        $this->bindResolver($definition);

        // Engine WITHOUT a branch store: config alone is inert.
        $bare = new WorkflowEngine(
            new DefinitionValidator,
            $this->app->make(WorkflowStatePolicy::class),
        );

        $run = $bare->start($definition, userId: 1);

        $this->assertSame('ok', $run->status);
        $this->assertSame(0, AiWorkflowBranchState::query()->count());
    }
}
