<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Evaluation;

use Countable;
use HomeSide\AiAgents\Evaluation\Contracts\Assertion;
use HomeSide\AiAgents\Execution\AiExecutionResultData;

/**
 * The ordered assertion set applied to every resolved case.
 *
 * Order matters only for reporting: all assertions always run, because a
 * single result can fail several independent expectations.
 */
final readonly class AssertionSet implements Countable
{
    /**
     * @param  list<Assertion>  $assertions
     */
    public function __construct(
        public array $assertions,
    ) {}

    /**
     * @return list<AssertionResult> Every assertion evaluated against one case.
     */
    public function evaluate(EvalCase $case, AiExecutionResultData $result): array
    {
        $results = [];

        foreach ($this->assertions as $assertion) {
            $results[] = $assertion->evaluate($case, $result);
        }

        return $results;
    }

    public function count(): int
    {
        return count($this->assertions);
    }
}
