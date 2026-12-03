<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Evaluation;

/**
 * Aggregated outcome of one dataset run.
 */
final readonly class EvalReport
{
    /**
     * @param  list<CaseResult>  $cases
     */
    public function __construct(
        public string $datasetKey,
        public int $caseCount,
        public int $passedCount,
        public int $failedCount,
        public float $passRate,
        public array $cases,
        public int $inputTokens = 0,
        public int $outputTokens = 0,
        public ?float $estimatedCost = null,
        public int $durationMs = 0,
    ) {}

    /**
     * @param  list<CaseResult>  $cases
     */
    public static function fromCases(string $datasetKey, array $cases): self
    {
        $passed = 0;
        $inputTokens = 0;
        $outputTokens = 0;
        $cost = 0.0;
        $duration = 0;

        foreach ($cases as $case) {
            if ($case->passed) {
                $passed++;
            }

            $inputTokens += $case->inputTokens;
            $outputTokens += $case->outputTokens;
            $cost += $case->estimatedCost ?? 0.0;
            $duration += $case->durationMs;
        }

        $count = count($cases);

        return new self(
            datasetKey: $datasetKey,
            caseCount: $count,
            passedCount: $passed,
            failedCount: $count - $passed,
            passRate: $count > 0 ? round($passed / $count, 4) : 0.0,
            cases: $cases,
            inputTokens: $inputTokens,
            outputTokens: $outputTokens,
            estimatedCost: $cost > 0.0 ? $cost : null,
            durationMs: $duration,
        );
    }
}
