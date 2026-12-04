<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Workflow\Contracts;

/**
 * Opt-in retry policy a node may declare: on a thrown exception the
 * engine retries execute() up to maxAttempts() total attempts with
 * exponential backoff between sleeps (in-process; the queue job's own
 * backoff keeps covering process-level crashes).
 *
 * Without this interface a node gets a single attempt (the day-one
 * behaviour); a Fail OUTCOME never retries — only thrown exceptions do,
 * because Fail is a deliberate structured termination.
 */
interface HasRetryPolicy
{
    /**
     * Total attempts including the first one (>= 1; 1 means no retries).
     */
    public function maxAttempts(): int;

    /**
     * Base backoff in SECONDS: attempt n sleeps base * 2^(n-2) before
     * retrying (attempt 2 sleeps base, attempt 3 sleeps 2x base, ...).
     */
    public function backoffSeconds(): int;
}
