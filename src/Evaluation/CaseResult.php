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

    /**
     * Serialize to a plain array (the persisted report shape).
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'case' => $this->caseId,
            'passed' => $this->passed,
            'error' => $this->error,
            'assertions' => array_map(
                static fn (AssertionResult $assertion): array => [
                    'id' => $assertion->id,
                    'passed' => $assertion->passed,
                    'message' => $assertion->message,
                    'score' => $assertion->score,
                ],
                $this->assertions,
            ),
            'input_tokens' => $this->inputTokens,
            'output_tokens' => $this->outputTokens,
            'duration_ms' => $this->durationMs,
            'run_id' => $this->runId,
            'metadata' => $this->metadata,
        ];
    }
}
