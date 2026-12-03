<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Tests\Feature\Rag;

use HomeSide\AiAgents\Rag\Contracts\VectorStore;
use HomeSide\AiAgents\Rag\VectorStores\PgVectorVectorStore;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;

use function getenv;

/**
 * pgvector conformance against a real Postgres + pgvector database.
 *
 * Skipped unless AI_RAG_TEST_PG_DSN points at a disposable database, e.g.
 *
 *   AI_RAG_TEST_PG_DSN="postgres://postgres:secret@127.0.0.1:16543/ai_rag_test" \
 *     vendor/bin/phpunit tests/Feature/Rag
 *
 * The DSN target is destructively reset (ai_rag_chunks dropped/recreated
 * and CREATE EXTENSION vector attempted) on every run.
 */
final class PgVectorVectorStoreConformanceTest extends VectorStoreConformanceTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (getenv('AI_RAG_TEST_PG_DSN') === false || getenv('AI_RAG_TEST_PG_DSN') === '') {
            $this->markTestSkipped('Set AI_RAG_TEST_PG_DSN to a disposable Postgres+pgvector database.');
        }

        $this->resetTable();
    }

    protected function makeStore(): VectorStore
    {
        return new PgVectorVectorStore('rag-test');
    }

    /**
     * @param  Application  $app
     */
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $dsn = (string) getenv('AI_RAG_TEST_PG_DSN');

        if ($dsn === '') {
            return;
        }

        $parts = parse_url($dsn);

        if ($parts === false || ! isset($parts['host'], $parts['path'])) {
            return;
        }

        $app['config']->set('database.connections.rag-test', [
            'driver' => 'pgsql',
            'host' => $parts['host'],
            'port' => $parts['port'] ?? 5432,
            'database' => ltrim($parts['path'], '/'),
            'username' => urldecode($parts['user'] ?? 'postgres'),
            'password' => urldecode($parts['pass'] ?? ''),
            'charset' => 'utf8',
            'prefix' => '',
            'search_path' => 'public',
            'sslmode' => 'prefer',
        ]);
    }

    /**
     * Destructively recreate the conformance table.
     */
    private function resetTable(): void
    {
        $connection = DB::connection('rag-test');

        $connection->statement('CREATE EXTENSION IF NOT EXISTS vector');
        $connection->statement('DROP TABLE IF EXISTS ai_rag_chunks');
        $connection->statement(<<<'SQL'
            CREATE TABLE ai_rag_chunks (
                id uuid PRIMARY KEY,
                collection varchar(255) NOT NULL DEFAULT 'default',
                user_id varchar(64) NULL,
                tenant_id varchar(64) NULL,
                document_key varchar(255) NOT NULL,
                chunk_index smallint NOT NULL,
                text text NOT NULL,
                metadata jsonb NULL,
                vector vector NULL,
                profile_fingerprint varchar(255) NOT NULL,
                CONSTRAINT ai_rag_chunks_scope_document_unique
                    UNIQUE (collection, user_id, document_key, chunk_index)
            )
        SQL);
        $connection->statement(
            'CREATE INDEX ai_rag_chunks_collection_user_index ON ai_rag_chunks (collection, user_id)'
        );
    }
}
