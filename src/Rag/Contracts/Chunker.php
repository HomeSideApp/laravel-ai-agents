<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Rag\Contracts;

use HomeSide\AiAgents\Rag\RagChunk;
use HomeSide\AiAgents\Rag\RagDocument;

/**
 * Splits a document into ordered, self-contained chunks.
 *
 * Chunks inherit the document key and may enrich the document metadata
 * per chunk (page, heading, ...), but must not unset it. Chunk indices
 * are stable across identical documents: same text in, same chunk list
 * out — re-ingestion relies on this.
 */
interface Chunker
{
    /**
     * @return list<RagChunk> Chunks without vectors; RagIngestor embeds
     *                        and stamps them.
     */
    public function chunk(RagDocument $document): array;
}
