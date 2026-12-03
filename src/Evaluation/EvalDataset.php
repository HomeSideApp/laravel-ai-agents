<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Evaluation;

use Countable;
use InvalidArgumentException;

/**
 * A named, ordered set of evaluation cases.
 *
 * Order is preserved: reports and failures reference positions, so hosts
 * can diff runs of different dataset revisions case by case.
 */
final readonly class EvalDataset implements Countable
{
    /**
     * @param  list<EvalCase>  $cases
     */
    public function __construct(
        public string $key,
        public array $cases,
    ) {
        if ($key === '') {
            throw new InvalidArgumentException('Dataset key must not be empty.');
        }

        if ($cases === []) {
            throw new InvalidArgumentException('Dataset must contain at least one case.');
        }
    }

    public function count(): int
    {
        return count($this->cases);
    }
}
