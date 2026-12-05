<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Rag\VectorStores;

use HomeSide\AiAgents\Rag\Contracts\VectorStore;
use HomeSide\AiAgents\Rag\RagChunk;
use HomeSide\AiAgents\Rag\RagFilter;
use HomeSide\AiAgents\Rag\SearchHit;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use RuntimeException;

/**
 * Pinecone-backed VectorStore (REST data plane).
 *
 * Pinecone namespaces map from RagFilter::collection; tenant/user scope
 * rides in vector metadata and maps to Pinecone metadata filters ($eq)
 * on every operation. Unlike Qdrant, the driver never creates the index:
 * the host provisions it (with its fixed dimension) and hands the data
 * plane host to this driver — an empty or missing namespace behaves as
 * zero points.
 *
 * Scores are Pinecone cosine similarity (higher is more relevant); no
 * rescaling, deterministic tie-breaks like every driver.
 */
final class PineconeVectorStore implements VectorStore
{
    public function __construct(
        private readonly string $host,
        private readonly string $apiKey,
        private readonly int $timeout = 15,
    ) {
        if ($host === '') {
            throw new InvalidArgumentException(
                'Pinecone requires the data plane host (e.g. my-index-abc123.svc.us-east1-aws.pinecone.io).',
            );
        }
    }

    public function upsert(RagFilter $filter, array $chunks): array
    {
        $namespace = $this->safeNamespace($filter->collection);

        $documents = [];
        $vectors = [];
        $ids = [];

        foreach ($chunks as $chunk) {
            if (! $chunk instanceof RagChunk) {
                throw new InvalidArgumentException('Upsert accepts RagChunk instances only.');
            }

            if ($chunk->vector === null || $chunk->profileFingerprint === null) {
                throw new InvalidArgumentException('Upsert requires embedded chunks (vector and profile fingerprint).');
            }

            $documents[$chunk->documentKey][] = $chunk;
        }

        foreach ($documents as $document => $documentChunks) {
            foreach ($documentChunks as $chunk) {
                $id = $this->deterministicId($filter, $chunk);

                $ids[] = $id;

                $vectors[] = [
                    'id' => $id,
                    'values' => array_map('floatval', $chunk->vector ?? throw new \LogicException('Embedded chunk lost its vector.')),
                    'metadata' => [
                        'document_key' => $chunk->documentKey,
                        'chunk_index' => $chunk->index,
                        'text' => $chunk->text,
                        'metadata' => $chunk->metadata,
                        'profile_fingerprint' => $chunk->profileFingerprint,
                        // Scope is metadata so filters enforce it
                        // server-side on query and delete.
                        'scope_tenant_id' => $filter->tenantId,
                        'scope_user_id' => $filter->userId,
                    ],
                ];
            }
        }

        $this->failOnError(
            $this->client()->post('/vectors/upsert', ['vectors' => $vectors, 'namespace' => $namespace]),
            'Pinecone upsert failed',
        );

        return $ids;
    }

    public function search(RagFilter $filter, array $queryVector, int $k, float $minScore): array
    {
        $response = $this->client()->post('/query', [
            'vector' => array_map('floatval', $queryVector),
            'topK' => $k,
            'namespace' => $this->safeNamespace($filter->collection),
            'filter' => $this->metadataFilter($filter),
            'includeMetadata' => true,
        ]);

        $this->failOnError($response, 'Pinecone query failed');

        $hits = [];

        foreach ($response->json('matches', []) as $match) {
            $score = (float) $match['score'];

            if ($score < $minScore) {
                continue;
            }

            $metadata = $match['metadata'] ?? [];

            $hits[] = new SearchHit(
                new RagChunk(
                    documentKey: (string) ($metadata['document_key'] ?? ''),
                    index: (int) ($metadata['chunk_index'] ?? 0),
                    text: (string) ($metadata['text'] ?? ''),
                    metadata: isset($metadata['metadata']) && is_array($metadata['metadata'])
                        ? $metadata['metadata']
                        : null,
                    profileFingerprint: isset($metadata['profile_fingerprint'])
                        ? (string) $metadata['profile_fingerprint']
                        : null,
                    id: (string) $match['id'],
                ),
                $score,
            );
        }

        // Pinecone already orders by score; enforce the deterministic
        // tie-break the contract promises.
        usort(
            $hits,
            fn (SearchHit $a, SearchHit $b) => [$b->score, $a->chunk->documentKey, $a->chunk->index]
                <=> [$a->score, $b->chunk->documentKey, $b->chunk->index],
        );

        return $hits;
    }

    public function deleteByDocument(RagFilter $filter, string $documentKey): int
    {
        $count = $this->countInScope($filter, ['document_key' => ['$eq' => $documentKey]]);

        if ($count === 0) {
            return 0;
        }

        $this->failOnError(
            $this->client()->post('/vectors/delete', [
                'namespace' => $this->safeNamespace($filter->collection),
                'filter' => array_merge($this->metadataFilter($filter), ['document_key' => ['$eq' => $documentKey]]),
            ]),
            'Pinecone delete failed',
        );

        return $count;
    }

    public function deleteAll(RagFilter $filter): int
    {
        $count = $this->countInScope($filter);

        if ($count === 0) {
            return 0;
        }

        $this->failOnError(
            $this->client()->post('/vectors/delete', [
                'namespace' => $this->safeNamespace($filter->collection),
                'filter' => $this->metadataFilter($filter),
            ]),
            'Pinecone delete failed',
        );

        return $count;
    }

    public function chunks(RagFilter $filter, int $limit = 100, ?string $afterDocumentKey = null, ?int $afterChunkIndex = null): array
    {
        $limit = max(0, $limit);

        if ($limit === 0) {
            return [];
        }

        $namespace = $this->safeNamespace($filter->collection);

        // Inventory, not retrieval: page ids (bounded walk), batch-fetch
        // metadata, then sort and cursor client-side. Pinecone's list
        // endpoint is scope-agnostic, so the metadata filter applies here
        // — scope rows never leave the client unfiltered, and deep
        // listings belong to the database-backed drivers.
        $ids = [];
        $token = null;

        for ($page = 0; $page < 25; $page++) {
            $body = array_filter([
                'namespace' => $namespace,
                'limit' => max($limit, 100),
                'paginationToken' => $token,
            ], fn ($value) => $value !== null);

            $list = $this->client()->post('/vectors/list', $body);
            $this->failOnError($list, 'Pinecone list failed');

            $ids = array_merge($ids, (array) $list->json('vectorIds', []));
            $token = $list->json('paginationToken');

            if ($token === null) {
                break;
            }
        }

        $ids = array_values(array_unique($ids));
        $chunks = [];

        foreach (array_chunk($ids, 100) as $batch) {
            $fetched = $this->client()->post('/vectors/fetch', ['namespace' => $namespace, 'ids' => $batch]);
            $this->failOnError($fetched, 'Pinecone fetch failed');

            foreach ($fetched->json('vectors', []) as $id => $vector) {
                $metadata = $vector['metadata'] ?? [];

                if (! $this->matchesMetadata($filter, $metadata)) {
                    continue;
                }

                $chunks[$id] = [
                    'id' => (string) $id,
                    'document' => (string) ($metadata['document_key'] ?? ''),
                    'index' => (int) ($metadata['chunk_index'] ?? 0),
                    'metadata' => $metadata,
                ];
            }
        }

        $all = array_values($chunks);
        usort($all, fn (array $a, array $b) => [$a['document'], $a['index']] <=> [$b['document'], $b['index']]);

        if ($afterDocumentKey !== null) {
            $all = array_values(array_filter($all, fn (array $chunk) => [$chunk['document'], $chunk['index']] > [$afterDocumentKey, $afterChunkIndex ?? -1]));
        }

        return array_map(fn (array $chunk) => new RagChunk(
            documentKey: $chunk['document'],
            index: $chunk['index'],
            text: (string) ($chunk['metadata']['text'] ?? ''),
            metadata: $chunk['metadata']['metadata'] ?? null,
            vector: null,
            profileFingerprint: isset($chunk['metadata']['profile_fingerprint'])
                ? (string) $chunk['metadata']['profile_fingerprint']
                : null,
            id: $chunk['id'],
        ), array_slice($all, 0, $limit));
    }

    /**
     * Deterministic chunk id: the same scope/document/chunk always maps
     * to the same id, so re-upserting a document replaces it — Pinecone
     * semantics give idempotency without a delete round trip.
     */
    private function deterministicId(RagFilter $filter, RagChunk $chunk): string
    {
        return 'rag-'.md5(implode('|', [
            $filter->collection,
            (string) $filter->tenantId,
            (string) $filter->userId,
            $chunk->documentKey,
            $chunk->index,
        ]));
    }

    /**
     * Scope metadata filter: null constraints do not narrow; set ones are
     * hard $eq conditions.
     *
     * @return array<string, array<string, mixed>>
     */
    private function metadataFilter(RagFilter $filter): array
    {
        $conditions = [];

        if ($filter->tenantId !== null) {
            $conditions['scope_tenant_id'] = ['$eq' => $filter->tenantId];
        }

        if ($filter->userId !== null) {
            $conditions['scope_user_id'] = ['$eq' => $filter->userId];
        }

        return $conditions;
    }

    /**
     * Scope metadata check client-side, mirroring {@see metadataFilter()}:
     * listing pages are unscoped on the wire, so scope applies here.
     *
     * @param  array<string, mixed>  $metadata
     */
    private function matchesMetadata(RagFilter $filter, array $metadata): bool
    {
        foreach ($this->metadataFilter($filter) as $key => $condition) {
            if (($metadata[$key] ?? null) !== $condition['$eq']) {
                return false;
            }
        }

        return true;
    }

    /**
     * Vector count in scope via describe_index_stats with filter; 0 for
     * unknown namespaces, which Pinecone treats as empty.
     *
     * @param  array<string, array<string, mixed>>|null  $extraCondition
     */
    private function countInScope(RagFilter $filter, ?array $extraCondition = null): int
    {
        $response = $this->client()->post('/describe_index_stats', [
            'filter' => $extraCondition === null
                ? $this->metadataFilter($filter)
                : array_merge($this->metadataFilter($filter), $extraCondition),
        ]);

        $this->failOnError($response, 'Pinecone stats failed');

        return (int) $response->json('namespaces.'.$filter->collection.'.vectorCount', 0);
    }

    /**
     * Namespaces are addressed by name; only safe characters pass.
     */
    private function safeNamespace(string $namespace): string
    {
        if ($namespace === '' || ! preg_match('/^[A-Za-z0-9_][A-Za-z0-9_.-]{0,251}$/', $namespace)) {
            throw new InvalidArgumentException(
                'Namespace (collection) must be 1-252 ASCII chars of A-Za-z0-9, _ . - (not starting with - or .).',
            );
        }

        return $namespace;
    }

    private function client(): PendingRequest
    {
        return Http::baseUrl('https://'.rtrim($this->host, '/'))
            ->timeout($this->timeout)
            ->acceptJson()
            ->withHeaders(['Api-Key' => $this->apiKey]);
    }

    private function failOnError(Response $response, string $context): void
    {
        if ($response->successful()) {
            return;
        }

        throw new RuntimeException(sprintf(
            '%s: Pinecone responded %d %s',
            $context,
            $response->status(),
            mb_substr($response->body(), 0, 500),
        ));
    }
}
