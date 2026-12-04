<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Console\Commands;

use HomeSide\AiAgents\Models\AiWorkflowRun;
use HomeSide\AiAgents\Workflow\WorkflowEngine;
use Illuminate\Console\Command;

class WorkflowCancelCommand extends Command
{
    protected $signature = 'ai-agents:workflow:cancel {run : The workflow run id}';

    protected $description = 'Cancel a workflow run (idempotent)';

    public function handle(WorkflowEngine $engine): int
    {
        $runArgument = $this->argument('run');
        /** @var AiWorkflowRun|null $run */
        $run = AiWorkflowRun::query()->find(is_string($runArgument) ? $runArgument : '');

        if ($run === null) {
            $this->error('Run not found.');

            return self::FAILURE;
        }

        $cancelled = $engine->cancel($run->id);

        $this->info(sprintf('Run [%s] status [%s].', $cancelled->id, $cancelled->status));

        return self::SUCCESS;
    }
}
