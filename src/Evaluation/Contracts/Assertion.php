<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Evaluation\Contracts;

use HomeSide\AiAgents\Evaluation\AssertionResult;
use HomeSide\AiAgents\Evaluation\EvalCase;
use HomeSide\AiAgents\Execution\AiExecutionResultData;

/**
 * One quality check over a resolved case.
 *
 * Assertions are pure logic over hydrated values: they never call
 * providers or resolve configuration, so they are trivially testable and
 * never ambiguous about their inputs.
 */
interface Assertion
{
    public function id(): string;

    public function evaluate(EvalCase $case, AiExecutionResultData $result): AssertionResult;
}
