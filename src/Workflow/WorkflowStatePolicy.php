<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Workflow;

use HomeSide\AiAgents\Enums\ContentMode;
use HomeSide\AiAgents\Enums\PrivacyLevel;
use HomeSide\AiAgents\Execution\RunContentRedactor;
use HomeSide\AiAgents\Privacy\UserContentCipher;
use HomeSide\AiAgents\Privacy\UserContentKeyManager;
use RuntimeException;

/**
 * Content-mode discipline for serialized workflow state.
 *
 * Same rules as run content and RAG chunks — the host's retention ceiling
 * via RunContentRedactor, the owner's DEK for ciphertext. The engine
 * applies the policy before persistence; crypto-shredding a user
 * invalidates their workflow state exactly like their runs.
 */
final readonly class WorkflowStatePolicy
{
    public function __construct(
        private RunContentRedactor $redactor,
        private UserContentCipher $cipher,
        private UserContentKeyManager $keys,
    ) {}

    /**
     * Resolve the storage mode for one run's state (ingest-like system
     * action: no consent flow, ciphertext is the permissive default).
     */
    public function resolveMode(?PrivacyLevel $level): ContentMode
    {
        return $this->redactor->resolveMode($level ?? PrivacyLevel::Unknown, userConsented: false);
    }

    /**
     * Transform the serialized envelope per the resolved mode.
     */
    public function apply(string $serialized, int|string $userId, ContentMode $mode): ?string
    {
        return match ($mode) {
            ContentMode::None => null,
            ContentMode::Redacted => (string) $this->redactor->retainWithMode($serialized, $mode),
            ContentMode::Encrypted => $this->cipher->encrypt($serialized, $this->keys->keyFor($userId)),
            ContentMode::Plain => $serialized,
        };
    }

    /**
     * Reverse the stored form back to the serialized envelope.
     */
    public function reveal(?string $stored, int|string $userId): string
    {
        if ($stored === null || $stored === '') {
            return '';
        }

        if (! $this->cipher->isCiphertext($stored)) {
            return $stored;
        }

        try {
            return $this->cipher->decrypt($stored, $this->keys->keyFor($userId));
        } catch (\Throwable $e) {
            throw new RuntimeException('Workflow state is unreadable (shredded or foreign user).', previous: $e);
        }
    }
}
