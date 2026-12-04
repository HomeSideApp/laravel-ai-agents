<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Workflow;

/**
 * Fan-out: run the listed node keys in PARALLEL sub-branches and wait
 * for all of them (join barrier) before advancing.
 *
 * Each branch is an ordered key list from the SAME definition's node
 * set; the engine drives them round-robin with atomic per-step
 * checkpoints into branch-scoped envelopes (metadata.branches), all
 * persisted inside the single run row — same transaction, same event,
 * same crash discipline: a branch step that throws marks the run error
 * without touching the last committed checkpoint.
 *
 * On join, `mergeInto` receives the branch results (state keys written
 * by each branch, namespaced under the branch key) and folds them into
 * the main state; a `joinKey` boolean marks completion.
 */
final class Branch extends StepOutcome
{
    /**
     * @param  array<string, list<string>>  $branches  Branch key => ordered node keys.
     * @param  list<string>  $mergeInto  State keys to copy from each branch's
     *                                   final state into the joined state
     *                                   (read as `<branch>.<key>` when
     *                                   namespaced, plain last-wins without).
     */
    public function __construct(
        public readonly array $branches,
        public readonly array $mergeInto = [],
        public readonly bool $namespaced = true,
    ) {}
}
