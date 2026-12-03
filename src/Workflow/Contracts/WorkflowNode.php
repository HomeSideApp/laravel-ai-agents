<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Workflow\Contracts;

use HomeSide\AiAgents\Workflow\StepOutcome;
use HomeSide\AiAgents\Workflow\WorkflowContext;

/**
 * One typed step of a workflow definition.
 *
 * Node keys are stable and unique per definition; state consumption is
 * declared so the definition validator can reject undeclared touches
 * before a run ever starts. Nodes MUST be idempotent or reversible: a
 * crash before commit re-executes them.
 */
interface WorkflowNode
{
    /**
     * Stable, unique-in-definition container key.
     */
    public function key(): string;

    /**
     * Declared state keys the node requires to execute (validated at
     * definition time and enforced by the engine).
     *
     * @return list<string>
     */
    public function requires(): array;

    public function execute(WorkflowContext $context): StepOutcome;
}
