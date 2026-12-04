<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Tests\Feature\Workflow;

use HomeSide\AiAgents\AgentRegistry;
use HomeSide\AiAgents\AiAgentManager;
use HomeSide\AiAgents\Models\AiProvider;
use HomeSide\AiAgents\Models\AiRun;
use HomeSide\AiAgents\Tests\TestCase;
use HomeSide\AiAgents\Tests\Unit\Fixtures\SdkBoundaryAgent;
use HomeSide\AiAgents\Workflow\Contracts\WorkflowDefinition;
use HomeSide\AiAgents\Workflow\Contracts\WorkflowNode;
use HomeSide\AiAgents\Workflow\DefinitionValidator;
use HomeSide\AiAgents\Workflow\Delegate;
use HomeSide\AiAgents\Workflow\Envelope\WorkflowEnvelope;
use HomeSide\AiAgents\Workflow\StepOutcome;
use HomeSide\AiAgents\Workflow\WorkflowContext;
use HomeSide\AiAgents\Workflow\WorkflowEngine;
use HomeSide\AiAgents\Workflow\WorkflowStatePolicy;
use Illuminate\Support\Facades\App;

/**
 * Agent delegation: the Delegate outcome runs a registered agent through
 * AiAgentManager (privacy, firewall, recording inherited) and stores the
 * reply at the declared state key. The delegated run is a real recorded
 * AiRun.
 */
final class WorkflowAgentDelegationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $agent = new SdkBoundaryAgent;
        $agent->reply = 'Resumen delegado del contrato.';

        App::instance(SdkBoundaryAgent::class, $agent);
        $this->app->make(AgentRegistry::class)->register('contracts.summarizer', $agent::class);

        AiProvider::createValidated([
            'name' => 'P'.uniqid(),
            'type' => 'openai',
            'base_url' => 'https://api.openai.com/v1',
            'model' => 'gpt-4o',
            'api_key' => 'sk-test-1234',
            'module' => 'recipes',
            'privacy_level' => 'cloud',
            'fallback_policy' => 'allow_cloud',
            'scope' => 'global',
        ]);
    }

    private function engine(): WorkflowEngine
    {
        return new WorkflowEngine(
            new DefinitionValidator,
            $this->app->make(WorkflowStatePolicy::class),
            $this->app->make(AiAgentManager::class),
        );
    }

    public function test_delegate_runs_the_agent_and_stores_the_reply(): void
    {
        $delegate = new class implements WorkflowNode
        {
            public function key(): string
            {
                return 'summarize';
            }

            public function requires(): array
            {
                return [];
            }

            public function execute(WorkflowContext $context): StepOutcome
            {
                return new Delegate('contracts.summarizer', 'Resumí el contrato.', 'summary');
            }
        };

        $definition = new class([$delegate]) implements WorkflowDefinition
        {
            public function __construct(private readonly array $nodes) {}

            public function key(): string
            {
                return 'test.delegate';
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

        $run = $this->engine()->start($definition, userId: 1, initialState: ['contract' => 'texto largo']);

        $this->assertSame('ok', $run->status);

        $policy = $this->app->make(WorkflowStatePolicy::class);
        $envelope = WorkflowEnvelope::fromJson(
            $policy->reveal($run->state, 1),
        );

        $this->assertSame('Resumen delegado del contrato.', $envelope->state['summary']);

        // The delegated run is recorded like any execution, attributed to
        // the workflow owner, and flagged as workflow traffic.
        $this->assertGreaterThan(0, AiRun::where('agent', 'contracts.summarizer')->count());
        $recorded = AiRun::where('agent', 'contracts.summarizer')->firstOrFail();
        $this->assertSame(1, (int) $recorded->user_id);
        $this->assertSame('test.delegate', $recorded->metadata['workflow.definition'] ?? null);
        $this->assertSame($run->id, $recorded->metadata['workflow.run_id'] ?? null);
        $this->assertSame('summarize', $recorded->metadata['workflow.node'] ?? null);
    }
}
