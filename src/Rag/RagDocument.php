<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Rag;

/**
 * A host-supplied document entering the RAG pipeline.
 *
 * The package never loads or parses documents itself: reading disks,
 * extracting PDFs or fetching URLs stays the host's concern. A
 * {@see self} carries text that is already extracted, plus a stable
 * {@see $key} the host controls — the pipeline is idempotent per key,
 * so re-ingesting the same document replaces only its own chunks.
 */
final readonly class RagDocument
{
    /**
     * @param  array<string, mixed>|null  $metadata
     */
    public function __construct(
        public string $key,
        public string $text,
        public ?array $metadata = null,
    ) {}
}
