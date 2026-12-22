<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make ai_global_settings tenant-aware.
     *
     * Installation rows keep a null tenant key; tenant/household rows carry
     * the configured tenant foreign key. The installation-wide unique module
     * constraint is replaced by a composite unique on (tenant, module).
     */
    public function up(): void
    {
        $foreignKey = (string) config('ai-agents.tenant.foreign_key', 'tenant_id');
        $tenantModel = (string) config('ai-agents.tenant.model', 'App\\Models\\Team');

        Schema::table('ai_global_settings', function (Blueprint $table) use ($foreignKey, $tenantModel): void {
            $table->foreignIdFor($tenantModel, $foreignKey)->nullable()->cascadeOnDelete();

            $table->dropUnique(['module']);
            $table->unique([$foreignKey, 'module'], 'ai_global_settings_scope_module_unique');
            $table->index($foreignKey);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $foreignKey = (string) config('ai-agents.tenant.foreign_key', 'tenant_id');

        Schema::table('ai_global_settings', function (Blueprint $table) use ($foreignKey): void {
            $table->dropForeign([$foreignKey]);
            $table->dropUnique('ai_global_settings_scope_module_unique');
            $table->dropIndex([$foreignKey]);
            $table->unique('module');
            $table->dropColumn($foreignKey);
        });
    }
};
