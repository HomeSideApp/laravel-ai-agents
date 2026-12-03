<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Rag;

/**
 * A retrieved chunk with its similarity score.
 *
 * Scores are cosine distance converted to similarity (higher is more
 * relevant, 1.0 == identical direction) consistently across drivers, so
 * callers and thresholds never depend on the backend's native scale.
 */
final readonly class SearchHit
{
    public function __construct(
        public RagChunk $chunk,
        public float $score,
    ) {}
}
