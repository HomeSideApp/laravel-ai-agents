<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Workflow;

use InvalidArgumentException;

/**
 * Pause the run: waits for a human/external resume payload (HITL, input,
 * timer-like resumes through the queued job).
 *
 * Scheduled waits: `$wakeAt` re-drives the run automatically once the
 * moment arrives (resume-due loop). Expiry: `ttlSeconds` caps how long
 * the wait may stay unanswered — the expire pass marks the run error
 * with a洁净 message instead of letting stale waits sit forever.
 * Combined with the proposal option a wait stays answerable until its
 * TTL, whichever comes first.
 */
final class WaitFor extends StepOutcome
{
    /**
     * @param  array<string, mixed>  $options
     */
    public function __construct(
        public readonly string $resumeKey,
        public readonly string $prompt,
        public readonly array $options = [],
        public readonly ?\DateTimeInterface $wakeAt = null,
        public readonly mixed $wakePayload = null,
        public readonly ?int $ttlSeconds = null,
    ) {
        if ($this->wakeAt !== null && $this->wakeAt <= new \DateTimeImmutable('now')) {
            throw new InvalidArgumentException(sprintf(
                'WaitFor [%s]: wakeAt must be in the future (got %s).',
                $this->resumeKey,
                $this->wakeAt->format(DATE_ATOM),
            ));
        }

        if ($this->ttlSeconds !== null && $this->ttlSeconds < 1) {
            throw new InvalidArgumentException(sprintf(
                'WaitFor [%s]: ttlSeconds must be positive.',
                $this->resumeKey,
            ));
        }
    }

    /**
     * Whether this wait re-drives itself when the moment arrives.
     */
    public function isScheduled(): bool
    {
        return $this->wakeAt !== null;
    }
}
