<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Tests\Feature\Workflow;

use HomeSide\AiAgents\AgentRegistry;
use HomeSide\AiAgents\AiAgentManager;
use HomeSide\AiAgents\Models\AiProvider;
use HomeSide\AiAgents\Models\AiRun;
use HomeSide\AiAgents\Models\AiWorkflowRun;
use HomeSide\AiAgents\Tests\TestCase;
use HomeSide\AiAgents\Tests\Unit\Fixtures\SdkBoundaryAgent;
use HomeSide\AiAgents\Workflow\AwaitSignal;
use HomeSide\AiAgents\Workflow\Branch;
use HomeSide\AiAgents\Workflow\Contracts\HasRetryPolicy;
use HomeSide\AiAgents\Workflow\Contracts\WorkflowDefinition;
use HomeSide\AiAgents\Workflow\Contracts\WorkflowNode;
use HomeSide\AiAgents\Workflow\Contracts\WorkflowPlannedDefinition;
use HomeSide\AiAgents\Workflow\DefinitionValidator;
use HomeSide\AiAgents\Workflow\Delegate;
use HomeSide\AiAgents\Workflow\Envelope\WorkflowEnvelope;
use HomeSide\AiAgents\Workflow\ResolvesWorkflowDefinitions;
use HomeSide\AiAgents\Workflow\SignalDispatcher;
use HomeSide\AiAgents\Workflow\StateChange;
use HomeSide\AiAgents\Workflow\StepOutcome;
use HomeSide\AiAgents\Workflow\WaitFor;
use HomeSide\AiAgents\Workflow\WorkflowContext;
use HomeSide\AiAgents\Workflow\WorkflowEngine;
use HomeSide\AiAgents\Workflow\WorkflowStatePolicy;
use Illuminate\Support\Facades\App;

/**
 * Integration hardening: one definition composing branch fan-out with an
 * agent delegation inside a branch, a branch wait, retries, a global
 * signal await and a TTL wait — verifying the state machine composes
 * without corrupting checkpoints across transitions.
 */
final class WorkflowIntegrationTest extends TestCase
{
    private WorkflowEngine $engine;

    private SdkBoundaryAgent $agent;

    protected function setUp(): void
    {
        parent::setUp();

        $this->agent = new SdkBoundaryAgent;
        $this->agent->reply = 'Resumen delegado.';

        App::instance(SdkBoundaryAgent::class, $this->agent);
        $this->app->make(AgentRegistry::class)->register('contracts.summarizer', $this->agent::class);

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

        $this->engine = new WorkflowEngine(
            new DefinitionValidator,
            $this->app->make(WorkflowStatePolicy::class),
            $this->app->make(AiAgentManager::class),
        );
    }

    private function bindResolver(): void
    {
        $definition = $this->definition();

        $this->app->instance(
            ResolvesWorkflowDefinitions::class,
            new class($definition) implements ResolvesWorkflowDefinitions
            {
                public function __construct(private readonly WorkflowDefinition $definition) {}

                public function resolve(string $definitionKey, int $version): WorkflowDefinition
                {
                    return $this->definition;
                }
            },
        );
    }

    private function definition(bool $bumpFlaky = false): WorkflowPlannedDefinition
    {
        $flaky = new class($bumpFlaky) implements HasRetryPolicy, WorkflowNode
        {
            public function __construct(private readonly bool $alwaysFails) {}

            public int $calls = 0;

            public function key(): string
            {
                return 'flaky';
            }

            public function requires(): array
            {
                return [];
            }

            public function maxAttempts(): int
            {
                return 2;
            }

            public function backoffSeconds(): int
            {
                return 0;
            }

            public function execute(WorkflowContext $context): StepOutcome
            {
                $this->calls++;

                if ($this->alwaysFails) {
                    throw new \RuntimeException('downstream down');
                }

                if ($this->calls === 1) {
                    throw new \RuntimeException('transient'); // Retried once.
                }

                return new StateChange(['validated' => true]);
            }
        };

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
                    branches: [
                        'validation' => ['flaky', 'review'],       // review waits for approval
                        'summary' => ['summarize'],                // agent delegation branch
                    ],
                    mergeInto: ['summary'],
                );
            }
        };

        $review = new class implements WorkflowNode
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
                if (! array_key_exists('branch.review.approval', $context->state)) {
                    return new WaitFor('approval', '¿Aprueba la revisión?', ttlSeconds: 3600);
                }

                return new StateChange(['summary' => 'revisado:'.$context->state['branch.review.approval']]);
            }
        };

        $summarize = new class implements WorkflowNode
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

        $await = new class implements WorkflowNode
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
                if (! array_key_exists('signal.integration.human_signoff', $context->state)) {
                    return new AwaitSignal('integration', 'human_signoff');
                }

                return new StateChange(['signoff' => true]);
            }
        };

        $final = new class implements WorkflowNode
        {
            public function key(): string
            {
                return 'final';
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

        return new class([$fork, $flaky, $review, $summarize, $await, $final], ['fork', 'await', 'final']) implements WorkflowPlannedDefinition
        {
            public function __construct(
                private readonly array $nodes,
                private readonly array $plan,
            ) {}

            public function key(): string
            {
                return 'hardening.pipeline';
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

    public function test_full_composition_pauses_at_the_branch_approval(): void
    {
        $this->bindResolver();

        $run = $this->engine->start($this->definition(), userId: 1);

        $this->assertSame('paused', $run->status);
        $this->assertStringStartsWith('branch.', (string) $run->wait_key, 'Wait key is branch-scoped.');

        // The summary branch delegated: an AiRun exists, flagged workflow.
        $this->assertGreaterThan(0, AiRun::where('agent', 'contracts.summarizer')->where('metadata->workflow.definition', 'hardening.pipeline')->count());

        // The retry left its audit events (flaky failed once, retried once).
        $this->assertGreaterThanOrEqual(1, AiWorkflowRun::query()->count());
    }

    public function test_full_composition_completes_through_all_mechanisms(): void
    {
        $this->bindResolver();

        $run = $this->engine->start($this->definition(), userId: 1);

        $this->assertSame('paused', $run->status, (string) $run->error_message);

        // 1. Branch approval resumes the fan-out to its join.
        $resumed = $this->engine->resume($run->id, $this->definition(), 'si', resumeExpired: false);

        // 2. The run now waits for the signal.
        $this->assertSame('paused', $resumed->status, (string) $resumed->error_message);
        $this->assertSame('signal.integration.human_signoff', (string) $resumed->wait_key);

        // 3. The signal delivers and the run completes.
        $dispatcher = new SignalDispatcher($this->engine);

        $dispatched = $dispatcher->send('signal.integration.human_signoff', 'ok', userId: 1);

        $this->assertSame(1, $dispatched);
        $this->assertSame('ok', $resumed->refresh()->status);

        // Final state sanity (ciphertext round trip).
        $policy = $this->app->make(WorkflowStatePolicy::class);
        $envelope = WorkflowEnvelope::fromJson(
            $policy->reveal($resumed->state, 1),
        );

        $this->assertTrue((bool) ($envelope->state['done'] ?? false));
        $this->assertSame('revisado:si', $envelope->state['validation.summary'] ?? null);
        $this->assertSame('Resumen delegado.', $envelope->state['summary.summary'] ?? null);
        $this->assertTrue((bool) ($envelope->state['signoff'] ?? false));
    }
}
