<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Workflow;

/**
 * Typed outcomes a step may produce.
 *
 * Sealed by construction: literal class names only match the four member
 * classes defined in this feature; unknown callers get a definition-time
 * validation error instead of runtime surprises.
 */
abstract class StepOutcome
{
    /**
     * The node key that produced this outcome (set by the engine).
     */
    public ?string $nodeKey = null;

    /**
     * Tag the outcome with its producing node.
     */
    public function for(string $nodeKey): static
    {
        $this->nodeKey = $nodeKey;

        return $this;
    }
}
