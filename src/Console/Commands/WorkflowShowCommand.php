<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Console\Commands;

use HomeSide\AiAgents\Models\AiWorkflowEvent;
use HomeSide\AiAgents\Models\AiWorkflowRun;
use Illuminate\Console\Command;

class WorkflowShowCommand extends Command
{
    protected $signature = 'ai-agents:workflow:show {run : The workflow run id}';

    protected $description = 'Show a workflow run: status, pointer, waits and the event log';

    public function handle(): int
    {
        $runArgument = $this->argument('run');
        /** @var AiWorkflowRun|null $run */
        $run = AiWorkflowRun::query()->find(is_string($runArgument) ? $runArgument : '');

        if ($run === null) {
            $this->error('Run not found.');

            return self::FAILURE;
        }

        $this->table(['field', 'value'], [
            ['id', $run->id],
            ['definition', $run->definition_key.' @'.$run->definition_hash],
            ['status', $run->status],
            ['node', (string) $run->node_key],
            ['step', (string) $run->step_index],
            ['wait', $run->wait_key === null ? '-' : $run->wait_key.' (prompt: '.(string) $run->wait_prompt.')'],
            ['error', $run->error_message ?? '-'],
        ]);

        $events = AiWorkflowEvent::query()
            ->where('ai_workflow_run_id', $run->id)
            ->orderBy('created_at')
            ->get(['type', 'node_key', 'state_hash', 'message', 'created_at']);

        $this->table(
            ['event', 'node', 'state hash', 'message', 'at'],
            $events->map(fn ($event) => [
                $event->type,
                (string) $event->node_key,
                $event->state_hash === null ? '-' : mb_substr((string) $event->state_hash, 0, 12),
                (string) $event->message,
                (string) $event->created_at,
            ])->all(),
        );

        return self::SUCCESS;
    }
}
