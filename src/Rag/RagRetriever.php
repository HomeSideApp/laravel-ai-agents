<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Rag;

use HomeSide\AiAgents\Embeddings\EmbeddingManager;
use HomeSide\AiAgents\Embeddings\EmbeddingRequestData;
use HomeSide\AiAgents\Enums\EmbeddingPurpose;
use HomeSide\AiAgents\Enums\PrivacyLevel;
use HomeSide\AiAgents\Exceptions\RagIndexFingerprintMismatchException;
use HomeSide\AiAgents\Rag\Contracts\VectorStore as VectorStoreContract;

/**
 * The retrieval pipeline: embed a query through EmbeddingManager with
 * the agent's privacy requirement, search the store within scope and
 * verify the result came back in the same embedding space the query
 * used — a stale index (re-embedded documents, changed profile) is a
 * structured error, never silently degraded results.
 */
final class RagRetriever
{
    public function __construct(
        private readonly EmbeddingManager $embeddings,
        private readonly VectorStoreContract $store,
        private readonly ChunkContentPolicy $contentPolicy,
    ) {}

    /**
     * @param  int|string  $userId  Query owner (embedding resolution + scope).
     * @param  int|string|null  $tenantId  Tenant scope, when tenancy applies.
     * @param  string  $module  Module for embedding provider resolution.
     * @param  PrivacyLevel|null  $requiredPrivacyLevel  The agent's privacy
     *                                                   requirement, applied to
     *                                                   the query embedding.
     * @param  int|null  $k  Max hits; null uses config rag.retrieval.default_k.
     * @param  float|null  $minScore  Similarity floor; null uses
     *                                config rag.retrieval.min_score.
     * @param  string|null  $providerModelId  Pin the query embedding model;
     *                                        still resolved and validated.
     * @param  bool  $requireFingerprintMatch  Refuse hits stamped with a
     *                                         different profile fingerprint
     *                                         than the query's embedding
     *                                         space (default on; disable
     *                                         only for administrative
     *                                         inspection).
     * @return list<SearchHit>
     */
    public function search(
        string $query,
        RagFilter $filter,
        int|string $userId,
        int|string|null $tenantId = null,
        string $module = 'general',
        ?PrivacyLevel $requiredPrivacyLevel = null,
        ?int $k = null,
        ?float $minScore = null,
        ?string $providerModelId = null,
        bool $requireFingerprintMatch = true,
    ): array {
        if (trim($query) === '') {
            return [];
        }

        $k ??= (int) config('ai-agents.rag.retrieval.default_k', 6);
        $minScore ??= (float) config('ai-agents.rag.retrieval.min_score', 0.0);

        $result = $this->embeddings->embed(new EmbeddingRequestData(
            userId: $userId,
            tenantId: $tenantId,
            module: $module,
            inputs: [$query],
            providerModelId: $providerModelId,
            requiredPrivacyLevel: $requiredPrivacyLevel,
            purpose: EmbeddingPurpose::Query,
        ));

        $hits = $this->store->search($filter, $result->embeddings[0], $k, $minScore);

        // Content-mode discipline mirrors ingest: encrypted chunk text
        // decrypts with the querying user's key (scoped retrieval means
        // that is the owner); shredded users fail like shredded runs.
        $hits = array_map(
            fn (SearchHit $hit) => new SearchHit(
                $this->contentPolicy->reveal($hit->chunk, $userId),
                $hit->score,
            ),
            $hits,
        );

        if ($requireFingerprintMatch) {
            $fingerprint = $result->profile->fingerprint;

            foreach ($hits as $hit) {
                if ($hit->chunk->profileFingerprint !== $fingerprint) {
                    throw new RagIndexFingerprintMismatchException(sprintf(
                        'The index is embedded in a different space than the query (chunk %s: %s, query: %s). Re-ingest or re-index the affected documents.',
                        (string) $hit->chunk->id,
                        (string) $hit->chunk->profileFingerprint,
                        $fingerprint,
                    ));
                }
            }
        }

        return $hits;
    }
}
