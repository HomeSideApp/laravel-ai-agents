<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Console\Commands;

use HomeSide\AiAgents\Models\AiEvalRun;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class EvalsHistoryCommand extends Command
{
    protected $signature = 'ai-agents:evals:history
        {dataset? : Filter by dataset key}
        {--agent= : Filter by agent key}
        {--last=10 : Max rows shown}
        {--trend : Show a pass-rate trend summary per dataset}';

    protected $description = 'Show persisted evaluation runs and pass-rate trends';

    public function handle(): int
    {
        $dataset = $this->argument('dataset');
        $agent = $this->option('agent');

        $query = AiEvalRun::query()
            ->when(is_string($dataset), fn ($q) => $q->where('dataset_key', $dataset))
            ->when(is_string($agent), fn ($q) => $q->where('agent', $agent))
            ->orderByDesc('created_at');

        if ((bool) $this->option('trend')) {
            $trends = DB::table('ai_eval_runs')
                ->selectRaw('dataset_key, agent, count(*) as runs, avg(pass_rate) as avg_pass_rate, min(pass_rate) as worst, max(pass_rate) as best')
                ->when(is_string($dataset), fn ($q) => $q->where('dataset_key', $dataset))
                ->when(is_string($agent), fn ($q) => $q->where('agent', $agent))
                ->groupBy('dataset_key', 'agent')
                ->get();

            /** @var list<array{dataset_key: string, agent: string, runs: int, avg_pass_rate: float, worst: float, best: float}> $trendRows */
            $trendRows = $trends->map(fn ($trend): array => [
                'dataset_key' => (string) $trend->dataset_key,
                'agent' => (string) $trend->agent,
                'runs' => (int) $trend->runs,
                'avg_pass_rate' => (float) $trend->avg_pass_rate,
                'worst' => (float) $trend->worst,
                'best' => (float) $trend->best,
            ])->all();

            $this->table(
                ['dataset', 'agent', 'runs', 'avg pass', 'worst', 'best'],
                array_map(fn (array $trend) => [
                    $trend['dataset_key'],
                    $trend['agent'],
                    (string) $trend['runs'],
                    sprintf('%.2f', $trend['avg_pass_rate']),
                    sprintf('%.2f', $trend['worst']),
                    sprintf('%.2f', $trend['best']),
                ], $trendRows),
            );

            return self::SUCCESS;
        }

        $rows = $query->limit((int) $this->option('last'))->get();

        if ($rows->isEmpty()) {
            $this->line('No persisted eval runs yet.');

            return self::SUCCESS;
        }

        $this->table(
            ['at', 'dataset', 'agent', 'passed', 'rate', 'tokens in/out'],
            $rows->map(fn ($row) => [
                (string) $row->created_at,
                $row->dataset_key,
                $row->agent,
                $row->passed_count.'/'.$row->case_count,
                sprintf('%.2f', (float) $row->pass_rate),
                $row->input_tokens.'/'.$row->output_tokens,
            ])->all(),
        );

        return self::SUCCESS;
    }
}
