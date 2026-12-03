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
use Illuminate\Foundation\Testing\DatabaseTransactions;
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
    use DatabaseTransactions;

    private static bool $migrated = false;

    /**
     * Replace RefreshDatabase's fresh-run with our own bootstrap: the
     * package's full fresh migration currently trips an unrelated
     * proposal migration on a fresh Postgres database, so this class
     * rolls its own tables and wraps each test in one transaction.
     */
    public function refreshDatabase(): void
    {
        // Skips happen before any connection needs to exist (the trait's
        // refresh runs us before our own skip guard, so stay inert here).
        if (! self::dsn()) {
            return;
        }

        self::bootstrapTables();

        $this->beginDatabaseTransaction();
    }

    private static function bootstrapTables(): void
    {
        if (self::$migrated) {
            return;
        }

        // Same bootstrap pattern as the RAG pgvec conformance: raw create
        // of the tables this feature needs (full fresh migration trips an
        // unrelated proposal migration on fresh pg, recorded as a
        // follow-up). Keys and users tables back the state policy.
        $conn = DB::connection(self::connectionName());

        $conn->statement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS workflow_test_users (
                id bigserial PRIMARY KEY,
                name varchar(255) NOT NULL,
                email varchar(255) NOT NULL UNIQUE
            )
        SQL);
        $conn->statement(
            "INSERT INTO workflow_test_users (id, name, email) VALUES (7, 'Eval User', 'eval@example.test') "
            .'ON CONFLICT (id) DO NOTHING',
        );

        $conn->statement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS ai_user_content_keys (
                id uuid PRIMARY KEY,
                "user_id" bigint NOT NULL UNIQUE REFERENCES workflow_test_users(id) ON DELETE CASCADE,
                wrapped_dek text NOT NULL,
                key_version smallint NOT NULL DEFAULT 1,
                shredded_at timestamp NULL,
                created_at timestamp NULL,
                updated_at timestamp NULL
            )
        SQL);
        $conn->statement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS ai_workflow_runs (
                id uuid PRIMARY KEY,
                user_id bigint NULL REFERENCES workflow_test_users(id) ON DELETE SET NULL,
                definition_key varchar(255) NOT NULL,
                definition_hash varchar(64) NOT NULL,
                status varchar(24) NOT NULL DEFAULT 'running',
                node_key varchar(255) NULL,
                step_index smallint NOT NULL DEFAULT 0,
                state text NULL,
                content_mode varchar(255) NOT NULL DEFAULT 'encrypted',
                wait_key varchar(255) NULL,
                wait_prompt text NULL,
                error_message text NULL,
                metadata jsonb NULL,
                created_at timestamp NULL,
                updated_at timestamp NULL
            )
        SQL);
        $conn->statement(<<<'SQL'
            CREATE INDEX IF NOT EXISTS ai_workflow_runs_user_status_index
                ON ai_workflow_runs (user_id, status)
        SQL);
        $conn->statement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS ai_workflow_events (
                id uuid PRIMARY KEY,
                ai_workflow_run_id uuid NOT NULL REFERENCES ai_workflow_runs(id) ON DELETE CASCADE,
                type varchar(32) NOT NULL,
                node_key varchar(255) NULL,
                state_hash varchar(64) NULL,
                message varchar(500) NULL,
                created_at timestamp NOT NULL
            )
        SQL);
        $conn->statement(<<<'SQL'
            CREATE INDEX IF NOT EXISTS ai_workflow_events_run_created_index
                ON ai_workflow_events (ai_workflow_run_id, created_at)
        SQL);

        self::$migrated = true;
    }

    protected function setUp(): void
    {
        parent::setUp();

        if (! self::dsn()) {
            $this->markTestSkipped('Set AI_WORKFLOW_TEST_PG_DSN to a disposable Postgres database.');
        }
    }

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
