<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Tests\Feature\Evaluation;

use HomeSide\AiAgents\AgentRegistry;
use HomeSide\AiAgents\Models\AiProvider;
use HomeSide\AiAgents\Tests\TestCase;
use HomeSide\AiAgents\Tests\Unit\Fixtures\SdkBoundaryAgent;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Testing\PendingCommand;

/**
 * RunEvalsCommand: dataset via file, table or --json output, exit code
 * bound to the pass-rate floor.
 */
final class RunEvalsCommandTest extends TestCase
{
    private string $datasetPath;

    protected function setUp(): void
    {
        parent::setUp();

        $agent = new SdkBoundaryAgent;
        $agent->reply = 'La receta lleva harina y leche.';

        App::instance(SdkBoundaryAgent::class, $agent);
        $this->app->make(AgentRegistry::class)->register('recipes.generator', $agent::class);

        AiProvider::createValidated([
            'name' => 'P'.uniqid(),
            'type' => 'openai',
            'base_url' => 'https://api.openai.com/v1',
            'model' => 'gpt-4o',
            'api_key' => 'sk-test-1234',
            'module' => 'recipes',
            'privacy_level' => 'cloud',
            'fallback_policy' => 'allow_cloud',
            'scope' => 'global',
        ]);

        $this->datasetPath = sys_get_temp_dir().'/eval-cmd-'.uniqid().'.json';
        file_put_contents($this->datasetPath, (string) json_encode([
            'key' => 'smoke',
            'cases' => [
                ['id' => 'c-1', 'input' => 'receta', 'expected' => ['contains' => ['harina', 'leche']]],
                ['id' => 'c-2', 'input' => 'receta dulce', 'expected' => ['contains' => ['azúcar']]],
            ],
        ]));
    }

    protected function tearDown(): void
    {
        @unlink($this->datasetPath);

        parent::tearDown();
    }

    private function runCommand(array $args = []): PendingCommand
    {
        return $this->artisan('ai-agents:evals:run', array_merge([
            'dataset' => $this->datasetPath,
            '--agent' => 'recipes.generator',
        ], $args));
    }

    public function test_passing_dataset_exits_successfully(): void
    {
        config()->set('ai-agents.evals.min_pass_rate', 0.4);

        $this->runCommand()->assertExitCode(0);
    }

    public function test_pass_rate_below_the_floor_fails_the_command(): void
    {
        config()->set('ai-agents.evals.min_pass_rate', 1.0);

        $this->runCommand()->assertExitCode(1);
    }

    public function test_min_pass_rate_option_overrides_config(): void
    {
        config()->set('ai-agents.evals.min_pass_rate', 1.0);

        $this->runCommand(['--min-pass-rate' => 0.4])->assertExitCode(0);
    }

    public function test_json_output_is_machine_readable(): void
    {
        config()->set('ai-agents.evals.min_pass_rate', 0.4);

        Artisan::call('ai-agents:evals:run', [
            'dataset' => $this->datasetPath,
            '--agent' => 'recipes.generator',
            '--json' => true,
        ]);

        $output = Artisan::output();

        $this->assertStringContainsString('"dataset":"smoke"', $output);
        $this->assertStringContainsString('"passed":1', $output);
        $this->assertStringContainsString('"pass_rate":', $output);
    }

    public function test_missing_dataset_file_fails_loudly(): void
    {
        $this->artisan('ai-agents:evals:run', [
            'dataset' => '/tmp/does-not-exist-'.uniqid().'.json',
            '--agent' => 'recipes.generator',
        ])
            ->expectsOutputToContain('not found')
            ->assertExitCode(1);
    }
}
