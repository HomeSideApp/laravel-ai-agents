<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Workflow;

use HomeSide\AiAgents\AiAgentManager;
use HomeSide\AiAgents\Execution\AiExecutionContextData;
use HomeSide\AiAgents\Models\AiRun;
use HomeSide\AiAgents\Models\AiWorkflowEvent;
use HomeSide\AiAgents\Models\AiWorkflowRun;
use HomeSide\AiAgents\Workflow\Contracts\HasRetryPolicy;
use HomeSide\AiAgents\Workflow\Contracts\WorkflowDefinition;
use HomeSide\AiAgents\Workflow\Contracts\WorkflowNode;
use HomeSide\AiAgents\Workflow\Contracts\WorkflowPlannedDefinition;
use HomeSide\AiAgents\Workflow\Envelope\WorkflowEnvelope;
use HomeSide\AiAgents\Workflow\StateStore\BranchStateStore;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * The step machine over DB-backed runs (sequential day one).
 *
 * Each node's commit is one transaction — envelope (state + pointer)
 * plus the transition event — so the run advances or does not. A crash
 * before the commit leaves the previous checkpoint intact and the node
 * re-executes on resume (nodes must be idempotent). Waits pause the run;
 * resume applies the payload to the waiting key and continues.
 */
final class WorkflowEngine
{
    public function __construct(
        private readonly DefinitionValidator $validator,
        private readonly WorkflowStatePolicy $statePolicy,
        private readonly ?AiAgentManager $agents = null,
        private readonly ?BranchStateStore $branchStore = null,
    ) {}

    /**
     * Start a run: validate the plan, persist the run row and drive it
     * synchronously until completion or the first pause.
     *
     * @param  array<string, mixed>  $initialState
     */
    public function start(
        WorkflowDefinition $definition,
        int|string|null $userId,
        int|string|null $tenantId = null,
        array $initialState = [],
    ): AiWorkflowRun {
        $plan = $definition instanceof WorkflowPlannedDefinition
            ? $this->validator->validatePlan($definition->nodes(), $definition->plan())
            : $this->validator->validate($definition->nodes());
        $nodes = $this->nodesOf($definition);
        $hash = self::planHash($this->validator->fingerprint($definition->nodes(), $definition->version(), $plan));

        $attributes = [
            'user_id' => $userId,
            'definition_key' => $definition->key(),
            'definition_hash' => $hash,
            'status' => AiWorkflowRun::STATUS_RUNNING,
            'node_key' => $plan[0],
            'step_index' => 0,
            'state' => $this->statePolicy->apply(
                (new WorkflowEnvelope(WorkflowEnvelope::SCHEMA, $initialState, 0))->toJson(),
                $userId ?? 0,
                $this->statePolicy->resolveMode(null),
            ),
            'metadata' => ['nodes' => $plan],
        ];

        if ($tenantId !== null) {
            $attributes['tenant_id'] = $tenantId;
        }

        $run = AiWorkflowRun::create($attributes);

        $this->logEvent($run->refresh(), 'started', $plan[0], 'Plan hash '.$hash);

        return $this->drive($run, $nodes, $plan);
    }

    /**
     * Resume a run: applies the resume payload to the active wait key
     * (when the run is paused with one) and continues driving the plan.
     *
     * `$resumeExpired` re-drives runs that expired (error with the
     * 'expired' marker): an admin decision lifts the pause, the error
     * clears, and the waiting node re-executes — its TTL restarts, so
     * the deadline refreshes instead of the run dying in a loop.
     *
     * @param  mixed  $payload  Stored at the wait key; nodes read it as state.
     */
    public function resume(string $runId, WorkflowDefinition $definition, mixed $payload = null, bool $resumeExpired = false): AiWorkflowRun
    {
        $run = AiWorkflowRun::query()->findOrFail($runId);

        if (! $resumeExpired && $run->status === AiWorkflowRun::STATUS_ERROR) {
            throw new InvalidArgumentException(sprintf(
                'Run [%s] is in error; pass resumeExpired to revive it (verify and fix first).',
                $runId,
            ));
        }

        if (! in_array($run->status, [AiWorkflowRun::STATUS_RUNNING, AiWorkflowRun::STATUS_PAUSED, AiWorkflowRun::STATUS_ERROR], true)) {
            throw new InvalidArgumentException(sprintf('Run [%s] is not resumable in status [%s].', $runId, $run->status));
        }

        $plan = $definition instanceof WorkflowPlannedDefinition
            ? $this->validator->validatePlan($definition->nodes(), $definition->plan())
            : $this->validator->validate($definition->nodes());

        if (self::planHash($this->validator->fingerprint($definition->nodes(), $definition->version(), $plan)) !== $run->definition_hash) {
            throw new RuntimeException(sprintf(
                'Definition [%s] changed since run [%s] started (hash mismatch); refusing to resume.',
                $definition->key(),
                $run->id,
            ));
        }

        $nodes = $this->nodesOf($definition);

        if ($run->status === AiWorkflowRun::STATUS_ERROR && $resumeExpired) {
            // Expired run revival: the error message is a TTL expiry; the
            // checkpoint is intact, so revive to paused semantics — the
            // waiting node re-executes with whatever payload arrives, and a
            // fresh pause record restarts its TTL clock. Cancelled runs
            // NEVER revive.
            if (str_contains((string) $run->error_message, 'expired')) {
                DB::transaction(function () use ($run): void {
                    $run->status = AiWorkflowRun::STATUS_PAUSED;
                    $run->error_message = null;
                    $run->save();

                    $this->logEvent($run->refresh(), 'resumed', $run->node_key, 'Expired run revived by operator; TTL restarts.');
                });
            } else {
                throw new InvalidArgumentException(sprintf(
                    'Run [%s] failed with a non-expiry error; fix the cause before reviving.',
                    $runId,
                ));
            }
        }

        if ($run->status === AiWorkflowRun::STATUS_PAUSED) {
            if ($run->wait_key === null) {
                throw new InvalidArgumentException(sprintf('Run [%s] is paused without an active wait.', $runId));
            }

            $envelope = $this->envelopeOf($run);
            $waitKey = (string) $run->wait_key;

            if ($envelope->forkPauseNode !== null && $envelope->forkPauseBranch !== null) {
                // Branch-wait resume: store the payload at the branch-scoped
                // key, clear the fork pause, and re-drive BRANCHES ONLY —
                // the pointer stays at the fork node until the join
                // completes, so the drive loop never re-runs completed
                // branch steps.
                $branchKey = $envelope->forkPauseBranch;
                $payloadKey = $envelope->forkPauseWait['resume_key'] ?? null;
                $branchStates = (array) ($envelope->branches ?? []);
                $branchPayload = $payload;

                if (isset($branchStates[$branchKey]) && $payloadKey !== null) {
                    $branchStates[$branchKey][$payloadKey] = $payload;
                }

                $resumed = $envelope->withBranches(
                    $branchStates,
                    (array) ($envelope->branchPointers ?? []),
                    (array) ($envelope->branchTargets ?? []),
                    (array) ($envelope->branchMergeInto ?? []),
                    (bool) ($envelope->branchNamespaced ?? true),
                );
                $resumed = new WorkflowEnvelope(
                    $resumed->schema,
                    $resumed->state,
                    $resumed->stepIndex,
                    null, // no fork pause anymore
                    $resumed->nodeKey,
                    $resumed->branches,
                    $resumed->branchPointers,
                    $resumed->branchTargets,
                    $resumed->branchMergeInto,
                    $resumed->branchNamespaced,
                    null,
                    null,
                    null,
                );

                $this->commitEnvelope($run, $resumed, 'resumed', sprintf('Branch wait [%s] resolved.', $waitKey));

                return $this->driveBranchesFromEnvelope($run->refresh(), $nodes, $plan, $resumed);
            }

            $envelope = new WorkflowEnvelope(
                $envelope->schema,
                array_merge($envelope->state, [$waitKey => $payload]),
                $envelope->stepIndex,
                null,
                $envelope->nodeKey,
            );

            $this->commitEnvelope($run, $envelope, 'resumed', sprintf('Wait [%s] resolved.', $waitKey));
        }

        return $this->drive($run->refresh(), $nodes, $plan);
    }

    /**
     * Cancel: idempotent; only running/paused are cancellable.
     */
    public function cancel(string $runId): AiWorkflowRun
    {
        $run = AiWorkflowRun::query()->findOrFail($runId);

        if (in_array($run->status, [AiWorkflowRun::STATUS_OK, AiWorkflowRun::STATUS_ERROR, AiWorkflowRun::STATUS_CANCELLED], true)) {
            return $run->refresh();
        }

        DB::transaction(function () use ($run): void {
            $run->status = AiWorkflowRun::STATUS_CANCELLED;
            $run->save();

            $this->logEvent($run->refresh(), 'cancelled', $run->node_key, 'Cancelled by operator.');
        });

        return $run->refresh();
    }

    /**
     * Drive from the run's pointer until a terminal status or a pause.
     *
     * @param  array<string, WorkflowNode>  $nodes
     * @param  list<string>  $plan
     */
    private function drive(AiWorkflowRun $run, array $nodes, array $plan): AiWorkflowRun
    {
        $envelope = $this->envelopeOf($run);

        while ($envelope->stepIndex < count($plan)) {
            $nodeKey = (string) $plan[$envelope->stepIndex];
            $node = $nodes[$nodeKey] ?? throw new InvalidArgumentException(
                sprintf('Run [%s] drift: node [%s] is not in the active definition.', $run->id, $nodeKey),
            );

            $context = new WorkflowContext(
                $run->id,
                $run->definition_key,
                $envelope->state,
                $run->user_id,
                $run->tenant_id,
            );

            try {
                $outcome = $this->executeWithRetries($node, $context, $nodeKey);
            } catch (Throwable $e) {
                // Crash pointer discipline: the exception left the run's
                // last checkpoint intact; mark the run error + event.
                DB::transaction(function () use ($run, $nodeKey, $e): void {
                    $run->status = AiWorkflowRun::STATUS_ERROR;
                    $run->error_message = mb_substr($e->getMessage(), 0, 500);
                    $run->save();

                    $this->logEvent($run->refresh(), 'error', $nodeKey, $e->getMessage());
                });

                throw $e;
            }

            if ($outcome instanceof Delegate && $this->agents === null) {
                throw new RuntimeException(
                    sprintf('Node [%s] delegates to an agent but no AiAgentManager was provided to the engine.', $nodeKey),
                );
            }

            if ($outcome instanceof AwaitSignal) {
                // Cross-run wait: pause with the SIGNAL key so the
                // dispatcher can find this run; store_as tells delivery
                // where the payload lands.
                DB::transaction(function () use ($run, $outcome): void {
                    $run->status = AiWorkflowRun::STATUS_PAUSED;
                    $run->wait_key = $outcome->key();
                    $run->wait_prompt = sprintf('Awaiting signal [%s].', $outcome->key());
                    $run->metadata = array_merge((array) $run->metadata, [
                        'wait_options' => ['signal' => true],
                    ]);
                    $run->save();

                    $this->logEvent($run->refresh(), 'paused', $outcome->nodeKey, sprintf('Signal [%s].', $outcome->key()));
                });

                return $run->refresh();
            }

            if ($outcome instanceof WaitFor) {
                $this->pause($run, $envelope, $outcome);

                return $run->refresh();
            }

            if ($outcome instanceof Fail) {
                DB::transaction(function () use ($run, $nodeKey, $outcome): void {
                    $run->status = AiWorkflowRun::STATUS_ERROR;
                    $run->error_message = $outcome->message;
                    $run->save();

                    $this->logEvent($run->refresh(), 'error', $nodeKey, $outcome->message);
                });

                return $run->refresh();
            }

            if ($outcome instanceof Branch) {
                $envelope = $this->runBranches($run, $envelope, $outcome, $nodes, $plan);

                $status = $run->refresh()->status;

                if ($status === AiWorkflowRun::STATUS_ERROR) {
                    throw new RuntimeException(sprintf(
                        'Run [%s] errored inside a branch; last checkpoint intact.',
                        $run->id,
                    ));
                }

                if ($status === AiWorkflowRun::STATUS_PAUSED) {
                    // A branch wait paused the family: stop driving here.
                    // resume() re-enters the fan-out from the frozen pointers.
                    return $run->refresh();
                }

                continue;
            }

            if ($outcome instanceof Delegate) {
                $reply = $this->delegateToAgent($run, $outcome);

                $envelope = new WorkflowEnvelope(
                    $envelope->schema,
                    array_merge($envelope->state, [$outcome->storeAs => $reply]),
                    $envelope->stepIndex + 1,
                    null,
                    $nodeKey,
                );

                $this->commitEnvelope($run, $envelope, 'step_completed', null);
                $run->refresh();
            }

            if ($outcome instanceof StateChange) {
                $envelope = new WorkflowEnvelope(
                    $envelope->schema,
                    array_merge($envelope->state, $outcome->changes),
                    $envelope->stepIndex + 1,
                    $envelope->wait,
                    $nodeKey,
                    // State-carrying fields ride along: dropping any of them
                    // silently corrupts the run (external branch references
                    // were lost here, orphaning offloaded states).
                    $envelope->branches,
                    $envelope->branchPointers,
                    $envelope->branchTargets,
                    $envelope->branchMergeInto,
                    $envelope->branchNamespaced,
                    $envelope->forkPauseNode,
                    $envelope->forkPauseBranch,
                    $envelope->forkPauseWait,
                    $envelope->branchExternal,
                );

                $this->commitEnvelope($run, $envelope, 'step_completed', null);
                $run->refresh();
            }
        }

        DB::transaction(function () use ($run): void {
            $run->status = AiWorkflowRun::STATUS_OK;
            $run->save();

            $this->logEvent($run->refresh(), 'completed', $run->node_key, 'All plan steps completed.');
        });

        $this->cleanupBranchStates($run);

        return $run->refresh();
    }

    /**
     * Persist the pause inside one transaction: wait record + pointer
     * unchanged (the waiting node re-executes with the resume payload).
     */
    private function pause(AiWorkflowRun $run, WorkflowEnvelope $envelope, WaitFor $wait): void
    {
        DB::transaction(function () use ($run, $wait): void {
            $run->status = AiWorkflowRun::STATUS_PAUSED;
            $run->wait_key = $wait->resumeKey;
            $run->wait_prompt = $wait->prompt;
            $run->metadata = array_merge((array) $run->metadata, [
                'wait_options' => $wait->options,
                'wait_wake_at' => $wait->wakeAt?->format(DATE_ATOM),
                'wait_wake_payload' => $wait->wakePayload,
                'wait_expires_at' => $wait->ttlSeconds !== null
                    ? now()->addSeconds($wait->ttlSeconds)->toIso8601String()
                    : null,
            ]);
            $run->save();

            $this->logEvent($run->refresh(), 'paused', $wait->nodeKey, sprintf('Wait [%s].', $wait->resumeKey));
        });
    }

    /**
     * Execute a node honoring its retry policy (HasRetryPolicy): thrown
     * exceptions retry up to maxAttempts with exponential in-process
     * backoff; a Fail OUTCOME never retries (deliberate termination).
     * Attempt events are logged for audit.
     */
    private function executeWithRetries(
        WorkflowNode $node,
        WorkflowContext $context,
        string $nodeKey,
    ): StepOutcome {
        $maxAttempts = $node instanceof HasRetryPolicy
            ? max(1, $node->maxAttempts())
            : 1;
        $baseBackoff = $node instanceof HasRetryPolicy
            ? max(0, $node->backoffSeconds())
            : 0;

        $attempt = 0;

        while (true) {
            $attempt++;

            try {
                return $node->execute($context)->for($nodeKey);
            } catch (Throwable $e) {
                if ($attempt >= $maxAttempts) {
                    throw $e;
                }

                $sleep = (int) min(
                    $baseBackoff * (2 ** ($attempt - 1)),
                    60,
                );

                $this->logAttemptEvent($context->runId, $nodeKey, $attempt, $sleep, $e);

                if ($sleep > 0) {
                    sleep($sleep);
                }
            }
        }
    }

    private function logAttemptEvent(string $runId, string $nodeKey, int $attempt, int $sleep, Throwable $e): void
    {
        AiWorkflowEvent::create([
            'ai_workflow_run_id' => $runId,
            'type' => 'retrying',
            'node_key' => $nodeKey,
            'message' => sprintf('Attempt %d failed (%s); retrying in %ds.', $attempt, mb_substr($e->getMessage(), 0, 120), $sleep),
        ]);
    }

    /**
     * The branch-state size threshold: branch states at or above this
     * byte size offload to the store (when one is configured). A null
     * store disables externalization entirely.
     */
    private function branchThresholdBytes(): int
    {
        if ($this->branchStore === null) {
            return 0; // Externalization disabled.
        }

        return max(0, (int) config('ai-agents.workflow.branch_state.threshold_bytes', 65536));
    }

    /**
     * Externalize oversized branch states: the OFFLOADED branch drops its
     * inline payload (the envelope shrinks) and carries a reference. The
     * stored text is the content-mode SEALED serialization of the branch
     * state (privacy applies before the store sees anything); the
     * reference carries the sealed-text hash for integrity verification.
     *
     * @param  array<string, array<string, mixed>>  $branchStates
     * @param  array<string, int>  $pointers
     * @param  array<string, list<string>>  $targets
     * @param  list<string>  $mergeInto
     * @return array{envelope: WorkflowEnvelope, offloaded: list<string>}
     */
    private function externalizeIfNeeded(WorkflowEnvelope $envelope, array $branchStates, array $pointers, array $targets, array $mergeInto, bool $namespaced, string $runId, int|string|null $userId, int|string|null $tenantId): array
    {
        $threshold = $this->branchThresholdBytes();

        if ($threshold <= 0 || $this->branchStore === null) {

            return ['envelope' => $envelope, 'offloaded' => []];
        }

        $external = [];
        $offloaded = [];

        foreach ($branchStates as $branchKey => $state) {
            $plaintext = (new WorkflowEnvelope($envelope->schema, $state, $envelope->stepIndex))->toJson();

            if (strlen($plaintext) < $threshold) {
                continue;
            }

            $sealed = $this->statePolicy->apply(
                $plaintext,
                $userId ?? 0,
                $this->statePolicy->resolveMode(null),
            ) ?? '';

            $reference = $this->branchStore->put($runId, $branchKey, $sealed);

            $external[$branchKey] = [
                'reference' => $reference,
                // Hash of the SEALED text: verifies exactly what the store
                // holds (the plaintext hash lives inside the sealed JSON).
                'hash' => hash('sha256', $sealed),
            ];

            $offloaded[] = $branchKey;
            unset($branchStates[$branchKey]);
        }

        if ($offloaded === []) {
            return ['envelope' => $envelope, 'offloaded' => []];
        }

        return [
            'envelope' => $envelope->withBranches($branchStates, $pointers, $targets, $mergeInto, $namespaced)->withExternalizedBranches($external, $offloaded),
            'offloaded' => $offloaded,
        ];
    }

    /**
     * Materialize offloaded branch states back into the envelope before
     * branch continuation: fetches each reference (integrity-verified by
     * the store), re-verifies the sealed-text hash, unseals via the
     * content-mode policy, and restores the inline branch state.
     */
    private function materializeBranches(AiWorkflowRun $run, WorkflowEnvelope $envelope): WorkflowEnvelope
    {
        if (($envelope->branchExternal ?? []) === [] || $this->branchStore === null) {
            return $envelope;
        }

        $branchStates = (array) ($envelope->branches ?? []);

        foreach ($envelope->branchExternal ?? [] as $branchKey => $external) {
            $sealed = $this->branchStore->get((string) $external['reference']);

            if (! hash_equals((string) $external['hash'], hash('sha256', $sealed))) {
                throw new RuntimeException(sprintf(
                    'Branch state [%s] changed since it was stored (hash mismatch); refusing to continue.',
                    $branchKey,
                ));
            }

            $plaintext = $this->statePolicy->reveal($sealed, $run->user_id ?? 0);

            if ($plaintext === '') {
                throw new RuntimeException(sprintf('Branch state [%s] is unreadable (shredded or foreign user).', $branchKey));
            }

            $branchStates[$branchKey] = WorkflowEnvelope::fromJson($plaintext)->state;
        }

        return new WorkflowEnvelope(
            $envelope->schema,
            $envelope->state,
            $envelope->stepIndex,
            $envelope->wait,
            $envelope->nodeKey,
            $branchStates,
            $envelope->branchPointers,
            $envelope->branchTargets,
            $envelope->branchMergeInto,
            $envelope->branchNamespaced,
            $envelope->forkPauseNode,
            $envelope->forkPauseBranch,
            $envelope->forkPauseWait,
            $envelope->branchExternal,
        );
    }

    /**
     * Completion cleanup: delete every offloaded branch state of a
     * terminal run (its evidence lives in the joined state / event log).
     */
    private function cleanupBranchStates(AiWorkflowRun $run): void
    {
        if ($this->branchStore === null) {
            return;
        }

        try {
            $envelope = $this->envelopeOf($run);
        } catch (Throwable) {
            return; // Unreadable state: leave orphans for the GC command.
        }

        foreach ($envelope->branchExternal ?? [] as $branchKey => $external) {
            $this->branchStore->delete((string) $external['reference']);
        }
    }

    /**
     * Round-robin parallel branches with atomic per-step checkpoints:
     * branch states live in the envelope metadata (branches key), so the
     * single run row stays the only source of truth and the crash
     * discipline holds — a throwing branch step marks the run error via
     * the standard path (the drive loop's catch) without touching the
     * last committed checkpoint. On join, mergeInto folds branch states
     * into the main state and the pointer advances past the fork node.
     *
     * @param  array<string, WorkflowNode>  $nodes
     * @param  list<string>  $plan
     */
    private function runBranches(AiWorkflowRun $run, WorkflowEnvelope $envelope, Branch $branch, array $nodes, array $plan): WorkflowEnvelope
    {

        // Validate branch targets exist and fingerprint covers them.
        foreach ($branch->branches as $branchKey => $targets) {
            foreach ($targets as $target) {
                if (! isset($nodes[$target])) {
                    throw new InvalidArgumentException(sprintf('Branch [%s] targets unknown node [%s].', $branchKey, $target));
                }
            }
        }

        $branchStates = [];
        $pointers = [];

        foreach ($branch->branches as $branchKey => $targets) {
            $branchStates[$branchKey] = $envelope->state;
            $pointers[$branchKey] = 0;
        }

        // Round-robin drive: one step per branch per pass, committing the
        // combined envelope after each step (atomic checkpoint per step).
        $combined = null;

        while (true) {
            $advanced = false;

            foreach ($branch->branches as $branchKey => $targets) {
                $pointer = $pointers[$branchKey];

                if ($pointer >= count($targets)) {
                    continue; // Branch done.
                }

                $nodeKey = (string) $targets[$pointer];
                $node = $nodes[$nodeKey];

                $context = new WorkflowContext(
                    $run->id,
                    $run->definition_key,
                    $branchStates[$branchKey],
                    $run->user_id,
                    $run->tenant_id,
                );

                $outcome = $this->executeWithRetries($node, $context, $nodeKey);

                if ($outcome instanceof Fail) {
                    DB::transaction(function () use ($run, $nodeKey, $outcome): void {
                        $run->status = AiWorkflowRun::STATUS_ERROR;
                        $run->error_message = $outcome->message;
                        $run->save();

                        $this->logEvent($run->refresh(), 'error', $nodeKey, $outcome->message);
                    });

                    return $envelope;
                }

                if ($outcome instanceof WaitFor) {
                    // A branch wait pauses the whole fan-out: the family's
                    // other branches keep their committed states/pointers in
                    // the envelope, and resume() applies the payload at the
                    // branch-scoped wait key, re-driving only the unfinished
                    // branches until the join completes.
                    // The resume key is NODE-keyed (node keys are unique
                    // within a definition) and matches the run's wait_key,
                    // so the waiting node reads its payload at the same key.
                    $waitPayload = [
                        'resume_key' => 'branch.'.$nodeKey.'.'.$outcome->resumeKey,
                        'prompt' => $outcome->prompt,
                        'options' => $outcome->options,
                        'wake_at' => $outcome->wakeAt?->format(DATE_ATOM),
                        'wake_payload' => $outcome->wakePayload,
                        'ttl_seconds' => $outcome->ttlSeconds,
                    ];

                    $combined = $combined ?: new WorkflowEnvelope(
                        $envelope->schema, $envelope->state, $envelope->stepIndex, null, $envelope->nodeKey,
                    );
                    $combined = $combined->withBranches($branchStates, $pointers, $branch->branches, $branch->mergeInto, $branch->namespaced);
                    $combined = $combined->withForkPause(
                        $nodeKey,
                        $branchKey,
                        $waitPayload,
                    );

                    DB::transaction(function () use ($run, $combined, $outcome): void {
                        $run->status = AiWorkflowRun::STATUS_PAUSED;
                        $run->wait_key = 'branch.'.$outcome->nodeKey.'.'.$outcome->resumeKey;
                        $run->wait_prompt = $outcome->prompt;
                        $run->metadata = array_merge((array) $run->metadata, [
                            'wait_options' => $outcome->options,
                            'wait_wake_at' => $outcome->wakeAt?->format(DATE_ATOM),
                            'wait_wake_payload' => $outcome->wakePayload,
                            'wait_expires_at' => $outcome->ttlSeconds !== null
                                ? now()->addSeconds($outcome->ttlSeconds)->toIso8601String()
                                : null,
                        ]);
                        // The envelope MUST be persisted here: the stored fork
                        // pause (branch pointers + states) is what resume()
                        // continues the fan-out from.
                        $run->state = $this->statePolicy->apply(
                            $combined->toJson(),
                            $run->user_id ?? 0,
                            $this->statePolicy->resolveMode(null),
                        );
                        $run->save();

                        $this->logEvent($run->refresh(), 'paused', $outcome->nodeKey, sprintf('Branch wait [%s].', $outcome->resumeKey));
                    });

                    return $combined;
                }

                if ($outcome instanceof Delegate) {
                    $reply = $this->delegateToAgent($run, $outcome);
                    $branchStates[$branchKey] = array_merge($branchStates[$branchKey], [$outcome->storeAs => $reply]);
                    $pointers[$branchKey]++;
                    $advanced = true;
                } elseif ($outcome instanceof StateChange) {
                    $branchStates[$branchKey] = array_merge($branchStates[$branchKey], $outcome->changes);
                    $pointers[$branchKey]++;
                    $advanced = true;
                }

                // Commit the combined envelope atomically after each step.
                // Externalization runs BEFORE the commit: oversized branch
                // states leave the envelope (shrinking it) inside the same
                // transaction, so the checkpoint never carries a huge row.
                $committed = (new WorkflowEnvelope(
                    $envelope->schema,
                    $envelope->state,
                    $envelope->stepIndex,
                    null,
                    $envelope->nodeKey,
                ))->withBranches($branchStates, $pointers, $branch->branches, $branch->mergeInto, $branch->namespaced);
                $externalized = $this->externalizeIfNeeded($committed, $branchStates, $pointers, $branch->branches, $branch->mergeInto, $branch->namespaced, $run->id, $run->user_id, $run->tenant_id);
                $combined = $externalized['envelope'];
                $this->commitEnvelope($run, $combined, 'step_completed', sprintf('Branch [%s] step [%s].', $branchKey, $nodeKey));
            }

            if (! $advanced) {
                break; // All branches done: join.
            }
        }

        // Join: fold branch states into the main state. The base is the
        // LATEST committed envelope ($combined carries the accumulated
        // externalizations), not the pre-fork envelope.
        $latest = $combined ?? $envelope;
        $joined = $latest->state;

        foreach ($branch->branches as $branchKey => $targets) {
            foreach ($branch->mergeInto as $mergeKey) {
                $joinedKey = $branch->namespaced ? $branchKey.'.'.$mergeKey : $mergeKey;
                $joined[$joinedKey] = $branchStates[$branchKey][$mergeKey] ?? null;
            }
        }

        $joined['joined.branches'] = array_keys($branch->branches);

        // The join clears inline branch states but PRESERVES the external
        // references: completion cleanup needs them to delete the stored
        // payloads (the GC command covers whatever survives here).
        $joinedEnvelope = new WorkflowEnvelope(
            $latest->schema,
            $joined,
            $latest->stepIndex + 1,
            null,
            $latest->nodeKey,
            [],
            null,
            $latest->branchTargets,
            $latest->branchMergeInto,
            $latest->branchNamespaced,
            $latest->forkPauseNode,
            $latest->forkPauseBranch,
            $latest->forkPauseWait,
            $latest->branchExternal,
        );

        return $joinedEnvelope;
    }

    /**
     * Re-drive unfinished branches from an envelope that carries the
     * fork/join state (used after a branch-wait resume): runs the same
     * round-robin with atomic per-step checkpoints, then folds the join
     * and hands control back to the drive loop, which continues from
     * stepIndex+1 (the fork node's plan position).
     *
     * @param  array<string, WorkflowNode>  $nodes
     * @param  list<string>  $plan
     */
    private function driveBranchesFromEnvelope(AiWorkflowRun $run, array $nodes, array $plan, WorkflowEnvelope $envelope): AiWorkflowRun
    {
        // Offloaded branch states materialize here: branch continuation
        // always sees plain inline states, whatever the envelope stored.
        $envelope = $this->materializeBranches($run, $envelope);

        $branch = new Branch(
            branches: (array) ($envelope->branchTargets ?? []),
            mergeInto: (array) ($envelope->branchMergeInto ?? []),
            namespaced: (bool) ($envelope->branchNamespaced ?? true),
        );

        // Round-robin the unfinished branches starting from their pointers.
        $branchStates = (array) ($envelope->branches ?? []);
        $pointers = (array) ($envelope->branchPointers ?? []);

        while (true) {
            $advanced = false;

            foreach ($branch->branches as $branchKey => $targets) {
                $pointer = (int) ($pointers[$branchKey] ?? 0);

                if ($pointer >= count($targets)) {
                    continue;
                }

                $nodeKey = (string) $targets[$pointer];
                $node = $nodes[$nodeKey] ?? throw new InvalidArgumentException(
                    sprintf('Run [%s] drift: branch node [%s] is not in the active definition.', $run->id, $nodeKey),
                );

                $context = new WorkflowContext(
                    $run->id,
                    $run->definition_key,
                    $branchStates[$branchKey] ?? [],
                    $run->user_id,
                    $run->tenant_id,
                );

                $outcome = $this->executeWithRetries($node, $context, $nodeKey);

                if ($outcome instanceof Fail) {
                    DB::transaction(function () use ($run, $nodeKey, $outcome): void {
                        $run->status = AiWorkflowRun::STATUS_ERROR;
                        $run->error_message = $outcome->message;
                        $run->save();

                        $this->logEvent($run->refresh(), 'error', $nodeKey, $outcome->message);
                    });

                    return $run->refresh();
                }

                if ($outcome instanceof WaitFor) {
                    // Another branch wait: re-pause with the (possibly new)
                    // wait descriptor on top of the current branch states.
                    $combined = (new WorkflowEnvelope(
                        $envelope->schema, $envelope->state, $envelope->stepIndex, null, $envelope->nodeKey,
                    ))->withBranches($branchStates, $pointers, $branch->branches, $branch->mergeInto, $branch->namespaced);
                    $combined = $combined->withForkPause($nodeKey, $branchKey, [
                        'resume_key' => 'branch.'.$nodeKey.'.'.$outcome->resumeKey,
                        'prompt' => $outcome->prompt,
                        'options' => $outcome->options,
                        'wake_at' => $outcome->wakeAt?->format(DATE_ATOM),
                        'wake_payload' => $outcome->wakePayload,
                        'ttl_seconds' => $outcome->ttlSeconds,
                    ]);

                    DB::transaction(function () use ($run, $outcome): void {
                        $run->status = AiWorkflowRun::STATUS_PAUSED;
                        $run->wait_key = 'branch.'.$outcome->nodeKey.'.'.$outcome->resumeKey;
                        $run->wait_prompt = $outcome->prompt;
                        $run->metadata = array_merge((array) $run->metadata, [
                            'wait_options' => $outcome->options,
                            'wait_wake_at' => $outcome->wakeAt?->format(DATE_ATOM),
                            'wait_wake_payload' => $outcome->wakePayload,
                            'wait_expires_at' => $outcome->ttlSeconds !== null
                                ? now()->addSeconds($outcome->ttlSeconds)->toIso8601String()
                                : null,
                        ]);
                        $run->save();

                        $this->logEvent($run->refresh(), 'paused', $outcome->nodeKey, sprintf('Branch wait [%s].', $outcome->resumeKey));
                    });

                    return $run->refresh();
                }

                if ($outcome instanceof Delegate) {
                    assert($this->agents !== null);
                    $reply = $this->delegateToAgent($run, $outcome);
                    $branchStates[$branchKey] = array_merge($branchStates[$branchKey] ?? [], [$outcome->storeAs => $reply]);
                    $pointers[$branchKey] = $pointer + 1;
                    $advanced = true;
                } elseif ($outcome instanceof StateChange) {
                    $branchStates[$branchKey] = array_merge($branchStates[$branchKey] ?? [], $outcome->changes);
                    $pointers[$branchKey] = $pointer + 1;
                    $advanced = true;
                }

                $committed = (new WorkflowEnvelope(
                    $envelope->schema, $envelope->state, $envelope->stepIndex, null, $envelope->nodeKey,
                ))->withBranches($branchStates, $pointers, $branch->branches, $branch->mergeInto, $branch->namespaced);
                $externalized = $this->externalizeIfNeeded($committed, $branchStates, $pointers, $branch->branches, $branch->mergeInto, $branch->namespaced, $run->id, $run->user_id, $run->tenant_id);
                $combined = $externalized['envelope'];
                $this->commitEnvelope($run, $combined, 'step_completed', sprintf('Branch [%s] step [%s] (resume).', $branchKey, $nodeKey));
            }

            if (! $advanced) {
                break; // All branches done: join.
            }
        }

        // Join: fold branch states into the main state and advance the plan.
        $joined = $envelope->state;

        foreach ($branch->branches as $branchKey => $targets) {
            foreach ($branch->mergeInto as $mergeKey) {
                $joinedKey = $branch->namespaced ? $branchKey.'.'.$mergeKey : $mergeKey;
                $joined[$joinedKey] = $branchStates[$branchKey][$mergeKey] ?? null;
            }
        }

        $joined['joined.branches'] = array_keys($branch->branches);

        // Preserve external references through the join (completion cleanup
        // needs them; the GC command covers what survives here).
        $joinedEnvelope = new WorkflowEnvelope(
            $envelope->schema,
            $joined,
            $envelope->stepIndex + 1,
            null,
            $envelope->nodeKey,
            [],
            null,
            $envelope->branchTargets,
            $envelope->branchMergeInto,
            $envelope->branchNamespaced,
            $envelope->forkPauseNode,
            $envelope->forkPauseBranch,
            $envelope->forkPauseWait,
            $envelope->branchExternal,
        );

        $this->commitEnvelope($run, $joinedEnvelope, 'step_completed', 'Branch family joined (resume).');

        return $this->drive($run->refresh(), $nodes, $plan);
    }

    /**
     * One transaction: checkpoint (envelope + pointer) + event.
     */
    private function commitEnvelope(AiWorkflowRun $run, WorkflowEnvelope $envelope, string $eventType, ?string $message): void
    {
        DB::transaction(function () use ($run, $envelope, $eventType, $message): void {
            $serialized = $envelope->toJson();

            $run->node_key = $envelope->nodeKey ?? $run->node_key;
            $run->step_index = $envelope->stepIndex;
            $run->state = $this->statePolicy->apply(
                $serialized,
                $run->user_id ?? 0,
                $this->statePolicy->resolveMode(null),
            );

            if ($envelope->wait !== null) {
                $run->wait_key = $envelope->wait['resume_key'];
                $run->wait_prompt = $envelope->wait['prompt'];
            } else {
                $run->wait_key = null;
                $run->wait_prompt = null;
            }

            $run->save();

            $this->logEvent($run->refresh(), $eventType, $envelope->nodeKey, $message);
        });
    }

    /**
     * Agent delegation through AiAgentManager: privacy gate, firewall and
     * execution recording apply unchanged; the reply becomes state. The
     * recorded run is flagged with the workflow coordinates.
     */
    private function delegateToAgent(AiWorkflowRun $run, Delegate $delegate): string
    {
        assert($this->agents !== null);

        $result = $this->agents->run(
            agentKey: $delegate->agentKey,
            context: new AiExecutionContextData(
                userId: $run->user_id ?? 0,
                tenantId: $run->tenant_id,
            ),
            userMessage: $delegate->message,
        );

        // Flag the delegated run as workflow traffic (audit/spend).
        $aiRun = AiRun::query()->find($result->runId);

        if ($aiRun !== null) {
            $aiRun->metadata = array_merge((array) $aiRun->metadata, [
                'workflow.definition' => $run->definition_key,
                'workflow.run_id' => $run->id,
                'workflow.node' => $delegate->nodeKey ?? '',
            ]);
            $aiRun->save();
        }

        return $result->reply;
    }

    /**
     * The persisted envelope, content-mode reversed for the run owner.
     */
    private function envelopeOf(AiWorkflowRun $run): WorkflowEnvelope
    {
        $json = $this->statePolicy->reveal($run->state, $run->user_id ?? 0);

        return WorkflowEnvelope::fromJson($json !== '' ? $json : (new WorkflowEnvelope(WorkflowEnvelope::SCHEMA, [], 0))->toJson());
    }

    /**
     * Nodes of the plan a crashed/paused run belongs to.
     *
     * @return array<string, WorkflowNode>
     */
    private function nodesOf(WorkflowDefinition $definition): array
    {
        $nodes = [];

        foreach ($definition->nodes() as $node) {
            $nodes[$node->key()] = $node;
        }

        return $nodes;
    }

    private function logEvent(AiWorkflowRun $run, string $type, ?string $nodeKey, ?string $message): void
    {
        AiWorkflowEvent::create([
            'ai_workflow_run_id' => $run->id,
            'type' => $type,
            'node_key' => $nodeKey,
            'state_hash' => hash('sha256', (string) $run->state),
            'message' => $message === null ? null : mb_substr($message, 0, 500),
        ]);
    }

    /**
     * The content hash of a node plan (definition drift refusal).
     *
     * @param  list<string>  $plan
     */
    public static function planHash(array $plan): string
    {
        return hash('sha256', implode('|', $plan));
    }
}
