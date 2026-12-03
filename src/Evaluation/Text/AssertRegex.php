<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Evaluation\Text;

use HomeSide\AiAgents\Evaluation\AssertionResult;
use HomeSide\AiAgents\Evaluation\Contracts\Assertion;
use HomeSide\AiAgents\Evaluation\EvalCase;
use HomeSide\AiAgents\Execution\AiExecutionResultData;
use InvalidArgumentException;

/**
 * Reply matches a PCRE pattern (validate the pattern at construction).
 */
final readonly class AssertRegex implements Assertion
{
    public const ID = 'assert_regex';

    public function __construct(
        private string $pattern,
    ) {
        if (@preg_match($pattern, '') === false) {
            throw new InvalidArgumentException(sprintf('Invalid regex pattern [%s].', $pattern));
        }
    }

    public function id(): string
    {
        return self::ID;
    }

    public function evaluate(EvalCase $case, AiExecutionResultData $result): AssertionResult
    {
        if (preg_match($this->pattern, $result->reply) === 1) {
            return AssertionResult::pass(self::ID, sprintf('Reply matches pattern %s.', $this->pattern));
        }

        return AssertionResult::fail(
            self::ID,
            sprintf('Reply does not match pattern %s. Got [%s].', $this->pattern, mb_substr($result->reply, 0, 200)),
        );
    }
}
