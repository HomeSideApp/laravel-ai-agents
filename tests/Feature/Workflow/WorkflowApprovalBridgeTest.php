<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Tests\Feature\Workflow;

use HomeSide\AiAgents\Models\AiActionProposal;
use HomeSide\AiAgents\Models\AiWorkflowRun;
use HomeSide\AiAgents\Proposals\ProposalDecisions;
use HomeSide\AiAgents\Tests\TestCase;
use HomeSide\AiAgents\Workflow\Contracts\WorkflowDefinition;
use HomeSide\AiAgents\Workflow\Contracts\WorkflowNode;
use HomeSide\AiAgents\Workflow\DefinitionValidator;
use HomeSide\AiAgents\Workflow\ResolvesWorkflowDefinitions;
use HomeSide\AiAgents\Workflow\StateChange;
use HomeSide\AiAgents\Workflow\StepOutcome;
use HomeSide\AiAgents\Workflow\WaitFor;
use HomeSide\AiAgents\Workflow\WorkflowApprovalBridge;
use HomeSide\AiAgents\Workflow\WorkflowContext;
use HomeSide\AiAgents\Workflow\WorkflowEngine;
use HomeSide\AiAgents\Workflow\WorkflowStatePolicy;
use Illuminate\Events\Dispatcher;

/**
 * Approval bridge: a workflow node requesting approval materializes the
 * wait as an Action Proposal (type workflow_approval, run binding in the
 * payload); the proposal's decision (through the package's authorizer,
 * expiry and audit) resumes the paused run with the decision payload.
 */
final class WorkflowApprovalBridgeTest extends TestCase
{
    private WorkflowEngine $engine;

    private WorkflowDefinition $definition;

    protected function setUp(): void
    {
        parent::setUp();

        $this->engine = new WorkflowEngine(
            new DefinitionValidator,
            $this->app->make(WorkflowStatePolicy::class),
        );

        $waiter = new class implements WorkflowNode
        {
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
                if (! array_key_exists('approval', $context->state)) {
                    return new WaitFor('approval', 'Requiere aprobación del contrato.', [
                        WorkflowApprovalBridge::WAIT_OPTION => true,
                    ]);
                }

                return new StateChange(['decision' => $context->state['approval']]);
            }
        };

        $finisher = new class implements WorkflowNode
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

        $this->definition = new class([$waiter, $finisher]) implements WorkflowDefinition
        {
            public function __construct(private readonly array $nodes) {}

            public function key(): string
            {
                return 'test.approval';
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

        // The bridge resolves the live definition by key through this
        // container binding (the host registry in production).
        $definition = $this->definition;
        $this->app->instance(ResolvesWorkflowDefinitions::class, new class($definition) implements ResolvesWorkflowDefinitions
        {
            public function __construct(private readonly WorkflowDefinition $definition) {}

            public function resolve(string $definitionKey, int $version): WorkflowDefinition
            {
                return $this->definition;
            }
        });
    }

    private function startPausedRun(int $userId = 1): AiWorkflowRun
    {
        $this->app->make(WorkflowApprovalBridge::class)->listen($this->app->make(Dispatcher::class));

        return $this->engine->start($this->definition, userId: $userId);
    }

    public function test_wait_with_the_bridge_option_creates_a_proposal(): void
    {
        $run = $this->startPausedRun();

        $bridge = $this->app->make(WorkflowApprovalBridge::class);
        $bridge->materialize($run);

        $proposal = AiActionProposal::query()
            ->where('type', WorkflowApprovalBridge::PROPOSAL_TYPE)
            ->firstOrFail();

        $this->assertSame(1, (int) $proposal->user_id);
        $this->assertSame($run->id, $proposal->payload['workflow_run_id']);
        $this->assertSame('approval', $proposal->payload['workflow_wait_key']);
        $this->assertSame(AiActionProposal::STATUS_PENDING, $proposal->status);
    }

    public function test_wait_without_the_bridge_option_creates_nothing(): void
    {
        $plain = $this->plainWaitingDefinition();
        $run = $this->engine->start($plain, userId: 1);
        $this->assertSame('paused', $run->status);

        $bridge = $this->app->make(WorkflowApprovalBridge::class);

        $this->expectException(\RuntimeException::class);

        $bridge->materialize($run);
    }

    public function test_accepted_proposal_resumes_the_run_with_the_decision(): void
    {
        $run = $this->startPausedRun();
        $this->app->make(WorkflowApprovalBridge::class)->materialize($run);

        $proposal = AiActionProposal::query()
            ->where('type', WorkflowApprovalBridge::PROPOSAL_TYPE)
            ->firstOrFail();

        $this->app->make(ProposalDecisions::class)->decide(
            $proposal,
            1,
            ProposalDecisions::DECISION_ACCEPT,
            note: 'OK',
        );

        $run->refresh();

        $this->assertSame('ok', $run->status, 'The decision resumed the run to completion.');
        $this->assertNull($run->wait_key);
    }

    public function test_rejected_proposal_resumes_with_rejection_payload(): void
    {
        $run = $this->startPausedRun();
        $this->app->make(WorkflowApprovalBridge::class)->materialize($run);

        $proposal = AiActionProposal::query()
            ->where('type', WorkflowApprovalBridge::PROPOSAL_TYPE)
            ->firstOrFail();

        $this->app->make(ProposalDecisions::class)->decide(
            $proposal,
            1,
            ProposalDecisions::DECISION_REJECT,
            note: 'No',
        );

        $run->refresh();

        $this->assertSame('ok', $run->status, 'The rejection also resumes: the node reads the decision.');
    }

    private function plainWaitingDefinition(): WorkflowDefinition
    {
        $waiter = new class implements WorkflowNode
        {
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
                return new WaitFor('plain.human', 'Texto, no aprobación.');
            }
        };

        return new class([$waiter]) implements WorkflowDefinition
        {
            public function __construct(private readonly array $nodes) {}

            public function key(): string
            {
                return 'test.plain';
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
}
