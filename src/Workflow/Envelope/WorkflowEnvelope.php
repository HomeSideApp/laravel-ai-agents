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
        /** @var array<string, mixed>|null Parallel branch states (fork/join). */
        public ?array $branches = null,
        /** @var array<string, int>|null Branch pointers. */
        public ?array $branchPointers = null,
        /** @var array<string, list<string>>|null Branch target lists. */
        public ?array $branchTargets = null,
        /** @var list<string>|null Join merge keys. */
        public ?array $branchMergeInto = null,
        public ?bool $branchNamespaced = null,
        /** @var string|null The branch node that paused the family with a wait. */
        public ?string $forkPauseNode = null,
        /** @var string|null The waiting branch key. */
        public ?string $forkPauseBranch = null,
        /** @var array{resume_key: string, prompt: string, options: array<string, mixed>, wake_at: ?string, wake_payload: mixed, ttl_seconds: ?int}|null Wait descriptor for the paused branch. */
        public ?array $forkPauseWait = null,
        /** @var array<string, array{reference: string, hash: string}>|null Branch states offloaded to a BranchStateStore (opaque reference + plaintext hash). */
        public ?array $branchExternal = null,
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

    /**
     * The same envelope pausing on a branch's wait (fork pause).
     *
     * @param  array{resume_key: string, prompt: string, options: array<string, mixed>, wake_at: ?string, wake_payload: mixed, ttl_seconds: ?int}  $wait
     */
    public function withForkPause(string $nodeKey, string $branchKey, array $wait): self
    {
        return new self(
            $this->schema,
            $this->state,
            $this->stepIndex,
            $this->wait,
            $this->nodeKey,
            $this->branches,
            $this->branchPointers,
            $this->branchTargets,
            $this->branchMergeInto,
            $this->branchNamespaced,
            $nodeKey,
            $branchKey,
            $wait,
            $this->branchExternal,
        );
    }

    /**
     * The same envelope with branch states offloaded: the listed branches
     * drop their inline state and carry store references instead.
     *
     * @param  array<string, array{reference: string, hash: string}>  $external
     * @param  list<string>  $offloadedBranchKeys
     */
    public function withExternalizedBranches(array $external, array $offloadedBranchKeys): self
    {
        $branches = $this->branches ?? [];
        $merged = array_merge($this->branchExternal ?? [], $external);

        foreach ($offloadedBranchKeys as $branchKey) {
            unset($branches[$branchKey]);
        }

        return new self(
            $this->schema,
            $this->state,
            $this->stepIndex,
            $this->wait,
            $this->nodeKey,
            $branches,
            $this->branchPointers,
            $this->branchTargets,
            $this->branchMergeInto,
            $this->branchNamespaced,
            $this->forkPauseNode,
            $this->forkPauseBranch,
            $this->forkPauseWait,
            $merged,
        );
    }

    /**
     * The same envelope carrying parallel branch execution state.
     *
     * @param  array<string, mixed>  $branchStates
     * @param  array<string, int>  $pointers
     * @param  array<string, list<string>>  $targets
     * @param  list<string>  $mergeInto
     */
    public function withBranches(array $branchStates, array $pointers, array $targets, array $mergeInto, bool $namespaced): self
    {
        return new self(
            $this->schema,
            $this->state,
            $this->stepIndex,
            $this->wait,
            $this->nodeKey,
            $branchStates,
            $pointers,
            $targets,
            $mergeInto,
            $namespaced,
        );
    }

    public function toJson(): string
    {
        return (string) json_encode([
            'schema' => self::SCHEMA,
            'state' => $this->state,
            'node_key' => $this->nodeKey,
            'step_index' => $this->stepIndex,
            'wait' => $this->wait,
            'branches' => $this->branches,
            'branch_pointers' => $this->branchPointers,
            'branch_targets' => $this->branchTargets,
            'branch_merge_into' => $this->branchMergeInto,
            'branch_namespaced' => $this->branchNamespaced,
            'fork_pause_node' => $this->forkPauseNode,
            'fork_pause_branch' => $this->forkPauseBranch,
            'fork_pause_wait' => $this->forkPauseWait,
            'branch_external' => $this->branchExternal,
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
            branches: isset($decoded['branches']) && is_array($decoded['branches']) ? $decoded['branches'] : null,
            branchPointers: isset($decoded['branch_pointers']) && is_array($decoded['branch_pointers']) ? $decoded['branch_pointers'] : null,
            branchTargets: isset($decoded['branch_targets']) && is_array($decoded['branch_targets']) ? $decoded['branch_targets'] : null,
            branchMergeInto: isset($decoded['branch_merge_into']) && is_array($decoded['branch_merge_into']) ? array_values($decoded['branch_merge_into']) : null,
            branchNamespaced: isset($decoded['branch_namespaced']) ? (bool) $decoded['branch_namespaced'] : null,
            forkPauseNode: isset($decoded['fork_pause_node']) ? (string) $decoded['fork_pause_node'] : null,
            forkPauseBranch: isset($decoded['fork_pause_branch']) ? (string) $decoded['fork_pause_branch'] : null,
            forkPauseWait: isset($decoded['fork_pause_wait']) && is_array($decoded['fork_pause_wait'])
                && isset($decoded['fork_pause_wait']['resume_key'], $decoded['fork_pause_wait']['prompt'])
                ? [
                    'resume_key' => (string) $decoded['fork_pause_wait']['resume_key'],
                    'prompt' => (string) $decoded['fork_pause_wait']['prompt'],
                    'options' => (array) ($decoded['fork_pause_wait']['options'] ?? []),
                    'wake_at' => isset($decoded['fork_pause_wait']['wake_at']) ? (string) $decoded['fork_pause_wait']['wake_at'] : null,
                    'wake_payload' => $decoded['fork_pause_wait']['wake_payload'] ?? null,
                    'ttl_seconds' => isset($decoded['fork_pause_wait']['ttl_seconds']) ? (int) $decoded['fork_pause_wait']['ttl_seconds'] : null,
                ]
                : null,
            branchExternal: isset($decoded['branch_external']) && is_array($decoded['branch_external'])
                ? array_filter(
                    array_map(
                        static fn ($entry): ?array => isset($entry['reference'], $entry['hash']) && is_array($entry)
                            ? ['reference' => (string) $entry['reference'], 'hash' => (string) $entry['hash']]
                            : null,
                        $decoded['branch_external'],
                    ),
                    static fn ($entry): bool => $entry !== null,
                )
                : null,
        );
    }
}
