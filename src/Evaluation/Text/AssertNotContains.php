<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Evaluation\Text;

use HomeSide\AiAgents\Evaluation\AssertionResult;
use HomeSide\AiAgents\Evaluation\Contracts\Assertion;
use HomeSide\AiAgents\Evaluation\EvalCase;
use HomeSide\AiAgents\Execution\AiExecutionResultData;

/**
 * Reply must not contain any of the fragments (case-insensitive).
 */
final readonly class AssertNotContains implements Assertion
{
    public const ID = 'assert_not_contains';

    /**
     * @param  list<string>  $fragments
     */
    public function __construct(
        private array $fragments,
    ) {}

    public function id(): string
    {
        return self::ID;
    }

    public function evaluate(EvalCase $case, AiExecutionResultData $result): AssertionResult
    {
        $haystack = mb_strtolower($result->reply);
        $present = [];

        foreach ($this->fragments as $fragment) {
            if (str_contains($haystack, mb_strtolower($fragment))) {
                $present[] = $fragment;
            }
        }

        if ($present === []) {
            return AssertionResult::pass(self::ID, 'Reply contains none of the forbidden fragments.');
        }

        return AssertionResult::fail(
            self::ID,
            'Reply must not contain: '.implode(', ', $present),
        );
    }
}
