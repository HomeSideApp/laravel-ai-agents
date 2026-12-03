<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Tests\Unit\Evaluation;

use HomeSide\AiAgents\Evaluation\Ceiling\AssertMaxTokens;
use HomeSide\AiAgents\Evaluation\EvalCase;
use HomeSide\AiAgents\Evaluation\Structure\AssertStructured;
use HomeSide\AiAgents\Execution\AiExecutionResultData;
use HomeSide\AiAgents\Execution\AiUsageData;
use PHPUnit\Framework\TestCase as PHPUnitTestCase;

/**
 * Structured and token-ceiling assertions: pure logic over hydrated DTOs.
 */
final class StructuredTokenAssertionsTest extends PHPUnitTestCase
{
    private function structuredResult(array $data): AiExecutionResultData
    {
        return new AiExecutionResultData(
            runId: 'r-1',
            agent: 'test.agent',
            agentVersion: 1,
            provider: 'fake',
            model: 'fake',
            status: 'ok',
            reply: 'not json',
            usage: new AiUsageData(inputTokens: 10, outputTokens: 5, totalTokens: 15),
            structured: true,
            metadata: ['structured' => $data],
        );
    }

    public function test_structured_checks_presence_and_equality(): void
    {
        $result = $this->structuredResult([
            'title' => 'Tarta',
            'meta' => ['serves' => 4],
        ]);

        $assertion = new AssertStructured([
            'title' => 'Tarta',
            'meta.serves' => 4,
            'notes' => null,
        ]);

        $assertionResult = $assertion->evaluate(new EvalCase('c-1', 'in'), $result);

        $this->assertTrue($assertionResult->passed, $assertionResult->message);
    }

    public function test_structured_fails_on_value_mismatch(): void
    {
        $result = $this->structuredResult(['title' => 'Tarta', 'meta' => ['serves' => 2]]);

        $assertion = new AssertStructured([
            'meta.serves' => 4,
        ]);

        $assertionResult = $assertion->evaluate(new EvalCase('c-1', 'in'), $result);

        $this->assertFalse($assertionResult->passed);
        $this->assertStringContainsString('meta.serves', $assertionResult->message);
    }

    public function test_structured_fails_when_the_run_is_not_structured(): void
    {
        $plain = new AiExecutionResultData(
            runId: 'r-2',
            agent: 'a',
            agentVersion: 1,
            provider: 'p',
            model: 'm',
            status: 'ok',
            reply: 'plain',
            usage: new AiUsageData(1, 1),
        );

        $assertionResult = (new AssertStructured(['title' => 'x']))
            ->evaluate(new EvalCase('c-1', 'in'), $plain);

        $this->assertFalse($assertionResult->passed);
        $this->assertStringContainsString('not structured', $assertionResult->message);
    }

    public function test_max_tokens_passes_within_the_ceiling(): void
    {
        $assertion = new AssertMaxTokens(totalTokens: 50);

        $result = $assertion->evaluate(new EvalCase('c-1', 'in'), $this->structuredResult([]));

        $this->assertTrue($result->passed);
        $this->assertSame('assert_max_tokens', $assertion->id());
    }

    public function test_max_tokens_fails_above_the_ceiling(): void
    {
        $fat = new AiExecutionResultData(
            runId: 'r-3',
            agent: 'a',
            agentVersion: 1,
            provider: 'p',
            model: 'm',
            status: 'ok',
            reply: 'x',
            usage: new AiUsageData(inputTokens: 10, outputTokens: 500, totalTokens: 510),
        );

        $result = (new AssertMaxTokens(totalTokens: 100))->evaluate(new EvalCase('c-1', 'in'), $fat);

        $this->assertFalse($result->passed);

        $outputOnly = (new AssertMaxTokens(outputTokens: 100))->evaluate(new EvalCase('c-1', 'in'), $fat);

        $this->assertFalse($outputOnly->passed, 'Output-only ceilings also bind.');
    }
}
