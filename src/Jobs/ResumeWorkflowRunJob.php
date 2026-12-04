<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Jobs;

use HomeSide\AiAgents\Models\AiWorkflowRun;
use HomeSide\AiAgents\Workflow\ResolvesWorkflowDefinitions;
use HomeSide\AiAgents\Workflow\WorkflowEngine;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Stancl\Tenancy\Tenancy;
use Throwable;

/**
 * Queued resume for workflow runs: re-drives a paused run with a resume
 * payload through the definition registry (the engine's drift refusal
 * and status guards apply unchanged). A no-op on terminal runs, so
 * double-dispatch and late decisions are harmless.
 *
 * Tenant-aware like ExecuteActionProposalJob (stancl database mode).
 */
final class ResumeWorkflowRunJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /**
     * @param  mixed  $payload  Stored at the run's wait key.
     * @param  string|null  $tenantKey  The tenant key (database mode).
     */
    public function __construct(
        public readonly string $runId,
        public mixed $payload = null,
        public ?string $tenantKey = null,
    ) {}

    /**
     * Number of attempts before giving up (resume is idempotent, retries
     * are harmless).
     */
    public int $tries = 3;

    /**
     * Backoff in seconds between retries.
     *
     * @var int|array<int>
     */
    public array|int $backoff = 30;

    public function handle(ResolvesWorkflowDefinitions $definitions, WorkflowEngine $engine): void
    {
        if ($this->tenantKey !== null && (function_exists('tenancy') || class_exists(Tenancy::class))) {
            try {
                // @phpstan-ignore-next-line
                tenancy()->initialize($this->tenantKey);
            } catch (Throwable) {
                // Stancl tenancy may not be fully bootstrapped on the queue
                // side; the job still works in none/column modes.
            }
        }

        /** @var AiWorkflowRun|null $run */
        $run = AiWorkflowRun::query()->find($this->runId);

        if ($run === null) {
            return;
        }

        if (! in_array($run->status, [AiWorkflowRun::STATUS_RUNNING, AiWorkflowRun::STATUS_PAUSED], true)) {
            return; // Idempotent no-op on terminal runs.
        }

        $engine->resume(
            $run->id,
            $definitions->resolve(
                $run->definition_key,
                (int) ($run->metadata['definition_version'] ?? 1),
            ),
            $this->payload,
        );
    }
}
