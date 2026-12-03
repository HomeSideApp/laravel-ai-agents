<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Rag;

/**
 * One ordered piece of a {@see RagDocument}.
 *
 * A chunk is produced by a Chunker with text only; RagIngestor fills
 * {@see $vector} and {@see $profileFingerprint} — the fingerprint of the
 * embedding space the vector lives in — before a VectorStore persists it.
 * {@see $id} is assigned by the store on upsert and echoes back.
 */
final readonly class RagChunk
{
    /**
     * @param  array<string, mixed>|null  $metadata
     * @param  list<float>|null  $vector
     */
    public function __construct(
        public string $documentKey,
        public int $index,
        public string $text,
        public ?array $metadata = null,
        public ?array $vector = null,
        public ?string $profileFingerprint = null,
        public ?string $id = null,
    ) {}

    /**
     * The chunk, stamped with the embedding space it was embedded in.
     *
     * @param  list<float>  $vector
     */
    public function embedded(array $vector, string $profileFingerprint): self
    {
        return new self(
            $this->documentKey,
            $this->index,
            $this->text,
            $this->metadata,
            $vector,
            $profileFingerprint,
            $this->id,
        );
    }
}
