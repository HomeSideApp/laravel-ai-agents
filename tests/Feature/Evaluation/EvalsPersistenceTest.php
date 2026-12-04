<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Tests\Feature\Evaluation;

use HomeSide\AiAgents\AgentRegistry;
use HomeSide\AiAgents\Models\AiEvalRun;
use HomeSide\AiAgents\Models\AiProvider;
use HomeSide\AiAgents\Tests\TestCase;
use HomeSide\AiAgents\Tests\Unit\Fixtures\SdkBoundaryAgent;
use Illuminate\Support\Facades\App;

/**
 * Evals persistence: every ai-agents:evals:run persists its report
 * (aggregate + per-case) into ai_eval_runs; history/trend commands read
 * them back.
 */
final class EvalsPersistenceTest extends TestCase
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

        $this->datasetPath = sys_get_temp_dir().'/eval-persist-'.uniqid().'.json';
        file_put_contents($this->datasetPath, (string) json_encode([
            'key' => 'persist-smoke',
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

    public function test_run_persists_the_report_with_cases(): void
    {
        config()->set('ai-agents.evals.min_pass_rate', 0.0);

        $this->artisan('ai-agents:evals:run', [
            'dataset' => $this->datasetPath,
            '--agent' => 'recipes.generator',
            '--user' => '5',
        ])->assertExitCode(0);

        $row = AiEvalRun::query()->where('dataset_key', 'persist-smoke')->firstOrFail();

        $this->assertSame(5, (int) $row->user_id);
        $this->assertSame('recipes.generator', $row->agent);
        $this->assertSame(2, $row->case_count);
        $this->assertSame(1, $row->passed_count);
        $this->assertSame(1, $row->failed_count);
        $this->assertCount(2, $row->cases);
        $this->assertSame('c-1', $row->cases[0]['case']);
        $this->assertArrayHasKey('assertions', $row->cases[0]);
    }

    public function test_history_lists_runs_and_trend_aggregates(): void
    {
        config()->set('ai-agents.evals.min_pass_rate', 0.0);

        $this->artisan('ai-agents:evals:run', [
            'dataset' => $this->datasetPath,
            '--agent' => 'recipes.generator',
        ])->assertExitCode(0);

        $this->artisan('ai-agents:evals:history', [
            'dataset' => 'persist-smoke',
        ])->expectsOutputToContain('persist-smoke')->assertExitCode(0);

        $this->artisan('ai-agents:evals:history', ['--trend' => true])
            ->expectsOutputToContain('recipes.generator')
            ->assertExitCode(0);
    }

    public function test_history_is_empty_without_runs(): void
    {
        $this->artisan('ai-agents:evals:history')
            ->expectsOutputToContain('No persisted eval runs yet.')
            ->assertExitCode(0);
    }
}
