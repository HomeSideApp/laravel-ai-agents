<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Workflow;

/**
 * Await a SIGNAL from another run (or any external producer): pauses the
 * run until the payload arrives, landing at the SIGNAL KEY itself
 * (state['signal.<namespace>.<name>']) — the same convention as branch
 * waits reading their branch-scoped key, so the node reads the payload at
 * a key it computed itself.
 *
 * The run owner's scope guards delivery: a signal can only arrive for
 * runs of the same user (and tenant, when tenancy applies).
 */
final class AwaitSignal extends StepOutcome
{
    public function __construct(
        public readonly string $namespace,
        public readonly string $name,
    ) {}

    /**
     * The signal key both the waiter and the sender use.
     */
    public function key(): string
    {
        return 'signal.'.$this->namespace.'.'.$this->name;
    }
}
