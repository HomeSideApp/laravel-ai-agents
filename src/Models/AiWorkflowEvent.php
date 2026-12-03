<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One append-only transition of a workflow run.
 *
 * The log is the audit trail; readers never reconstruct state from it.
 *
 * @property string $id The unique identifier for the event (UUID).
 * @property string $ai_workflow_run_id The run the event belongs to.
 * @property string $type started|step_completed|paused|resumed|error|cancelled|completed.
 * @property string|null $node_key Node involved in the transition.
 * @property string|null $state_hash Envelope hash after the transition.
 * @property string|null $message Short human-readable description.
 * @property Carbon|null $created_at
 *
 * Relationships:
 * @property AiWorkflowRun|null $run The workflow run the event belongs to.
 */
class AiWorkflowEvent extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    protected $fillable = [
        'ai_workflow_run_id',
        'type',
        'node_key',
        'state_hash',
        'message',
    ];

    /** @return BelongsTo<AiWorkflowRun, $this> */
    public function run(): BelongsTo
    {
        return $this->belongsTo(AiWorkflowRun::class, 'ai_workflow_run_id');
    }
}
