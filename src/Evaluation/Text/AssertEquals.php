<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Evaluation\Text;

use HomeSide\AiAgents\Evaluation\AssertionResult;
use HomeSide\AiAgents\Evaluation\Contracts\Assertion;
use HomeSide\AiAgents\Evaluation\EvalCase;
use HomeSide\AiAgents\Execution\AiExecutionResultData;

/**
 * Reply equals the expectation, with whitespace normalization and
 * case-insensitivity by default; both can be tightened.
 */
final readonly class AssertEquals implements Assertion
{
    public const ID = 'assert_equals';

    public function __construct(
        private string $expected,
        private bool $caseSensitive = false,
        private bool $normalizeWhitespace = true,
    ) {}

    public function id(): string
    {
        return self::ID;
    }

    public function evaluate(EvalCase $case, AiExecutionResultData $result): AssertionResult
    {
        $expected = $this->normalizeWhitespace
            ? trim(preg_replace('/\s+/u', ' ', $this->expected) ?? $this->expected)
            : $this->expected;
        $reply = $this->normalizeWhitespace
            ? trim(preg_replace('/\s+/u', ' ', $result->reply) ?? $result->reply)
            : $result->reply;

        if (! $this->caseSensitive) {
            $expected = mb_strtolower($expected);
            $reply = mb_strtolower($reply);
        }

        if ($expected === $reply) {
            return AssertionResult::pass(self::ID, 'Reply matches the expectation exactly.');
        }

        return AssertionResult::fail(
            self::ID,
            sprintf('Reply does not match. Expected [%s], got [%s].', $expected, mb_substr($reply, 0, 200)),
        );
    }
}
