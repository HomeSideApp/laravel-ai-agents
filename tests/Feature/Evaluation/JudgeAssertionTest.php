<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Tests\Feature\Evaluation;

use HomeSide\AiAgents\AgentRegistry;
use HomeSide\AiAgents\AiAgentManager;
use HomeSide\AiAgents\Evaluation\Agent\JudgeAssertion;
use HomeSide\AiAgents\Evaluation\EvalCase;
use HomeSide\AiAgents\Execution\AiExecutionResultData;
use HomeSide\AiAgents\Execution\AiUsageData;
use HomeSide\AiAgents\Models\AiProvider;
use HomeSide\AiAgents\Models\AiRun;
use HomeSide\AiAgents\Tests\TestCase;
use HomeSide\AiAgents\Tests\Unit\Fixtures\SdkBoundaryAgent;

/**
 * JudgeAssertion: an LLM judge scores a reply against a rubric through
 * the package's execution gates (AiAgentManager), then the threshold
 * decides. Explicit judge agent key; no implicit judge exists. The judge
 * run is recorded like any execution.
 */
final class JudgeAssertionTest extends TestCase
{
    private const AGENT_KEY = 'evals.judge';

    private function setUpJudge(string $scoreReply): void
    {
        $agent = new SdkBoundaryAgent;
        $agent->reply = $scoreReply;

        $this->app->instance(SdkBoundaryAgent::class, $agent);
        $this->app->make(AgentRegistry::class)->register(self::AGENT_KEY, $agent::class);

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

    private function assertion(float $threshold = 0.7): JudgeAssertion
    {
        return new JudgeAssertion(
            $this->app->make(AiAgentManager::class),
            judgeAgentKey: self::AGENT_KEY,
            rubric: 'Score 1.0 when the recipe is vegan, 0.0 otherwise.',
            threshold: $threshold,
            module: 'evals',
        );
    }

    private function case(): EvalCase
    {
        return new EvalCase('recipe-1', 'dame una receta vegana');
    }

    private function agentResult(): AiExecutionResultData
    {
        return new AiExecutionResultData(
            runId: 'r-1',
            agent: 'recipes.generator',
            agentVersion: 1,
            provider: 'fake',
            model: 'fake',
            status: 'ok',
            reply: 'ensalada de quinoa',
            usage: new AiUsageData(1, 1),
        );
    }

    public function test_high_score_passes_the_threshold(): void
    {
        $this->setUpJudge('{"score": 0.9, "reason": "vegan"}');

        $assertionResult = $this->assertion()->evaluate($this->case(), $this->agentResult());

        $this->assertTrue($assertionResult->passed, $assertionResult->message);
        $this->assertNotNull($assertionResult->score);
        $this->assertGreaterThan(0.7, $assertionResult->score);
        $this->assertSame('vegan', $assertionResult->metadata['reason'] ?? null);
    }

    public function test_low_score_fails(): void
    {
        $this->setUpJudge('{"score": 0.2, "reason": "has cheese"}');

        $assertionResult = $this->assertion()->evaluate($this->case(), $this->agentResult());

        $this->assertFalse($assertionResult->passed);
    }

    public function test_threshold_is_inclusive_and_configurable(): void
    {
        $this->setUpJudge('{"score": 0.75}');

        $this->assertTrue($this->assertion(threshold: 0.75)->evaluate($this->case(), $this->agentResult())->passed);
        $this->assertFalse($this->assertion(threshold: 0.9)->evaluate($this->case(), $this->agentResult())->passed);
    }

    public function test_unparseable_reply_is_a_failure(): void
    {
        $this->setUpJudge('no score here');

        $assertionResult = $this->assertion()->evaluate($this->case(), $this->agentResult());

        $this->assertFalse($assertionResult->passed);
        $this->assertStringContainsString('score', $assertionResult->message);
    }

    public function test_the_judge_run_is_recorded_like_any_execution(): void
    {
        $this->setUpJudge('{"score": 0.9}');

        $this->assertion()->evaluate($this->case(), $this->agentResult());

        $this->assertGreaterThan(0, AiRun::where('agent', self::AGENT_KEY)->count());
    }
}
