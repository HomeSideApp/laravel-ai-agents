<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Create the pgvector chunk table backing AiRagChunk.
     *
     * Requires the pgvector extension on Postgres (CREATE EXTENSION vector
     * is the host's concern, see docs/rag/design.md). The vector column is
     * untyped by default: chunks of different embedding profiles (and
     * therefore dimensions) coexist, but no HNSW index can exist until the
     * host fixes one dimension. Configure
     * AI_AGENTS_RAG_PGVECTOR_DIMENSIONS to get a typed column plus an HNSW
     * cosine index in one migration; re-running after changing it is a
     * rebuild. MariaDB's VECTOR always requires a fixed dimension.
     */
    public function up(): void
    {
        $dimensions = config('ai-agents.rag.stores.pgvector.dimensions');

        // Native vector columns exist on Postgres (pgvector) and MariaDB
        // (11.7+ VECTOR) only; other drivers (the testbench SQLite suite)
        // create the table without it. MariaDB REQUIRES the fixed
        // dimension for the migration to add its typed column.
        $driver = Schema::getConnection()->getDriverName();
        $supportsVector = in_array($driver, ['pgsql', 'mariadb'], true);
        $mariadbDimensions = $driver === 'mariadb'
            ? config('ai-agents.rag.stores.mariadb.dimensions')
            : null;

        if ($supportsVector && $driver === 'mariadb' && $mariadbDimensions === null) {
            throw new RuntimeException(
                'MariaDB VECTOR requires a fixed dimension: set ai-agents.rag.stores.mariadb.dimensions (or AI_AGENTS_RAG_MARIADB_DIMENSIONS) before migrating.',
            );
        }

        Schema::create('ai_rag_chunks', function (Blueprint $table) use ($dimensions, $supportsVector, $driver, $mariadbDimensions) {
            $table->uuid('id')->primary();
            $table->string('collection')->default('default');
            $table->foreignIdFor((string) config('ai-agents.user_model', 'App\\Models\\User'), 'user_id')->nullable()->nullOnDelete();
            $table->string('document_key');
            $table->unsignedSmallInteger('chunk_index');
            $table->text('text');
            $table->json('metadata')->nullable();
            // Fingerprint of the embedding space the vector lives in
            // (EmbeddingProfileFingerprint); queries refuse to mix spaces.
            $table->string('profile_fingerprint');
            $table->timestamps();

            if ($supportsVector) {
                $table->vector(
                    'vector',
                    $driver === 'mariadb' ? (int) $mariadbDimensions : ($dimensions !== null ? (int) $dimensions : null),
                )->nullable();
            }

            $table->unique(['collection', 'user_id', 'document_key', 'chunk_index']);
            $table->index(['collection', 'user_id']);
            $table->index(['collection', 'document_key']);

            if ($dimensions !== null && $supportsVector) {
                $table->vectorIndex('vector');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('ai_rag_chunks');
    }
};
