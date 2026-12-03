<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the configured tenant foreign key to the ai_rag_chunks table.
     *
     * The column type is inferred with foreignIdFor() from the configured
     * tenant model (integer or UUID tenant keys). Only loaded when
     * config('ai-agents.tenant.enabled') is true.
     */
    public function up(): void
    {
        $foreignKey = (string) config('ai-agents.tenant.foreign_key', 'tenant_id');
        $tenantModel = (string) config('ai-agents.tenant.model', 'App\\Models\\Team');

        Schema::table('ai_rag_chunks', function (Blueprint $table) use ($foreignKey, $tenantModel): void {
            $table->foreignIdFor($tenantModel, $foreignKey)->nullable()->nullOnDelete();

            // Tenant scope joins the identity: the same document key under
            // two tenants is two documents. The unique index that included
            // user_id alone is replaced; unconstrained (system-level) rows
            // keep user_id NULL in both shapes.
            $table->dropUnique('ai_rag_chunks_collection_user_id_document_key_chunk_index_unique');
            $table->unique([$foreignKey, 'collection', 'document_key', 'chunk_index']);
            $table->index([$foreignKey, 'collection']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $foreignKey = (string) config('ai-agents.tenant.foreign_key', 'tenant_id');

        Schema::table('ai_rag_chunks', function (Blueprint $table) use ($foreignKey): void {
            $table->dropForeign([$foreignKey]);
            $table->dropIndex([$foreignKey, 'collection']);
            $table->dropUnique([$foreignKey, 'collection', 'document_key', 'chunk_index']);
            $table->dropColumn($foreignKey);

            $table->unique(['collection', 'user_id', 'document_key', 'chunk_index']);
        });
    }
};
