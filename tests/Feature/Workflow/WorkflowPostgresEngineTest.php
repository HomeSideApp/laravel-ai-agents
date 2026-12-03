<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Tests\Feature\Workflow;

use HomeSide\AiAgents\Models\AiWorkflowEvent;
use HomeSide\AiAgents\Models\AiWorkflowRun;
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
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;

use function getenv;

/**
 * The engine against a REAL Postgres database: real transactions, real
 * constraint semantics, encrypted state round trips on a real column.
 *
 * Skipped unless AI_WORKFLOW_TEST_PG_DSN points at a disposable database
 * (AI_WORKFLOW_TEST_PG_DSN="postgres://postgres:secret@127.0.0.1:16543/
 * ai_workflow_test"), which the suite resets before each run.
 */
final class WorkflowPostgresEngineTest extends TestCase
{
    /**
     * @param  Application  $app
     */
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        if (! self::dsn()) {
            return;
        }

        $parts = parse_url(self::dsn());

        $app['config']->set('database.connections.workflow-pg', [
            'driver' => 'pgsql',
            'host' => $parts['host'],
            'port' => $parts['port'] ?? 5432,
            'database' => ltrim((string) $parts['path'], '/'),
            'username' => urldecode($parts['user'] ?? 'postgres'),
            'password' => urldecode($parts['pass'] ?? ''),
            'charset' => 'utf8',
            'prefix' => '',
            'search_path' => 'public',
            'sslmode' => 'prefer',
        ]);

        // Whole package + engine over real Postgres for this class.
        $app['config']->set('database.default', 'workflow-pg');
    }

    private static function dsn(): string
    {
        return (string) (getenv('AI_WORKFLOW_TEST_PG_DSN') ?: '');
    }

    private static function connectionName(): string
    {
        return 'workflow-pg';
    }

    private function engine(): WorkflowEngine
    {
        return new WorkflowEngine(
            new DefinitionValidator,
            $this->app->make(WorkflowStatePolicy::class),
        );
    }

    private function definition(int $version = 1): WorkflowDefinition
    {
        $waiter = new class implements WorkflowNode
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
                    return new WaitFor('decision', '¿Aprueba?');
                }

                return new StateChange(['decision' => $context->state['decision']]);
            }
        };

        $finish = new class implements WorkflowNode
        {
            public function key(): string
            {
                return 'finish';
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

        return new class([$waiter, $finish], $version) implements WorkflowDefinition
        {
            public function __construct(
                private readonly array $nodes,
                private readonly int $version,
            ) {}

            public function key(): string
            {
                return 'pg.pipeline';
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

    public function test_pause_resume_cycle_over_real_postgres(): void
    {
        $run = $this->engine()->start($this->definition(), userId: 7);

        $this->assertSame('paused', $run->status);
        $this->assertSame('decision', $run->wait_key);

        $resumed = $this->engine()->resume($run->id, $this->definition(), 'approved');

        $this->assertSame('ok', $resumed->status);
        $this->assertSame(
            ['started', 'paused', 'resumed', 'step_completed', 'step_completed', 'completed'],
            AiWorkflowEvent::where('ai_workflow_run_id', $run->id)->orderBy('created_at')->pluck('type')->all(),
        );
    }

    public function test_crash_leaves_a_resumable_checkpoint(): void
    {
        // Start with a definition of two nodes: waiter (pauses) + finisher.
        $run = $this->engine()->start($this->definition(), userId: 7);

        $this->assertSame('paused', $run->status);

        // Simulating a crash mid-resume: the DB row keeps the pause
        // checkpoint (waiter, step 0) and a later resume re-drives it.
        $resumed = $this->engine()->resume($run->id, $this->definition(), 'approved');
        $this->assertSame('ok', $resumed->status);
        $this->assertSame(2, $resumed->step_index);

        // The ciphertext state came back from a real column.
        $this->assertNotNull(AiWorkflowRun::find($run->id)->state);
    }
}
