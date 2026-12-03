<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Evaluation;

/**
 * Outcome of one evaluated case.
 *
 * When the underlying run errored, assertions are not evaluated: the case
 * fails with the error message (error precedence).
 */
final readonly class CaseResult
{
    /**
     * @param  list<AssertionResult>  $assertions
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public string $caseId,
        public bool $passed,
        public array $assertions = [],
        public ?string $error = null,
        public int $inputTokens = 0,
        public int $outputTokens = 0,
        public int $durationMs = 0,
        public ?float $estimatedCost = null,
        public ?string $runId = null,
        public array $metadata = [],
    ) {}
}
