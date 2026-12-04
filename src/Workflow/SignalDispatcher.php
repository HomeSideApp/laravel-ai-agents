<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Workflow;

use HomeSide\AiAgents\Models\AiWorkflowRun;
use HomeSide\AiAgents\Workflow\Contracts\WorkflowDefinition;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * The signal dispatcher: delivers a named signal to every paused run
 * awaiting it within the sender's scope, resuming each with the payload
 * at the signal key the AwaitSignal node declared.
 *
 * Delivery is scoped: the sender's user id (and tenant when set) guards
 * which runs receive it, so one tenant cannot signal another's runs.
 */
final class SignalDispatcher
{
    public function __construct(
        private readonly WorkflowEngine $engine,
    ) {}

    /**
     * Send a signal to all awaiting runs in scope. Returns the number of
     * runs actually resumed.
     *
     * @param  mixed  $payload  Stored at each waiter's declared state key.
     */
    public function send(string $signalKey, mixed $payload, int|string|null $userId, int|string|null $tenantId = null): int
    {
        if (! str_starts_with($signalKey, 'signal.')) {
            throw new InvalidArgumentException('Signal keys must start with "signal.".');
        }

        $query = AiWorkflowRun::query()
            ->where('status', AiWorkflowRun::STATUS_PAUSED)
            ->where('wait_key', $signalKey);

        if ($userId !== null) {
            $query->where('user_id', (int) $userId);
        }

        if ($tenantId !== null) {
            $query->where('tenant_id', $tenantId);
        }

        /** @var list<AiWorkflowRun> $matches */
        $matches = $query->get()->all();

        $resumed = 0;

        foreach ($matches as $run) {
            try {
                // The payload lands at the signal key (engine resume stores
                // it at the run's wait key = the signal key), where the
                // awaiting node reads it.
                DB::transaction(fn () => $this->engine->resume(
                    $run->id,
                    $this->definitionFor($run),
                    $payload,
                ));

                $resumed++;
            } catch (RuntimeException) {
                continue; // Drift-refused or concurrently moved on: skip.
            }
        }

        return $resumed;
    }

    private function definitionFor(AiWorkflowRun $run): WorkflowDefinition
    {
        $resolver = app()->bound(ResolvesWorkflowDefinitions::class)
            ? app(ResolvesWorkflowDefinitions::class)
            : null;

        if ($resolver === null) {
            throw new RuntimeException(
                'No workflow definition resolver bound; register one to enable cross-run signals.',
            );
        }

        return $resolver->resolve($run->definition_key, (int) ($run->metadata['definition_version'] ?? 1));
    }
}
