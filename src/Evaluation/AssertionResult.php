<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Evaluation;

/**
 * What one assertion concluded.
 */
final readonly class AssertionResult
{
    /**
     * @param  array<string, mixed>  $metadata  Assertion-specific evidence
     *                                          (score, matched fragment...).
     */
    public function __construct(
        public string $id,
        public bool $passed,
        public string $message,
        public ?float $score = null,
        public array $metadata = [],
    ) {}

    public static function pass(string $id, string $message): self
    {
        return new self($id, true, $message);
    }

    public static function fail(string $id, string $message): self
    {
        return new self($id, false, $message);
    }
}
