<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Console\Commands;

use HomeSide\AiAgents\Models\AiEvalRun;
use Illuminate\Console\Command;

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
        $query = AiEvalRun::query()
            ->when($this->argument('dataset') !== null, fn ($q) => $q->where('dataset_key', (string) $this->argument('dataset')))
            ->when($this->option('agent') !== null, fn ($q) => $q->where('agent', (string) $this->option('agent')))
            ->orderByDesc('created_at');

        if ((bool) $this->option('trend')) {
            $trends = (clone $query)
                ->selectRaw('dataset_key, agent, count(*) as runs, avg(pass_rate) as avg_pass_rate, min(pass_rate) as worst, max(pass_rate) as best')
                ->groupBy('dataset_key', 'agent')
                ->get();

            $this->table(
                ['dataset', 'agent', 'runs', 'avg pass', 'worst', 'best'],
                $trends->map(fn ($trend) => [
                    $trend->dataset_key,
                    $trend->agent,
                    (string) $trend->runs,
                    sprintf('%.2f', (float) $trend->avg_pass_rate),
                    sprintf('%.2f', (float) $trend->worst),
                    sprintf('%.2f', (float) $trend->best),
                ])->all(),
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
