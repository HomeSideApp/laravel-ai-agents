<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Workflow\Contracts;

/**
 * A definition with parallel branches: declares the linear execution
 * plan explicitly. Branch nodes (referenced by Branch outcomes) live in
 * nodes() but stay out of plan().
 */
interface WorkflowPlannedDefinition extends WorkflowDefinition
{
    /**
     * The ordered linear plan (fork/join nodes included; branch-only
     * nodes excluded).
     *
     * @return list<string>
     */
    public function plan(): array;
}
