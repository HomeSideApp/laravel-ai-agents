<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Evaluation\Structure;

use HomeSide\AiAgents\Evaluation\AssertionResult;
use HomeSide\AiAgents\Evaluation\Contracts\Assertion;
use HomeSide\AiAgents\Evaluation\EvalCase;
use HomeSide\AiAgents\Execution\AiExecutionResultData;

/**
 * Structured-output check: expected fields are compared when the payload
 * carries them. Dot-notation keys reach nested values; a `null`
 * expectation marks the field OPTIONAL (it is never asserted) — used to
 * document shape without binding values.
 */
final readonly class AssertStructured implements Assertion
{
    public const ID = 'assert_structured';

    /**
     * @param  array<string, mixed>  $expectedFields  Dot-notation field =>
     *                                                expected value, or null
     *                                                for presence-only.
     */
    public function __construct(
        private array $expectedFields,
    ) {}

    public function id(): string
    {
        return self::ID;
    }

    public function evaluate(EvalCase $case, AiExecutionResultData $result): AssertionResult
    {
        if (! $result->structured) {
            return AssertionResult::fail(self::ID, 'Run reply is not structured output.');
        }

        /** @var array<string, mixed>|null $data */
        $data = $result->metadata['structured'] ?? null;

        if (! is_array($data)) {
            return AssertionResult::fail(self::ID, 'Run carries no structured payload to check.');
        }

        $problems = [];

        foreach ($this->expectedFields as $field => $expected) {
            if ($expected === null) {
                continue; // Optional documentation field, never asserted.
            }

            $value = self::resolve($data, $field);

            if ($value === self::MISSING) {
                $problems[] = sprintf('%s (missing)', $field);

                continue;
            }

            if ($value !== $expected) {
                $problems[] = sprintf('%s (expected %s, got %s)', $field, json_encode($expected), json_encode($value));
            }
        }

        if ($problems === []) {
            return AssertionResult::pass(self::ID, 'Structured payload satisfies every expectation.');
        }

        return AssertionResult::fail(
            self::ID,
            'Structured payload problems: '.implode('; ', $problems),
        );
    }

    private const MISSING = "\0missing\0";

    /**
     * Dot-notation lookup returning {@see MISSING} when absent.
     *
     * @param  array<string, mixed>  $data
     */
    private static function resolve(array $data, string $field): mixed
    {
        if (! str_contains($field, '.')) {
            return array_key_exists($field, $data) ? $data[$field] : self::MISSING;
        }

        $current = $data;

        foreach (explode('.', $field) as $segment) {
            if (! is_array($current) || ! array_key_exists($segment, $current)) {
                return self::MISSING;
            }

            $current = $current[$segment];
        }

        return $current;
    }
}
