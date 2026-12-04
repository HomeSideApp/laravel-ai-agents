<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Console\Commands;

use HomeSide\AiAgents\Evaluation\AssertionSet;
use HomeSide\AiAgents\Evaluation\CaseResult;
use HomeSide\AiAgents\Evaluation\DatasetLoader;
use HomeSide\AiAgents\Evaluation\EvalRunner;
use HomeSide\AiAgents\Execution\AiExecutionContextData;
use HomeSide\AiAgents\Models\AiEvalRun;
use Illuminate\Console\Command;
use InvalidArgumentException;
use Throwable;

class RunEvalsCommand extends Command
{
    protected $signature = 'ai-agents:evals:run
        {dataset : Path to the dataset file (.json or .php)}
        {--agent= : Agent key to execute (default: dataset option `agent_key`)}
        {--user=1 : User id owning the eval runs}
        {--json : Emit the result as JSON}
        {--min-pass-rate= : Override config ai-agents.evals.min_pass_rate}';

    protected $description = 'Run an evaluation dataset against an agent through the package execution gates';

    /**
     * Execute the dataset run: print a per-case table (or JSON), totals,
     * and exit non-zero when the pass rate falls below the configured
     * floor.
     *
     * @return int Exit code — SUCCESS when the pass rate meets the floor,
     *             FAILURE otherwise (and for insoluble input errors).
     */
    public function handle(EvalRunner $runner): int
    {
        try {
            $datasetArgument = $this->argument('dataset');
            $dataset = DatasetLoader::load(is_string($datasetArgument) ? $datasetArgument : '');
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $agentKey = (string) ($this->option('agent') ?: $dataset->cases[0]->options['agent_key'] ?? '');

        if ($agentKey === '') {
            $this->error('No agent key: pass --agent or set the per-case `agent_key` option.');

            return self::FAILURE;
        }

        $context = new AiExecutionContextData(userId: (int) $this->option('user'));

        try {
            $report = $runner->run(
                dataset: $dataset,
                assertions: new AssertionSet([]),
                context: $context,
                agentKey: $agentKey,
            );
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        // Persist the report so pass-rate trends are queryable per dataset.
        AiEvalRun::create([
            'user_id' => (int) $this->option('user'),
            'dataset_key' => $report->datasetKey,
            'agent' => $agentKey,
            'case_count' => $report->caseCount,
            'passed_count' => $report->passedCount,
            'failed_count' => $report->failedCount,
            'pass_rate' => $report->passRate,
            'input_tokens' => $report->inputTokens,
            'output_tokens' => $report->outputTokens,
            'estimated_cost' => $report->estimatedCost,
            'duration_ms' => $report->durationMs,
            'cases' => array_map(fn (CaseResult $case) => $case->toArray(), $report->cases),
        ]);

        if ((bool) $this->option('json')) {
            $this->line((string) json_encode([
                'dataset' => $report->datasetKey,
                'agent' => $agentKey,
                'case_count' => $report->caseCount,
                'passed' => $report->passedCount,
                'failed' => $report->failedCount,
                'pass_rate' => $report->passRate,
                'cases' => array_map(fn (CaseResult $case) => [
                    'case' => $case->caseId,
                    'passed' => $case->passed,
                    'error' => $case->error,
                    'assertions' => array_map(
                        fn ($assertion) => ['id' => $assertion->id, 'passed' => $assertion->passed, 'message' => $assertion->message],
                        $case->assertions,
                    ),
                ], $report->cases),
            ]));
        } else {
            $this->table(
                ['case', 'result', 'details'],
                array_map(fn (CaseResult $case) => [
                    $case->caseId,
                    $case->passed ? 'PASS' : ($case->error !== null ? 'ERROR' : 'FAIL'),
                    $case->error ?? implode('; ', array_filter(array_map(
                        fn ($assertion) => $assertion->passed ? '' : $assertion->id.': '.$assertion->message,
                        $case->assertions,
                    ))),
                ], $report->cases),
            );

            $this->info(sprintf(
                'Passed %d/%d (pass rate %.2f). Tokens in/out: %d/%d.',
                $report->passedCount,
                $report->caseCount,
                $report->passRate,
                $report->inputTokens,
                $report->outputTokens,
            ));
        }

        $minPassRate = (float) ($this->option('min-pass-rate') ?: config('ai-agents.evals.min_pass_rate', 0.8));

        return $report->passRate >= $minPassRate ? self::SUCCESS : self::FAILURE;
    }
}
