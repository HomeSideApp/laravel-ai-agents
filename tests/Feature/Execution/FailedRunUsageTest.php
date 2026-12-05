<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Tests\Feature\Execution;

use HomeSide\AiAgents\AgentRegistry;
use HomeSide\AiAgents\AiAgentManager;
use HomeSide\AiAgents\Execution\AiExecutionContextData;
use HomeSide\AiAgents\Models\AiAgent;
use HomeSide\AiAgents\Models\AiExecutionAttempt;
use HomeSide\AiAgents\Models\AiProvider;
use HomeSide\AiAgents\Models\AiRun;
use HomeSide\AiAgents\Tests\TestCase;
use HomeSide\AiAgents\Tests\TestUser;
use HomeSide\AiAgents\Tests\Unit\Fixtures\DummyAgent;
use HomeSide\AiAgents\Tests\Unit\Fixtures\SdkBoundaryAgent;
use Laravel\Ai\Exceptions\StreamErrorException;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Streaming\Events\Error;

/**
 * Usage the provider reported before a stream failed must survive the
 * failed run: token accounting and the cost estimate stay visible in
 * ai_runs and ai_execution_attempts instead of being discarded.
 */
final class FailedRunUsageTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestUser::query()->create(['name' => 'Test User', 'email' => 'test@example.com']);

        $this->agent = new DummyAgent;
        $this->app->instance(DummyAgent::class, $this->agent);
        $this->app->make(AgentRegistry::class)
            ->register($this->agent->key(), $this->agent::class);

        AiAgent::createValidated([
            'key' => $this->agent->key(),
            'module' => $this->agent->module(),
            'label' => 'Generator',
            'platform_prompt' => 'You generate things.',
        ]);
    }

    private function makeProvider(): AiProvider
    {
        return AiProvider::createValidated([
            'name' => 'P'.uniqid(),
            'type' => 'openai',
            'base_url' => 'https://api.openai.com/v1',
            'model' => 'gpt-4o',
            'api_key' => 'sk-test-1234',
            'module' => $this->agent->module(),
            'privacy_level' => 'cloud',
            'fallback_policy' => 'allow_cloud',
            'cost_input' => '2.000000',
            'cost_output' => '8.000000',
            'cost_cache_read' => null,
            'scope' => 'global',
        ]);
    }

    private function registerSdkAgentWith(?StreamErrorException $exception): SdkBoundaryAgent
    {
        $sdkAgent = new SdkBoundaryAgent;
        $sdkAgent->failureException = $exception;

        $this->app->instance(SdkBoundaryAgent::class, $sdkAgent);
        $this->app->make(AgentRegistry::class)
            ->register($this->agent->key(), $sdkAgent::class);

        return $sdkAgent;
    }

    public function test_stream_error_usage_is_recorded_on_the_failed_run(): void
    {
        $this->makeProvider();
        $this->registerSdkAgentWith(new StreamErrorException(
            new Error('evt-1', 'stream_failed', 'overloaded', false, 12, null,
                new TextUsage(1000, 250, cacheReadInputTokens: 100)),
        ));

        $run = null;
        try {
            $this->manager()->run($this->agent->key(), $this->context(), 'Generate a recipe');
            $this->fail('The run was expected to fail.');
        } catch (\RuntimeException) {
            $run = AiRun::query()->latest('id')->firstOrFail();
        }

        $this->assertSame('error', $run->status);
        $this->assertSame('execution_failed', $run->error_code);
        $this->assertSame(1000, $run->input_tokens);
        $this->assertSame(250, $run->output_tokens);
        $this->assertSame(100, $run->cached_tokens);
        $this->assertNotNull($run->estimated_cost);
        $this->assertGreaterThan(0, (float) $run->estimated_cost);
    }

    public function test_stream_error_usage_is_recorded_on_the_attempt(): void
    {
        $this->makeProvider();
        $this->registerSdkAgentWith(new StreamErrorException(
            new Error('evt-1', 'stream_failed', 'overloaded', false, 12, null,
                new TextUsage(1000, 250, cacheReadInputTokens: 100)),
        ));

        try {
            $this->manager()->run($this->agent->key(), $this->context(), 'Generate a recipe');
            $this->fail('The run was expected to fail.');
        } catch (\RuntimeException) {
        }

        $attempt = AiExecutionAttempt::query()->latest('id')->firstOrFail();
        $this->assertSame('error', $attempt->status);
        $this->assertSame(1000, $attempt->input_tokens);
        $this->assertSame(250, $attempt->output_tokens);
    }

    public function test_a_failure_without_reported_usage_keeps_null_tokens(): void
    {
        $this->makeProvider();
        $this->registerSdkAgentWith(new StreamErrorException(
            new Error('evt-1', 'stream_failed', 'blown up early', false, 1),
        ));

        try {
            $this->manager()->run($this->agent->key(), $this->context(), 'Generate a recipe');
            $this->fail('The run was expected to fail.');
        } catch (\RuntimeException) {
        }

        $run = AiRun::query()->latest('id')->firstOrFail();
        $this->assertSame('error', $run->status);
        $this->assertNull($run->input_tokens);
        $this->assertNull($run->output_tokens);
        $this->assertNull($run->estimated_cost);
    }

    public function test_a_failure_without_usage_information_keeps_null_tokens(): void
    {
        $this->makeProvider();
        $this->registerSdkAgentWith(null);
        $this->app->make(SdkBoundaryAgent::class)->shouldThrow = true;

        try {
            $this->manager()->run($this->agent->key(), $this->context(), 'Generate a recipe');
            $this->fail('The run was expected to fail.');
        } catch (\RuntimeException) {
        }

        $run = AiRun::query()->latest('id')->firstOrFail();
        $this->assertNull($run->input_tokens);
        $this->assertNull($run->estimated_cost);
    }

    private DummyAgent $agent;

    private function context(): AiExecutionContextData
    {
        return new AiExecutionContextData(userId: 1);
    }

    private function manager(): AiAgentManager
    {
        config(['ai-agents.firewall.enabled' => false]);

        return $this->app->make(AiAgentManager::class);
    }
}
