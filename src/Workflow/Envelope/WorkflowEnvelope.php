<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Workflow\Envelope;

use InvalidArgumentException;

/**
 * The run's persisted state document.
 *
 * Strict, schema-versioned shape; the serializer owns the format so the
 * storage column carries only what this class defines. State content is
 * user content: the content-mode policy (WorkflowStatePolicy) applies to
 * the serialized text before persistence.
 */
final readonly class WorkflowEnvelope
{
    public const SCHEMA = 1;

    public function __construct(
        public int $schema,
        /** @var array<string, mixed> */
        public array $state,
        public int $stepIndex,
        /** @var array{resume_key: string, prompt: string}|null */
        public ?array $wait = null,
        public ?string $nodeKey = null,
    ) {}

    /**
     * The same envelope pointing at a node (checkpoint pointer).
     */
    public function withStepIndex(string $nodeKey, int $stepIndex): self
    {
        return new self($this->schema, $this->state, $stepIndex, $this->wait, $nodeKey);
    }

    /**
     * The same envelope carrying an active wait (paused run).
     *
     * @param  array{resume_key: string, prompt: string}  $wait
     */
    public function withWait(array $wait): self
    {
        return new self($this->schema, $this->state, $this->stepIndex, $wait, $this->nodeKey);
    }

    public function toJson(): string
    {
        return (string) json_encode([
            'schema' => self::SCHEMA,
            'state' => $this->state,
            'node_key' => $this->nodeKey,
            'step_index' => $this->stepIndex,
            'wait' => $this->wait,
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    public static function fromJson(string $json): self
    {
        $decoded = json_decode($json, true);

        if (! is_array($decoded)) {
            throw new InvalidArgumentException('Workflow envelope: malformed JSON document.');
        }

        if (($decoded['schema'] ?? null) !== self::SCHEMA) {
            throw new InvalidArgumentException(sprintf(
                'Workflow envelope schema [%s] is unknown to this build.',
                json_encode($decoded['schema'] ?? null),
            ));
        }

        return new self(
            schema: self::SCHEMA,
            state: (array) ($decoded['state'] ?? []),
            stepIndex: (int) ($decoded['step_index'] ?? 0),
            wait: isset($decoded['wait']) && is_array($decoded['wait'])
                && isset($decoded['wait']['resume_key'], $decoded['wait']['prompt'])
                ? ['resume_key' => (string) $decoded['wait']['resume_key'], 'prompt' => (string) $decoded['wait']['prompt']]
                : null,
            nodeKey: isset($decoded['node_key']) ? (string) $decoded['node_key'] : null,
        );
    }
}
