<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Evaluation\Text;

use HomeSide\AiAgents\Evaluation\AssertionResult;
use HomeSide\AiAgents\Evaluation\Contracts\Assertion;
use HomeSide\AiAgents\Evaluation\EvalCase;
use HomeSide\AiAgents\Execution\AiExecutionResultData;

/**
 * Reply must contain any (default) or all of the fragments,
 * case-insensitively.
 */
final readonly class AssertContains implements Assertion
{
    public const ID = 'assert_contains';

    /**
     * @param  list<string>  $fragments
     */
    public function __construct(
        private array $fragments,
        private bool $requireAll = false,
    ) {}

    public function id(): string
    {
        return self::ID;
    }

    public function evaluate(EvalCase $case, AiExecutionResultData $result): AssertionResult
    {
        $haystack = mb_strtolower($result->reply);
        $missing = [];
        $found = [];

        foreach ($this->fragments as $fragment) {
            $needle = mb_strtolower($fragment);

            if (str_contains($haystack, $needle)) {
                $found[] = $fragment;
            } else {
                $missing[] = $fragment;
            }
        }

        $passed = $this->requireAll
            ? $missing === []
            : $found !== [];

        if ($passed) {
            return AssertionResult::pass(
                self::ID,
                $this->requireAll
                    ? 'Reply contains all fragments: '.implode(', ', $found)
                    : 'Reply contains: '.implode(', ', $found),
            );
        }

        return AssertionResult::fail(
            self::ID,
            ($this->requireAll ? 'Reply misses: ' : 'Reply contains none of: ')
                .implode(', ', $this->requireAll ? $missing : $this->fragments),
        );
    }
}
