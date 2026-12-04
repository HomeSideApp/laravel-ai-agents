<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Console\Commands;

use HomeSide\AiAgents\Jobs\ResumeWorkflowRunJob;
use HomeSide\AiAgents\Models\AiWorkflowRun;
use Illuminate\Console\Command;

class WorkflowResumeCommand extends Command
{
    protected $signature = 'ai-agents:workflow:resume
        {run : The workflow run id}
        {--payload=* : Resume payload entries as key=value}
        {--sync : Resume synchronously (default: queued)}';

    protected $description = 'Resume a paused (or crashed) workflow run with a payload';

    public function handle(): int
    {
        $runArgument = $this->argument('run');
        /** @var AiWorkflowRun|null $run */
        $run = AiWorkflowRun::query()->find(is_string($runArgument) ? $runArgument : '');

        if ($run === null) {
            $this->error('Run not found.');

            return self::FAILURE;
        }

        $payload = [];

        foreach ((array) $this->option('payload') as $entry) {
            if (! str_contains((string) $entry, '=')) {
                $this->error(sprintf('Invalid payload entry [%s]: use key=value.', (string) $entry));

                return self::FAILURE;
            }

            [$key, $value] = explode('=', (string) $entry, 2);
            $payload[$key] = $value;
        }

        if ((bool) $this->option('sync')) {
            $this->info('Synchronous resume is not wired by day one: use the queued job (drop --sync).');

            return self::FAILURE;
        }

        ResumeWorkflowRunJob::dispatch($run->id, $payload);

        $this->info(sprintf('Resume queued for run [%s].', $run->id));

        return self::SUCCESS;
    }
}
