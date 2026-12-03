<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Workflow;

/**
 * Read-only view the engine hands to a node's execute().
 *
 * Nodes are pure against external mutation except through the helpers
 * collected here: no hidden DB access, no hidden config reads — that is
 * what makes checkpoint/replay honest.
 */
final class WorkflowContext
{
    public function __construct(
        public readonly string $runId,
        public readonly string $definitionKey,
        /** @var array<string, mixed> */
        public readonly array $state,
        public readonly int|string|null $userId,
        public readonly int|string|null $tenantId,
    ) {}

    /**
     * Typed read of a state key (required keys are validated at
     * definition time; reads are still defensive).
     */
    public function get(string $key): mixed
    {
        return $this->state[$key] ?? null;
    }
}
