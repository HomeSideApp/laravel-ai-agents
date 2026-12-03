<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Workflow;

/**
 * Structured failure: the run errors with the message (retry semantics
 * are per-node attempt counting, never a wildcard catch-all).
 */
final class Fail extends StepOutcome
{
    public function __construct(
        public readonly string $message,
    ) {}
}
