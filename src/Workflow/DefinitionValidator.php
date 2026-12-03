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
