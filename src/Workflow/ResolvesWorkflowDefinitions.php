<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Workflow;

use HomeSide\AiAgents\Workflow\Contracts\WorkflowDefinition;

/**
 * Host-side registry the approval bridge (and any deferred resume)
 * resolves definitions through: a run only stores its key + hash, so the
 * live definition must come from somewhere trustworthy at resume time.
 */
interface ResolvesWorkflowDefinitions
{
    /**
     * Resolve the current definition for a key (the engine's drift
     * refusal applies against the run's hash regardless).
     */
    public function resolve(string $definitionKey, int $version): WorkflowDefinition;
}
