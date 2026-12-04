<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One persisted evaluation report (a dataset run's aggregate + cases).
 *
 * @property string $id The unique identifier for the eval run (UUID).
 * @property int|string|null $user_id The owning user who ran the eval.
 * @property string $dataset_key Dataset identity.
 * @property string $agent Agent key the dataset ran against.
 * @property int $case_count Total cases.
 * @property int $passed_count Passed cases.
 * @property int $failed_count Failed cases.
 * @property string $pass_rate Pass rate 0..1 (decimal string).
 * @property int $input_tokens Aggregate input tokens.
 * @property int $output_tokens Aggregate output tokens.
 * @property string|null $estimated_cost Estimated USD cost snapshot.
 * @property int $duration_ms Aggregate duration.
 * @property array<string, mixed> $cases Per-case outcomes.
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class AiEvalRun extends Model
{
    use HasUuids;

    protected $fillable = [
        'user_id',
        'dataset_key',
        'agent',
        'case_count',
        'passed_count',
        'failed_count',
        'pass_rate',
        'input_tokens',
        'output_tokens',
        'estimated_cost',
        'duration_ms',
        'cases',
    ];

    /**
     * Get the attribute casts for the model.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'case_count' => 'integer',
            'passed_count' => 'integer',
            'failed_count' => 'integer',
            'input_tokens' => 'integer',
            'output_tokens' => 'integer',
            'duration_ms' => 'integer',
            'cases' => 'array',
        ];
    }
}
