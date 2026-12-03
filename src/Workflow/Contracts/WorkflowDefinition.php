<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Workflow\Contracts;

/**
 * Host-defined workflow: an ordered set of typed nodes.
 *
 * Definitions are code, never stored: runs persist definition_key plus a
 * content hash, so drift between the code a run started with and the code
 * that resumes it is detectable and refused.
 */
interface WorkflowDefinition
{
    /**
     * Stable identity, e.g. 'contracts.pipeline'.
     */
    public function key(): string;

    /**
     * Ordered nodes (sequential execution day one).
     *
     * @return list<WorkflowNode>
     */
    public function nodes(): array;
}
