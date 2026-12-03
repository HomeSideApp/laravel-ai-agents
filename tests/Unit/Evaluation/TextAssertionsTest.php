<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Tests\Unit\Evaluation;

use HomeSide\AiAgents\Evaluation\AssertionResult;
use HomeSide\AiAgents\Evaluation\EvalCase;
use HomeSide\AiAgents\Evaluation\Text\AssertContains;
use HomeSide\AiAgents\Evaluation\Text\AssertEquals;
use HomeSide\AiAgents\Evaluation\Text\AssertNotContains;
use HomeSide\AiAgents\Evaluation\Text\AssertRegex;
use HomeSide\AiAgents\Execution\AiExecutionResultData;
use HomeSide\AiAgents\Execution\AiUsageData;
use PHPUnit\Framework\TestCase as PHPUnitTestCase;

/**
 * Text assertions: pure logic over hydrated DTOs, unit-tested without the
 * app container (they never resolve configuration).
 */
final class TextAssertionsTest extends PHPUnitTestCase
{
    private AiExecutionResultData $result;

    protected function setUp(): void
    {
        $this->result = new AiExecutionResultData(
            runId: 'r-1',
            agent: 'test.agent',
            agentVersion: 1,
            provider: 'fake',
            model: 'fake-model',
            status: 'ok',
            reply: 'La receta lleva harina y leche, sin gluten.',
            usage: new AiUsageData(inputTokens: 10, outputTokens: 5),
        );
    }

    public function test_contains_passes_on_any_by_default(): void
    {
        $assertion = new AssertContains(['harina', 'azúcar']);

        $result = $assertion->evaluate(new EvalCase('c-1', 'in'), $this->result);

        $this->assertTrue($result->passed);
        $this->assertStringContainsString('harina', $result->message);
    }

    public function test_contains_strict_mode_requires_all(): void
    {
        $assertion = new AssertContains(['harina', 'azúcar'], requireAll: true);

        $result = $assertion->evaluate(new EvalCase('c-1', 'in'), $this->result);

        $this->assertFalse($result->passed);
    }

    public function test_contains_is_case_insensitive(): void
    {
        $assertion = new AssertContains(['SIN GLUTEN']);

        $this->assertTrue($assertion->evaluate(new EvalCase('c-1', 'in'), $this->result)->passed);
    }

    public function test_not_contains_fails_on_presence(): void
    {
        $assertion = new AssertNotContains(['harina']);

        $this->assertFalse($assertion->evaluate(new EvalCase('c-1', 'in'), $this->result)->passed);
        $this->assertSame('assert_not_contains', $assertion->id());
    }

    public function test_equals_matches_after_whitespace_normalization(): void
    {
        $reply = new AiExecutionResultData(
            runId: 'r-2',
            agent: 'test.agent',
            agentVersion: 1,
            provider: 'fake',
            model: 'fake',
            status: 'ok',
            reply: "Hola  mundo\n",
            usage: new AiUsageData(1, 1),
        );

        $assertion = new AssertEquals('hola mundo');

        $this->assertTrue($assertion->evaluate(new EvalCase('c-2', 'in'), $reply)->passed);
    }

    public function test_equals_can_be_exact(): void
    {
        $assertion = new AssertEquals('HOLA MUNDO', caseSensitive: true);

        $reply = new AiExecutionResultData(
            runId: 'r-3',
            agent: 'a',
            agentVersion: 1,
            provider: 'p',
            model: 'm',
            status: 'ok',
            reply: 'hola mundo',
            usage: new AiUsageData(1, 1),
        );

        $this->assertFalse($assertion->evaluate(new EvalCase('c-3', 'in'), $reply)->passed);
    }

    public function test_regex_matches_pattern(): void
    {
        $assertion = new AssertRegex('/sin gluten/ui');

        $this->assertTrue($assertion->evaluate(new EvalCase('c-4', 'in'), $this->result)->passed);

        $failing = new AssertRegex('/ternura/');
        $this->assertFalse($failing->evaluate(new EvalCase('c-4', 'in'), $this->result)->passed);
    }

    public function test_regex_rejects_invalid_pattern(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new AssertRegex('unclosed[');
    }

    public function test_assertion_result_helpers(): void
    {
        $pass = AssertionResult::pass('x', 'ok');

        $this->assertTrue($pass->passed);
        $this->assertNull($pass->score);
    }
}
