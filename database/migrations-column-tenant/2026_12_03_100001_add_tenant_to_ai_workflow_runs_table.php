<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the configured tenant foreign key to the workflow tables.
     *
     * The column type is inferred with foreignIdFor() from the configured
     * tenant model (integer or UUID tenant keys). Only loaded when
     * config('ai-agents.tenant.enabled') is true.
     */
    public function up(): void
    {
        $foreignKey = (string) config('ai-agents.tenant.foreign_key', 'tenant_id');
        $tenantModel = (string) config('ai-agents.tenant.model', 'App\\Models\\Team');

        Schema::table('ai_workflow_runs', function (Blueprint $table) use ($foreignKey, $tenantModel): void {
            $table->foreignIdFor($tenantModel, $foreignKey)->nullable()->nullOnDelete();

            $table->index([$foreignKey, 'status']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $foreignKey = (string) config('ai-agents.tenant.foreign_key', 'tenant_id');

        Schema::table('ai_workflow_runs', function (Blueprint $table) use ($foreignKey): void {
            $table->dropForeign([$foreignKey]);
            $table->dropIndex([$foreignKey, 'status']);
            $table->dropColumn($foreignKey);
        });
    }
};
