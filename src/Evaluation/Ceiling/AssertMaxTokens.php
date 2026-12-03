<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Evaluation\Ceiling;

use HomeSide\AiAgents\Evaluation\AssertionResult;
use HomeSide\AiAgents\Evaluation\Contracts\Assertion;
use HomeSide\AiAgents\Evaluation\EvalCase;
use HomeSide\AiAgents\Execution\AiExecutionResultData;

/**
 * Token-ceiling check: catches runaway reasoning and bloated replies.
 *
 * Ceilings apply only to usage the provider reported (null usage never
 * fails the case — absence of telemetry is not a runaway).
 */
final readonly class AssertMaxTokens implements Assertion
{
    public const ID = 'assert_max_tokens';

    public function __construct(
        public ?int $totalTokens = null,
        public ?int $inputTokens = null,
        public ?int $outputTokens = null,
    ) {}

    public function id(): string
    {
        return self::ID;
    }

    public function evaluate(EvalCase $case, AiExecutionResultData $result): AssertionResult
    {
        if ($this->totalTokens === null && $this->inputTokens === null && $this->outputTokens === null) {
            return AssertionResult::fail(self::ID, 'No token ceilings configured.');
        }

        $problems = [];

        if ($this->totalTokens !== null && $result->usage->totalTokens !== null && $result->usage->totalTokens > $this->totalTokens) {
            $problems[] = sprintf('total %d > %d', $result->usage->totalTokens, $this->totalTokens);
        }

        if ($this->inputTokens !== null && $result->usage->inputTokens !== null && $result->usage->inputTokens > $this->inputTokens) {
            $problems[] = sprintf('input %d > %d', $result->usage->inputTokens, $this->inputTokens);
        }

        if ($this->outputTokens !== null && $result->usage->outputTokens !== null && $result->usage->outputTokens > $this->outputTokens) {
            $problems[] = sprintf('output %d > %d', $result->usage->outputTokens, $this->outputTokens);
        }

        if ($problems === []) {
            return AssertionResult::pass(self::ID, 'Usage respects every configured ceiling.');
        }

        return AssertionResult::fail(self::ID, 'Token ceilings exceeded: '.implode(', ', $problems));
    }
}
