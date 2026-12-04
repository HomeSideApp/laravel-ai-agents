<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Console\Commands;

use HomeSide\AiAgents\Workflow\ResolvesWorkflowDefinitions;
use HomeSide\AiAgents\Workflow\WorkflowEngine;
use Illuminate\Console\Command;
use RuntimeException;

class WorkflowStartCommand extends Command
{
    protected $signature = 'ai-agents:workflow:start
        {definition : Definition key registered in the host resolver}
        {--user= : Owning user id (required)}
        {--tenant= : Tenant id, when tenancy applies}
        {--state=* : Initial state entries as key=value}';

    protected $description = 'Start a workflow run for a registered definition';

    public function handle(WorkflowEngine $engine, ResolvesWorkflowDefinitions $definitions): int
    {
        $user = $this->option('user');

        if ($user === null) {
            $this->error('--user is required: workflow runs are always attributed.');

            return self::FAILURE;
        }

        $state = [];

        foreach ((array) $this->option('state') as $entry) {
            if (! str_contains((string) $entry, '=')) {
                $this->error(sprintf('Invalid state entry [%s]: use key=value.', (string) $entry));

                return self::FAILURE;
            }

            [$key, $value] = explode('=', (string) $entry, 2);
            $state[$key] = $value;
        }

        try {
            $definitionArgument = $this->argument('definition');
            $definition = $definitions->resolve(is_string($definitionArgument) ? $definitionArgument : '', 1);
            $run = $engine->start(
                $definition,
                userId: (int) $user,
                tenantId: $this->option('tenant') !== null ? (int) $this->option('tenant') : null,
                initialState: $state,
            );
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info(sprintf('Run [%s] status [%s].', $run->id, $run->status));

        if ($run->status === 'paused') {
            $this->line(sprintf('Waiting at [%s]: %s', (string) $run->wait_key, (string) $run->wait_prompt));
        }

        return self::SUCCESS;
    }
}
