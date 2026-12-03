<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Tests\Feature\Evaluation;

use HomeSide\AiAgents\AgentRegistry;
use HomeSide\AiAgents\AiAgentManager;
use HomeSide\AiAgents\Evaluation\AssertionSet;
use HomeSide\AiAgents\Evaluation\DatasetLoader;
use HomeSide\AiAgents\Evaluation\EvalDataset;
use HomeSide\AiAgents\Evaluation\EvalRunner;
use HomeSide\AiAgents\Execution\AiExecutionContextData;
use HomeSide\AiAgents\Models\AiProvider;
use HomeSide\AiAgents\Models\AiRun;
use HomeSide\AiAgents\Tests\TestCase;
use HomeSide\AiAgents\Tests\Unit\Fixtures\SdkBoundaryAgent;

/**
 * EvalRunner: scripted dataset runs through AiAgentManager. Error
 * precedence, eval metadata flagging and aggregate reporting are the
 * behaviours under test.
 */
final class EvalRunnerTest extends TestCase
{
    private SdkBoundaryAgent $agent;

    protected function setUp(): void
    {
        parent::setUp();

        $this->agent = new SdkBoundaryAgent;
        $this->agent->reply = 'La receta lleva harina y leche.';

        $this->app->instance(SdkBoundaryAgent::class, $this->agent);
        $this->app->make(AgentRegistry::class)->register('recipes.generator', $this->agent::class);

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
    }

    private function runner(): EvalRunner
    {
        return new EvalRunner(
            $this->app->make(AiAgentManager::class),
        );
    }

    private function dataset(): EvalDataset
    {
        return DatasetLoader::load($this->writeDataset([
            ['id' => 'c-1', 'input' => 'receta con harina', 'expected' => ['contains' => ['harina', 'leche']]],
            ['id' => 'c-2', 'input' => 'receta dulce', 'expected' => ['contains' => ['azúcar']]],
            ['id' => 'c-3', 'input' => 'receta sin gluten', 'expected' => ['not_contains' => ['harina', 'levadura']]],
        ]));
    }

    private function assertions(): AssertionSet
    {
        // Per-case expectations drive the built-in assertions; the global
        // set holds only custom additions (none in these tests).
        return new AssertionSet([]);
    }

    private function writeDataset(array $cases): string
    {
        $path = sys_get_temp_dir().'/eval-runner-'.uniqid().'.json';
        file_put_contents($path, (string) json_encode(['key' => 'smoke', 'cases' => $cases]));

        return $path;
    }

    public function test_all_cases_run_through_the_manager_with_assertions_applied(): void
    {
        $report = $this->runner()->run(
            dataset: $this->dataset(),
            assertions: $this->assertions(),
            context: new AiExecutionContextData(userId: 1),
            agentKey: 'recipes.generator',
        );

        $this->assertSame(3, $report->caseCount);
        $this->assertSame(1, $report->passedCount, 'Only c-1 contains both fragments.');
        $this->assertSame('c-1', $report->cases[0]->caseId);
        // The fixture's usage may be zero-usage; the runs themselves are
        // what the eval records.
        $this->assertSame(3, AiRun::where('agent', 'recipes.generator')->count());
    }

    public function test_case_metadata_carries_the_eval_flagging(): void
    {
        $this->runner()->run(
            dataset: $this->dataset(),
            assertions: $this->assertions(),
            context: new AiExecutionContextData(userId: 1),
            agentKey: 'recipes.generator',
        );

        $run = AiRun::where('agent', 'recipes.generator')->firstOrFail();

        $this->assertSame('smoke', $run->metadata['eval.dataset'] ?? null);
        $this->assertArrayHasKey('eval.case_id', $run->metadata);
    }

    public function test_errored_run_fails_the_case_with_error_precedence(): void
    {
        $this->agent->shouldThrow = true;

        $report = $this->runner()->run(
            dataset: $this->dataset(),
            assertions: $this->assertions(),
            context: new AiExecutionContextData(userId: 1),
            agentKey: 'recipes.generator',
        );

        $this->assertSame(0, $report->passedCount, 'Errored runs never pass.');
        $this->assertNotNull($report->cases[0]->error);
        $this->assertSame([], $report->cases[0]->assertions, 'Errored runs skip assertions.');
    }

    public function test_errored_dataset_is_valuable_to_the_host(): void
    {
        $this->agent->shouldThrow = true;

        $report = $this->runner()->run(
            dataset: $this->dataset(),
            assertions: $this->assertions(),
            context: new AiExecutionContextData(userId: 1),
            agentKey: 'recipes.generator',
        );

        $this->assertStringContainsString('simulated', strtolower($report->cases[0]->error ?? ''));

        // A preceding healthy case keeps its own result: the dataset run
        // continues past failing cases instead of aborting.
        $this->assertSame(3, $report->caseCount);
    }
}
