<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Tests\Feature\Rag;

use HomeSide\AiAgents\Rag\Contracts\VectorStore;
use HomeSide\AiAgents\Rag\VectorStores\MariaDbVectorStore;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;

use function getenv;

/**
 * MariaDB VECTOR conformance against a real MariaDB 11.7+ database.
 *
 * Skipped unless AI_RAG_TEST_MARIADB_DSN points at a disposable database,
 * e.g.
 *
 *   AI_RAG_TEST_MARIADB_DSN="mysql://root:secret@127.0.0.1:16036/ai_rag_test" \
 *     vendor/bin/phpunit tests/Feature/Rag
 *
 * The database is destructively reset (ai_rag_chunks dropped/recreated
 * with the VECTOR(dim) column + cosine index) on every run.
 */
final class MariaDbVectorStoreConformanceTest extends VectorStoreConformanceTestCase
{
    protected const FINGERPRINT = 'fp-mariadb-1';

    protected function setUp(): void
    {
        parent::setUp();

        if (getenv('AI_RAG_TEST_MARIADB_DSN') === false || getenv('AI_RAG_TEST_MARIADB_DSN') === '') {
            $this->markTestSkipped('Set AI_RAG_TEST_MARIADB_DSN to a disposable MariaDB 11.7+ database.');
        }

        $this->resetTable();
    }

    protected function makeStore(): VectorStore
    {
        return new MariaDbVectorStore(dimensions: 2, connection: 'rag-mariadb');
    }

    /**
     * The conformance base uses 2-dimension vectors (this driver enforces
     * a fixed dimension, so the store is created with dim 2).
     */
    protected function vector(): array
    {
        return [1.0, 0.0];
    }

    /**
     * @param  Application  $app
     */
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $dsn = (string) getenv('AI_RAG_TEST_MARIADB_DSN');

        if ($dsn === '') {
            return;
        }

        $parts = parse_url($dsn);

        if ($parts === false || ! isset($parts['host'], $parts['path'])) {
            return;
        }

        $app['config']->set('database.connections.rag-mariadb', [
            'driver' => 'mariadb',
            'host' => $parts['host'],
            'port' => $parts['port'] ?? 3306,
            'database' => ltrim($parts['path'], '/'),
            'username' => urldecode($parts['user'] ?? 'root'),
            'password' => urldecode($parts['pass'] ?? ''),
            'charset' => 'utf8mb4',
            'prefix' => '',
        ]);
    }

    /**
     * Destructively recreate the conformance table: MariaDB VECTOR needs
     * the fixed dimension (2, matching the conformance vectors) and an
     * HNSW cosine index.
     */
    private function resetTable(): void
    {
        $connection = DB::connection('rag-mariadb');

        $connection->statement('DROP TABLE IF EXISTS ai_rag_chunks');
        $connection->statement(<<<'SQL'
            CREATE TABLE ai_rag_chunks (
                id char(36) PRIMARY KEY,
                collection varchar(255) NOT NULL DEFAULT 'default',
                user_id bigint unsigned NULL,
                tenant_id bigint unsigned NULL,
                document_key varchar(255) NOT NULL,
                chunk_index smallint NOT NULL,
                `text` mediumtext NOT NULL,
                metadata json NULL,
                `vector` vector(2) NOT NULL,
                profile_fingerprint varchar(255) NOT NULL,
                created_at timestamp NULL,
                updated_at timestamp NULL,
                CONSTRAINT ai_rag_chunks_scope_document_unique
                    UNIQUE (collection, user_id, document_key, chunk_index)
            )
        SQL);
        $connection->statement(
            'ALTER TABLE ai_rag_chunks ADD VECTOR INDEX (`vector`) M=6 DISTANCE=cosine'
        );
        $connection->statement(
            'CREATE INDEX ai_rag_chunks_collection_user_index ON ai_rag_chunks (collection, user_id)'
        );
    }
}
