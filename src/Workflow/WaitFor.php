<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Workflow;

use InvalidArgumentException;

/**
 * Pause the run: waits for a human/external resume payload (HITL, input,
 * timer-like resumes through the queued job).
 *
 * Scheduled waits: give `$wakeAt` a future timestamp and the run becomes
 * a TIME WAIT — nothing external needs to answer; the host's scheduler
 * dispatching `ai-agents:workflow:resume-due` (a thin loop over
 * ResumeWorkflowRunJob) re-drives the run once the moment arrives,
 * carrying the `$wakePayload` as the resume payload at the wait key.
 * Combined with the proposal option a wait stays manual until its
 * deadline, whichever happens first.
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
    ) {
        if ($this->wakeAt !== null && $this->wakeAt <= new \DateTimeImmutable('now')) {
            throw new InvalidArgumentException(sprintf(
                'WaitFor [%s]: wakeAt must be in the future (got %s).',
                $this->resumeKey,
                $this->wakeAt->format(DATE_ATOM),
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
