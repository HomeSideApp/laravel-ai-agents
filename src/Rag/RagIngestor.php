<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Rag;

use HomeSide\AiAgents\Embeddings\EmbeddingManager;
use HomeSide\AiAgents\Embeddings\EmbeddingRequestData;
use HomeSide\AiAgents\Enums\EmbeddingPurpose;
use HomeSide\AiAgents\Enums\PrivacyLevel;
use HomeSide\AiAgents\Rag\Contracts\Chunker;
use HomeSide\AiAgents\Rag\Contracts\VectorStore;

/**
 * The ingest pipeline: chunk a host document, embed the chunks through
 * EmbeddingManager (same privacy and tenancy gates as agents — ingest
 * never resolves providers itself) and upsert into the vector store.
 *
 * Idempotent per document key: re-ingesting a document replaces exactly
 * that document's chunks within the filter's scope, stamped with the
 * embedding profile fingerprint that produced them — the space identity
 * retrieval later refuses to mix. Chunk text follows the content-mode
 * policy (ChunkContentPolicy) before it reaches any store.
 */
final class RagIngestor
{
    public function __construct(
        private readonly EmbeddingManager $embeddings,
        private readonly VectorStore $store,
        private readonly Chunker $chunker,
        private readonly ChunkContentPolicy $contentPolicy,
    ) {}

    /**
     * @param  int|string  $userId  Owning user; stored as scope and
     *                              used for embedding profile resolution.
     * @param  int|string|null  $tenantId  Tenant scope, when tenancy applies.
     * @param  string  $module  Module for embedding provider resolution
     *                          (fallback_module when null/unresolvable).
     * @param  PrivacyLevel|null  $requiredPrivacyLevel  Propagated to the
     *                                                   embedding call: a
     *                                                   document that must
     *                                                   stay local never
     *                                                   reaches a cloud
     *                                                   embedder.
     * @param  string|null  $providerModelId  Pin a specific provider model;
     *                                        still resolved and validated.
     */
    public function ingest(
        RagDocument $document,
        RagFilter $filter,
        int|string $userId,
        int|string|null $tenantId = null,
        string $module = 'general',
        ?PrivacyLevel $requiredPrivacyLevel = null,
        ?string $providerModelId = null,
        EmbeddingPurpose $purpose = EmbeddingPurpose::Document,
    ): RagIngestResult {
        $chunks = $this->chunker->chunk($document);

        if ($chunks === []) {
            // An emptied document clears its stale chunks; deletion is part
            // of idempotency, not an optimisation.
            $this->store->deleteByDocument($filter, $document->key);

            return new RagIngestResult($document->key, 0, '', 0, 0, 0);
        }

        $result = $this->embeddings->embed(new EmbeddingRequestData(
            userId: $userId,
            tenantId: $tenantId,
            module: $module,
            inputs: array_map(fn (RagChunk $chunk) => $chunk->text, $chunks),
            providerModelId: $providerModelId,
            requiredPrivacyLevel: $requiredPrivacyLevel,
            purpose: $purpose,
        ));

        $fingerprint = $result->profile->fingerprint;

        // Content-mode discipline runs BEFORE the store: external vector
        // stores receive the transformed text, never a plaintext side
        // channel around the host's retention ceiling.
        $contentMode = $this->contentPolicy->resolveMode($result->profile->privacyLevel);

        $embedded = [];
        foreach ($chunks as $i => $chunk) {
            $embedded[] = $this->contentPolicy->apply(
                $chunk->embedded($result->embeddings[$i], $fingerprint),
                $contentMode,
                $userId,
            );
        }

        $ids = $this->store->upsert($filter, $embedded);

        return new RagIngestResult(
            documentKey: $document->key,
            chunkCount: count($ids),
            profileFingerprint: $fingerprint,
            dimensions: $result->dimensions,
            inputTokens: $result->usage['inputTokens'] ?? 0,
            outputTokens: $result->usage['outputTokens'] ?? 0,
            contentMode: $contentMode,
        );
    }
}
