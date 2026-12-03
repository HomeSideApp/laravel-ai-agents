<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Workflow;

/**
 * Pause the run: waits for a human/external resume payload (HITL, input,
 * timer-like resumes through the queued job).
 */
final class WaitFor extends StepOutcome
{
    /**
     * @param  array<string, mixed>  $options  Display/bridge options
     *                                         (e.g. approval bridge flag).
     */
    public function __construct(
        public readonly string $resumeKey,
        public readonly string $prompt,
        public readonly array $options = [],
    ) {}
}
