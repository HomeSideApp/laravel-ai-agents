<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Evaluation\Agent;

use HomeSide\AiAgents\AiAgentManager;
use HomeSide\AiAgents\Enums\PrivacyLevel;
use HomeSide\AiAgents\Evaluation\AssertionResult;
use HomeSide\AiAgents\Evaluation\Contracts\Assertion;
use HomeSide\AiAgents\Evaluation\EvalCase;
use HomeSide\AiAgents\Execution\AiExecutionContextData;
use HomeSide\AiAgents\Execution\AiExecutionResultData;
use InvalidArgumentException;

/**
 * LLM-based rubric judge.
 *
 * Scores a reply against an explicit rubric: the judge agent (an explicit
 * class registered under its own key — never an implicit judge) receives
 * input, reply and rubric, and answers with a 0..1 score plus a reason.
 * The recorded judge execution is a real agent run through the manager,
 * so privacy gates and recording apply unchanged.
 *
 * Unparseable judges fail the case: a judge that cannot answer is not a
 * pass, and never silently scores zero that could hide a model problem.
 */
final readonly class JudgeAssertion implements Assertion
{
    public const ID = 'assert_judge';

    public function __construct(
        private AiAgentManager $manager,
        private string $judgeAgentKey,
        private string $rubric,
        private float $threshold = 0.7,
        private string $module = 'evals',
        private ?PrivacyLevel $requiredPrivacyLevel = null,
    ) {
        if ($threshold < 0.0 || $threshold > 1.0) {
            throw new InvalidArgumentException('Judge threshold must be within 0..1.');
        }
    }

    public function id(): string
    {
        return self::ID;
    }

    public function evaluate(EvalCase $case, AiExecutionResultData $result): AssertionResult
    {
        $prompt = <<<PROMPT
        You are a strict evaluator. Score the reply against the rubric.

        Rubric: {$this->rubric}

        User input: {$case->input}
        Reply: {$result->reply}

        Answer with ONLY a JSON object: {"score": <number 0..1>, "reason": "<short explanation>"}
        PROMPT;

        if ($this->requiredPrivacyLevel !== null && $this->requiredPrivacyLevel === PrivacyLevel::Local) {
            throw new InvalidArgumentException(
                sprintf('Judge agent [%s] requires a local provider; the evals judge does not support local-only judges (module [%s]).', $this->judgeAgentKey, $this->module),
            );
        }

        $judgeResult = $this->manager->run(
            agentKey: $this->judgeAgentKey,
            context: new AiExecutionContextData(userId: 0),
            userMessage: $prompt,
        );

        $scored = self::parseScore($judgeResult->reply);

        if ($scored === null) {
            return new AssertionResult(
                self::ID,
                false,
                'Judge reply unparseable or out of range: '.mb_substr(trim($judgeResult->reply), 0, 200),
                metadata: ['judge' => $judgeResult->reply],
            );
        }

        [$score, $reason] = $scored;

        $passed = $score >= $this->threshold;

        return new AssertionResult(
            self::ID,
            $passed,
            $passed
                ? sprintf('Judge score %.2f >= threshold %.2f.', $score, $this->threshold)
                : sprintf('Judge score %.2f below threshold %.2f. Reason: %s', $score, $this->threshold, $reason),
            score: $score,
            metadata: ['reason' => $reason],
        );
    }

    /**
     * @return null|array{0: float, 1: string} Parsed score and reason.
     */
    private static function parseScore(string $reply): ?array
    {
        $decoded = json_decode(trim($reply), true);

        if (! is_array($decoded) || ! isset($decoded['score'])) {
            return null;
        }

        $score = is_numeric($decoded['score']) ? (float) $decoded['score'] : null;

        if ($score === null || $score < 0.0 || $score > 1.0) {
            return null;
        }

        return [$score, (string) ($decoded['reason'] ?? '')];
    }
}
