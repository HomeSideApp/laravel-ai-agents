<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Models;

use HomeSide\AiAgents\Database\Factories\AiGlobalSettingFactory;
use HomeSide\AiAgents\Enums\TenantIsolation;
use HomeSide\AiAgents\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Global AI settings, such as the extra system prompt applied to all modules.
 *
 * Rows with a null tenant key are installation-wide settings; rows carrying
 * the configured tenant foreign key (e.g. household_id) are tenant-scoped
 * overrides. The legacy global()/forModule() scopes only ever target the
 * installation rows, so existing callers keep their semantics.
 *
 * @property string $id The unique identifier for the global setting (UUID).
 * @property string|null $module The module the setting applies to, or null for the global setting.
 * @property string|null $extra_prompt The extra system prompt applied to the module.
 * @property string|int|null $household_id The tenant id (column name configurable), if any.
 * @property Carbon|null $created_at The timestamp when the setting was created.
 * @property Carbon|null $updated_at The timestamp when the setting was last updated.
 */
class AiGlobalSetting extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<AiGlobalSettingFactory> */
    use HasFactory, HasUuids;

    protected $fillable = [
        'module',
        'extra_prompt',
    ];

    /**
     * Query scope: the installation-wide setting (module column null).
     *
     * PromptCompositor reads this row's extra_prompt as the global policy
     * layer applied to every agent run. Tenant rows are excluded.
     *
     * @param  Builder<AiGlobalSetting>  $query  The builder being scoped.
     * @return Builder<AiGlobalSetting> The single module-less row (at most).
     */
    public function scopeGlobal(Builder $query): Builder
    {
        $query->whereNull('module');

        $tenantColumn = $this->tenantColumn();

        if ($tenantColumn !== null) {
            $query->whereNull($tenantColumn);
        }

        return $query;
    }

    /**
     * Query scope: the installation setting of one specific module.
     *
     * @param  Builder<AiGlobalSetting>  $query  The builder being scoped.
     * @param  string  $module  The module identifier (e.g. 'recipes').
     * @return Builder<AiGlobalSetting> Installation rows where module matches exactly.
     */
    public function scopeForModule(Builder $query, string $module): Builder
    {
        $query->where('module', $module);

        $tenantColumn = $this->tenantColumn();

        if ($tenantColumn !== null) {
            $query->whereNull($tenantColumn);
        }

        return $query;
    }

    /**
     * Query scope: a tenant's global setting (module column null).
     *
     * @param  Builder<AiGlobalSetting>  $query  The builder being scoped.
     * @param  int|string  $tenantId  The tenant identifier.
     * @return Builder<AiGlobalSetting> The tenant's module-less row (at most).
     */
    public function scopeForTenantGlobal(Builder $query, int|string $tenantId): Builder
    {
        $tenantColumn = $this->tenantColumn();

        if ($tenantColumn === null) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where($tenantColumn, $tenantId)->whereNull('module');
    }

    /**
     * Query scope: a tenant's setting for one specific module.
     *
     * @param  Builder<AiGlobalSetting>  $query  The builder being scoped.
     * @param  int|string  $tenantId  The tenant identifier.
     * @param  string  $module  The module identifier (e.g. 'economy').
     * @return Builder<AiGlobalSetting> Tenant rows where module matches exactly.
     */
    public function scopeForTenantModule(Builder $query, int|string $tenantId, string $module): Builder
    {
        $tenantColumn = $this->tenantColumn();

        if ($tenantColumn === null) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where($tenantColumn, $tenantId)->where('module', $module);
    }

    /**
     * The configured tenant foreign key column when column isolation is active.
     */
    private function tenantColumn(): ?string
    {
        if (TenantIsolation::fromConfig() !== TenantIsolation::Column) {
            return null;
        }

        $key = config('ai-agents.tenant.foreign_key');

        return is_string($key) && $key !== '' ? $key : 'tenant_id';
    }
}
