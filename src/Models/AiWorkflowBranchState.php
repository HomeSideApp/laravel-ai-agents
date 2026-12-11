<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One externalized branch state of a workflow run.
 *
 * Storage only: the engine encrypts and hashes; this model never
 * transforms content.
 *
 * @property string $id The unique identifier for the stored state (UUID).
 * @property string $ai_workflow_run_id The owning run.
 * @property string $branch_key The branch whose state is stored.
 * @property int|string|null $user_id The owning user (scope).
 * @property string $state The serialized state (content-mode applied).
 * @property string $state_hash Integrity hash of the plaintext envelope JSON.
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class AiWorkflowBranchState extends Model
{
    use HasUuids;

    protected $fillable = [
        'ai_workflow_run_id',
        'branch_key',
        'user_id',
        'state',
        'state_hash',
    ];

    /**
     * Get the attribute casts for the model.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'ai_workflow_run_id' => 'string',
        ];
    }
}
