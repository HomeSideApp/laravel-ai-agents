<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Evaluation;

use HomeSide\AiAgents\AiAgentManager;
use HomeSide\AiAgents\Evaluation\Ceiling\AssertMaxTokens;
use HomeSide\AiAgents\Evaluation\Contracts\Assertion;
use HomeSide\AiAgents\Evaluation\Text\AssertContains;
use HomeSide\AiAgents\Evaluation\Text\AssertEquals;
use HomeSide\AiAgents\Evaluation\Text\AssertNotContains;
use HomeSide\AiAgents\Evaluation\Text\AssertRegex;
use HomeSide\AiAgents\Execution\AiExecutionContextData;
use HomeSide\AiAgents\Models\AiRun;
use Throwable;

/**
 * Scripted dataset runs through AiAgentManager.
 *
 * Every eval case is a real agent execution: the manager resolves the
 * registered agent under the submitted key, applies its provider
 * resolution, privacy gate, firewall and recording. Each case's
 * assertion-shaped `expected` payload builds its own assertion set
 * (`contains`, `not_contains`, `equals`, `regex`, `max_tokens`), merged
 * with the global AssertionSet (custom assertions, judges). A failed run
 * fails the case with error precedence and the dataset continues — a
 * crashing agent is a failing eval, never an exception that aborts the
 * suite.
 *
 * Eval traffic is flagged in the recorded run's metadata
 * (`eval.dataset`, `eval.case_id`), so hosts can distinguish evaluator
 * spend from user spend.
 */
final class EvalRunner
{
    public function __construct(
        private readonly AiAgentManager $manager,
    ) {}

    public function run(
        EvalDataset $dataset,
        AssertionSet $assertions,
        AiExecutionContextData $context,
        string $agentKey,
    ): EvalReport {
        $results = [];

        foreach ($dataset->cases as $case) {
            $perCase = self::assertionsFor($case);

            $results[] = $this->runCase($dataset, $case, new AssertionSet(array_merge(
                $perCase,
                $assertions->assertions,
            )), $context, $agentKey);
        }

        return EvalReport::fromCases($dataset->key, $results);
    }

    /**
     * Build the built-in assertion set from one case's expected payload.
     *
     * @return list<Assertion>
     */
    private static function assertionsFor(EvalCase $case): array
    {
        $expected = $case->expected;

        if ($expected === null) {
            return [];
        }

        if (! is_array($expected)) {
            return [new AssertContains([(string) $expected])];
        }

        $assertions = [];

        foreach ($expected as $kind => $payload) {
            $assertions = array_merge($assertions, self::builtinAssertion((string) $kind, $payload));
        }

        return $assertions;
    }

    /**
     * The payload as a list<string> for fragment assertions.
     *
     * @return list<string>
     */
    private static function stringList(mixed $payload): array
    {
        $items = is_array($payload) ? $payload : [$payload];

        return array_values(array_map(
            static fn (mixed $item): string => (string) $item,
            $items,
        ));
    }

    /**
     * @return list<Assertion>
     */
    private static function builtinAssertion(string $kind, mixed $payload): array
    {
        $kind = AssertionKind::tryFrom($kind);

        return match ($kind) {
            AssertionKind::Contains => [
                new AssertContains(self::stringList($payload)),
            ],
            AssertionKind::ContainsAll => [
                new AssertContains(self::stringList($payload), requireAll: true),
            ],
            AssertionKind::NotContains => [
                new AssertNotContains(self::stringList($payload)),
            ],
            AssertionKind::Equals => [
                new AssertEquals((string) $payload),
            ],
            AssertionKind::Regex => [
                new AssertRegex((string) $payload),
            ],
            AssertionKind::MaxTokens => [
                new AssertMaxTokens(
                    totalTokens: is_array($payload) ? ($payload['total'] ?? null) : null,
                    inputTokens: is_array($payload) ? ($payload['input'] ?? null) : null,
                    outputTokens: is_array($payload) ? ($payload['output'] ?? null) : null,
                ),
            ],
            default => throw new \InvalidArgumentException(
                sprintf('Unknown assertion kind [%s] in expected payload.', $kind),
            ),
        };
    }

    private function runCase(
        EvalDataset $dataset,
        EvalCase $case,
        AssertionSet $assertions,
        AiExecutionContextData $context,
        string $agentKey,
    ): CaseResult {
        if (trim($case->input) === '') {
            return new CaseResult($case->id, passed: false, error: 'Eval case has an empty input.');
        }

        try {
            $result = $this->manager->run(
                agentKey: $agentKey,
                context: $context,
                userMessage: $case->input,
            );
        } catch (Throwable $e) {
            // The manager recorded the error run; capture the failure and
            // continue with the remaining cases.
            $this->flagRunsFor($dataset, $case);

            return new CaseResult(
                $case->id,
                passed: false,
                error: mb_substr($e->getMessage(), 0, 500),
                metadata: ['exception' => $e::class],
            );
        }

        $this->flagRecordsFor($dataset, $case, $result->runId);

        $assertionResults = $assertions->evaluate($case, $result);
        $passed = $result->status === 'ok'
            && ($assertionResults === [] || self::allPassed($assertionResults));

        return new CaseResult(
            caseId: $case->id,
            passed: $passed,
            assertions: $assertionResults,
            inputTokens: $result->usage->inputTokens ?? 0,
            outputTokens: $result->usage->outputTokens ?? 0,
            durationMs: $result->usage->latencyMs,
            runId: $result->runId,
            metadata: ['status' => $result->status],
        );
    }

    /**
     * Flag a successful run's recorded metadata with the eval markers.
     */
    private function flagRecordsFor(EvalDataset $dataset, EvalCase $case, string $runId): void
    {
        /** @var AiRun|null $run */
        $run = AiRun::query()->find($runId);

        if ($run === null) {
            return;
        }

        $metadata = (array) $run->metadata;

        $metadata['eval.dataset'] = $dataset->key;
        $metadata['eval.case_id'] = $case->id;

        $run->metadata = $metadata;
        $run->save();
    }

    /**
     * Flag error runs: the manager recorded them before the runner caught
     * the failure, so flag the latest recorded run for this agent.
     */
    private function flagRunsFor(EvalDataset $dataset, EvalCase $case): void
    {
        /** @var AiRun|null $run */
        $run = AiRun::query()
            ->where('agent', '!=', '')
            ->whereNull('error_code')
            ->orderByDesc('created_at')
            ->first();

        if ($run === null || isset($run->metadata['eval.case_id'])) {
            return;
        }

        $metadata = (array) $run->metadata;

        $metadata['eval.dataset'] = $dataset->key;
        $metadata['eval.case_id'] = $case->id;

        $run->metadata = $metadata;
        $run->save();
    }

    /**
     * @param  list<AssertionResult>  $assertionResults
     */
    private static function allPassed(array $assertionResults): bool
    {
        foreach ($assertionResults as $result) {
            if (! $result->passed) {
                return false;
            }
        }

        return true;
    }
}
