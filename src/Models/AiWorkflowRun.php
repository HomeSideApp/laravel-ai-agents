<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One execution attempt of a host workflow definition.
 *
 * State text follows the content-mode policy (encrypted by default);
 * definition_hash pins the code the run started with.
 *
 * @property string $id The unique identifier for the run (UUID).
 * @property string|null $user_id The owning user (scope).
 * @property int|string|null $tenant_id Tenant scope (column-tenant variant only).
 * @property string $definition_key Host-defined definition identity.
 * @property string $definition_hash Content hash of the starting plan.
 * @property string $status running|paused|ok|error|cancelled.
 * @property string|null $node_key Checkpoint pointer (current/next node).
 * @property int $step_index Position in the ordered plan.
 * @property string|null $state Serialized envelope (content-mode applied).
 * @property string $content_mode How state text is stored.
 * @property string|null $wait_key Active wait identifier (paused runs).
 * @property string|null $wait_prompt Human-readable pause prompt.
 * @property string|null $error_message Structured failure message.
 * @property array<string, mixed>|null $metadata
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class AiWorkflowRun extends Model
{
    use HasUuids;

    public const STATUS_RUNNING = 'running';

    public const STATUS_PAUSED = 'paused';

    public const STATUS_OK = 'ok';

    public const STATUS_ERROR = 'error';

    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'user_id',
        'tenant_id',
        'definition_key',
        'definition_hash',
        'status',
        'node_key',
        'step_index',
        'state',
        'content_mode',
        'wait_key',
        'wait_prompt',
        'error_message',
        'metadata',
    ];

    /**
     * Get the attribute casts for the model.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'step_index' => 'integer',
            'metadata' => 'array',
        ];
    }
}
