<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Workflow\Contracts;

/**
 * Host-defined workflow: an ordered set of typed nodes.
 *
 * Definitions are code, never stored: runs persist definition_key plus a
 * content hash, so drift between the code a run started with and the code
 * that resumes it is detectable and refused.
 *
 * Plans with parallel branches: implement WorkflowPlannedDefinition to
 * give the execution plan explicitly. The plan lists the LINEAR nodes;
 * nodes that only run inside Branch fan-outs stay out of the plan (the
 * validator still checks they exist and fingerprints them).
 */
interface WorkflowDefinition
{
    /**
     * Stable identity, e.g. 'contracts.pipeline'.
     */
    public function key(): string;

    /**
     * Semantic version of the definition: increment it whenever the
     * BEHAVIOUR of any node changed (its code), even when the structure
     * did not. The version participates in the run's definition hash, so
     * resuming an in-flight run against changed node code is refused.
     */
    public function version(): int;

    /**
     * Every node this definition can execute: linear plan nodes AND
     * branch-only nodes.
     *
     * @return list<WorkflowNode>
     */
    public function nodes(): array;
}
