<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Rag;

use HomeSide\AiAgents\Enums\ContentMode;

/**
 * What one ingest run produced.
 */
final readonly class RagIngestResult
{
    public function __construct(
        public string $documentKey,
        public int $chunkCount,
        public string $profileFingerprint,
        public int $dimensions,
        public int $inputTokens,
        public int $outputTokens,
        public ContentMode $contentMode = ContentMode::Plain,
    ) {}
}
