<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Workflow;

/**
 * Normal advance: merge the payload into the run state and continue.
 */
final class StateChange extends StepOutcome
{
    /**
     * @param  array<string, mixed>  $changes  Declared state key => value.
     */
    public function __construct(
        public readonly array $changes = [],
    ) {}
}
