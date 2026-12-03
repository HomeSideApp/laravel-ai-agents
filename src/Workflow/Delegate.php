<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Workflow;

/**
 * Delegate an agent execution through AiAgentManager (privacy, firewall
 * and recording inherited); the reply is stored as the given state key.
 */
final class Delegate extends StepOutcome
{
    public function __construct(
        public readonly string $agentKey,
        public readonly string $message,
        public readonly string $storeAs,
    ) {}
}
