<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Rag;

use HomeSide\AiAgents\Enums\ContentMode;
use HomeSide\AiAgents\Enums\PrivacyLevel;
use HomeSide\AiAgents\Execution\RunContentRedactor;
use HomeSide\AiAgents\Privacy\UserContentCipher;
use HomeSide\AiAgents\Privacy\UserContentKeyManager;

/**
 * Content-mode discipline for stored chunk text.
 *
 * Chunk text is user content and follows the same rules as run content:
 * the host ceiling (config ai-agents.logging.retention) decides how much
 * text may persist for the embedding provider's privacy level, resolved
 * with the same RunContentRedactor the runs use — the policies can never
 * drift apart. The transform happens BEFORE the text reaches any store,
 * so an external vector store (Qdrant, Pinecone) can never become a
 * plaintext side channel that bypasses the ceiling.
 *
 * Metadata carries the mode (key `content_mode`), which is how retrieval
 * knows to decrypt; encrypted text is envelope ciphertext under the
 * owning user's DEK, so crypto-shredding a user invalidates their chunk
 * text exactly like their run content.
 */
final class ChunkContentPolicy
{
    public const MODE_KEY = 'content_mode';

    public function __construct(
        private readonly RunContentRedactor $redactor,
        private readonly UserContentCipher $cipher,
        private readonly UserContentKeyManager $keys,
    ) {}

    /**
     * Resolve the chunk content mode from the embedding provider's
     * privacy level. Ingest is a system action: there is no user consent
     * flow, so under a permissive ceiling text is stored encrypted.
     */
    public function resolveMode(?PrivacyLevel $level): ContentMode
    {
        return $this->redactor->resolveMode($level ?? PrivacyLevel::Unknown, userConsented: false);
    }

    /**
     * Apply the mode to a chunk, stamping the mode into its metadata.
     *
     * None keeps the chunk (its vector stays retrievable; references
     * survive) but stores no readable text.
     */
    public function apply(RagChunk $chunk, ContentMode $mode, int|string $userId): RagChunk
    {
        $metadata = $chunk->metadata ?? [];
        $metadata[self::MODE_KEY] = $mode->value;

        $text = match ($mode) {
            ContentMode::Plain => $chunk->text,
            ContentMode::Encrypted => $this->cipher->encrypt($chunk->text, $this->keys->keyFor($userId)),
            ContentMode::Redacted => (string) $this->redactor->retainWithMode($chunk->text, $mode),
            ContentMode::None => '',
        };

        return new RagChunk(
            documentKey: $chunk->documentKey,
            index: $chunk->index,
            text: $text,
            metadata: $metadata,
            vector: $chunk->vector,
            profileFingerprint: $chunk->profileFingerprint,
            id: $chunk->id,
        );
    }

    /**
     * Reverse the stored form back to readable text where the mode allows.
     *
     * Encrypted chunk text decrypts with the querying user's key: scoped
     * retrieval guarantees that is the owner; shredded users fail exactly
     * like shredded run content.
     */
    public function reveal(RagChunk $chunk, int|string $userId): RagChunk
    {
        $mode = ContentMode::tryFrom(
            (string) ($chunk->metadata[self::MODE_KEY] ?? ContentMode::Plain->value),
        ) ?? ContentMode::Plain;

        if ($mode !== ContentMode::Encrypted) {
            return $chunk;
        }

        return new RagChunk(
            documentKey: $chunk->documentKey,
            index: $chunk->index,
            text: $this->cipher->decrypt($chunk->text, $this->keys->keyFor($userId)),
            metadata: $chunk->metadata,
            vector: $chunk->vector,
            profileFingerprint: $chunk->profileFingerprint,
            id: $chunk->id,
        );
    }
}
