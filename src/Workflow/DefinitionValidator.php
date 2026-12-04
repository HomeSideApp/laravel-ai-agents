<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Workflow;

use HomeSide\AiAgents\Workflow\Contracts\WorkflowNode;
use InvalidArgumentException;

/**
 * Definition-time strictness.
 *
 * Validates a node list before any run exists: unique non-empty keys,
 * declared state consumption, outcome shape. Failure modes are
 * construction/validation errors — never runtime surprises halfway
 * through a run.
 */
final class DefinitionValidator
{
    /**
     * The content fingerprint of the definition: one line per node with
     * key, class and declared requirements. Two definitions that differ
     * in ANY node have different fingerprints (drift refusal).
     *
     * @param  list<WorkflowNode>  $nodes
     * @return list<string> Fingerprint lines, execution order.
     */
    /**
     * @param  list<WorkflowNode>  $nodes
     * @param  list<string>|null  $plan
     * @return list<string>
     */
    public function fingerprint(array $nodes, int $version = 1, ?array $plan = null): array
    {
        $lines = [':version:'.$version];

        $byKey = [];
        foreach ($nodes as $node) {
            $byKey[$node->key()] = $node;
        }

        // Every node participates, keyed (not positioned) — the plan may
        // exclude branch-only nodes, so index alignment is meaningless.
        foreach ($byKey as $key => $node) {
            $lines[] = $key.':'.get_class($node).':'.implode(',', $node->requires());
        }

        // The plan participates: same nodes, different order (or an
        // explicit plan) is a different definition.
        $lines[] = ':plan:'.implode(',', $plan ?? $this->validate($nodes));

        return $lines;
    }

    /**
     * Validate the full node set and produce the linear plan. A planned
     * definition (parallel branches) supplies its plan; every plan key
     * must exist in the node set and branch keys referenced by Branch
     * outcomes must too — missing keys are definition-time errors.
     *
     * @param  list<WorkflowNode>  $nodes
     * @return list<string> Ordered unique node keys (the execution plan).
     */
    /**
     * @param  list<WorkflowNode>  $nodes
     * @param  list<string>|null  $plan
     * @return list<string>
     */
    public function validatePlan(array $nodes, ?array $plan = null): array
    {
        $keys = $this->validate($nodes);
        $plan ??= $keys;

        $byKey = [];
        foreach ($nodes as $node) {
            $byKey[$node->key()] = $node;
        }

        foreach ($plan as $key) {
            if (! isset($byKey[$key])) {
                throw new InvalidArgumentException(sprintf('Plan references unknown node [%s].', $key));
            }
        }

        // Branch targets must exist and stay out of the linear plan.
        foreach ($plan as $key) {
            $outcome = null;

            try {
                $node = $byKey[$key];
                $outcome = $node->execute(new WorkflowContext('', '', [], null, null));
            } catch (\Throwable) {
                continue; // Probing nodes may need state; only Branch shapes matter when reachable.
            }

            if ($outcome instanceof Branch) {
                foreach ($outcome->branches as $branchKey => $targets) {
                    foreach ($targets as $target) {
                        if (! isset($byKey[$target])) {
                            throw new InvalidArgumentException(
                                sprintf('Branch [%s] references unknown node [%s].', $branchKey, $target),
                            );
                        }

                        if (in_array($target, $plan, true)) {
                            throw new InvalidArgumentException(
                                sprintf('Branch node [%s] must not appear in the linear plan.', $target),
                            );
                        }
                    }
                }
            }
        }

        return array_values($plan);
    }

    /**
     * @param  list<WorkflowNode>  $nodes
     * @return list<string> Ordered unique node keys (the execution plan).
     */
    public function validate(array $nodes): array
    {
        if ($nodes === []) {
            throw new InvalidArgumentException('A workflow definition must declare at least one node.');
        }

        $keys = [];

        foreach ($nodes as $index => $node) {
            if (! $node instanceof WorkflowNode) {
                throw new InvalidArgumentException(sprintf('Node #%d does not implement WorkflowNode.', $index));
            }

            $key = $node->key();

            if (trim($key) === '') {
                throw new InvalidArgumentException(sprintf('Node #%d declares an empty key.', $index));
            }

            if (in_array($key, $keys, true)) {
                throw new InvalidArgumentException(sprintf('Duplicate node key [%s].', $key));
            }

            foreach ($node->requires() as $requirement) {
                if (! is_string($requirement) || trim($requirement) === '') {
                    throw new InvalidArgumentException(sprintf('Node [%s] declares an invalid state requirement.', $key));
                }
            }

            $keys[] = $key;
        }

        return $keys;
    }
}
