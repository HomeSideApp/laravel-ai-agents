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
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use RuntimeException;

/**
 * Qdrant-backed VectorStore (HTTP REST).
 *
 * Qdrant collections are named after RagFilter::collection; scope
 * (tenant/user) lives in point payloads and maps to Qdrant payload
 * filters on every operation — collection isolation is physical, scope
 * isolation is enforced by filtering, asserted by the conformance suite.
 *
 * A collection is created on first use with a fixed dimension
 * (`dimensions` store option, required): Qdrant has no untyped vectors.
 * Scores are Qdrant cosine similarity (higher is more relevant), so no
 * rescaling happens; tie-breaks are deterministic like every driver.
 *
 * Endpoint privacy is checked against the agent's requiredPrivacyLevel
 * by the retriever using the store's declaredPrivacyLevel; this driver
 * accepts any configured base URL, and the same SSRF policy as providers
 * applies at the factory level.
 */
final class QdrantVectorStore implements VectorStore
{
    public function __construct(
        private readonly string $baseUrl = 'http://127.0.0.1:6333',
        private readonly ?string $apiKey = null,
        private readonly int $timeout = 15,
        private readonly ?int $dimensions = null,
    ) {}

    public function upsert(RagFilter $filter, array $chunks): array
    {
        $this->ensureCollection($filter->collection);

        $documents = [];
        $points = [];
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
            // Idempotent per document: replace this document's points only.
            $this->deleteByDocument($filter, $document);

            foreach ($documentChunks as $chunk) {
                $id = Str::uuid()->toString();

                $ids[] = $id;

                $points[] = [
                    'id' => $id,
                    'vector' => array_map('floatval', $chunk->vector ?? throw new LogicException('Embedded chunk lost its vector.')),
                    'payload' => [
                        'document_key' => $chunk->documentKey,
                        'chunk_index' => $chunk->index,
                        'text' => $chunk->text,
                        'metadata' => $chunk->metadata,
                        'profile_fingerprint' => $chunk->profileFingerprint,
                        // Scope is part of the payload so filters can
                        // enforce it server-side on search and delete.
                        'scope' => [
                            'collection' => $filter->collection,
                            'tenant_id' => $filter->tenantId,
                            'user_id' => $filter->userId,
                        ],
                    ],
                ];
            }
        }

        $response = $this->client()->put(
            '/collections/'.$this->safeCollection($filter->collection).'/points?wait=true',
            ['points' => $points],
        );

        $this->failOnError($response, 'Qdrant upsert failed');

        return $ids;
    }

    public function search(RagFilter $filter, array $queryVector, int $k, float $minScore): array
    {
        $this->ensureCollection($filter->collection);

        $response = $this->client()->post(
            '/collections/'.$this->safeCollection($filter->collection).'/points/search',
            [
                'vector' => array_map('floatval', $queryVector),
                'limit' => $k,
                'score_threshold' => $minScore,
                'with_payload' => true,
                // Scope filter: collection is the Qdrant collection, so
                // only tenant/user constraints translate here.
                'filter' => $this->payloadFilter($filter),
            ],
        );

        $this->failOnError($response, 'Qdrant search failed');

        $hits = [];

        foreach ($response->json('result', []) as $hit) {
            $payload = $hit['payload'] ?? [];

            $hits[] = new SearchHit(
                new RagChunk(
                    documentKey: (string) ($payload['document_key'] ?? ''),
                    index: (int) ($payload['chunk_index'] ?? 0),
                    text: (string) ($payload['text'] ?? ''),
                    metadata: $payload['metadata'] ?? null,
                    profileFingerprint: isset($payload['profile_fingerprint'])
                        ? (string) $payload['profile_fingerprint']
                        : null,
                    id: (string) $hit['id'],
                ),
                (float) $hit['score'],
            );
        }

        // Qdrant already orders by score; enforce the deterministic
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
        $count = $this->countMatching($filter, [
            'key' => 'document_key',
            'match' => ['value' => $documentKey],
        ]);

        if ($count === 0) {
            return 0;
        }

        $filterPayload = $this->payloadFilter($filter);
        $filterPayload['must'][] = ['key' => 'document_key', 'match' => ['value' => $documentKey]];

        $response = $this->client()->post(
            '/collections/'.$this->safeCollection($filter->collection).'/points/delete?wait=true',
            ['filter' => $filterPayload],
        );

        $this->failOnError($response, 'Qdrant delete failed');

        return $count;
    }

    public function deleteAll(RagFilter $filter): int
    {
        $count = $this->countMatching($filter);

        if ($count === 0) {
            return 0;
        }

        $response = $this->client()->post(
            '/collections/'.$this->safeCollection($filter->collection).'/points/delete?wait=true',
            ['filter' => $this->payloadFilter($filter)],
        );

        $this->failOnError($response, 'Qdrant delete failed');

        return $count;
    }

    public function chunks(RagFilter $filter, int $limit = 100, ?string $afterDocumentKey = null, ?int $afterChunkIndex = null): array
    {
        $limit = max(0, $limit);

        if ($limit === 0) {
            return [];
        }

        // Inventory, not retrieval: walk scroll pages (bounded), then sort
        // and cursor client-side. The walk cap keeps a runaway index from
        // turning one admin request into an unbounded scan; deep listings
        // belong to the database-backed drivers.
        $points = [];
        $offset = null;
        $pageLimit = max($limit, 100);

        for ($page = 0; $page < 25; $page++) {
            $body = array_filter([
                'filter' => $this->payloadFilter($filter),
                'limit' => $pageLimit,
                'with_payload' => true,
                'offset' => $offset,
            ], fn ($value) => $value !== null);

            $response = $this->client()->post(
                '/collections/'.$this->safeCollection($filter->collection).'/points/scroll',
                $body,
            );

            $this->failOnError($response, 'Qdrant scroll failed');

            foreach ($response->json('result.points', []) as $point) {
                $points[] = ['id' => (string) ($point['id'] ?? ''), 'payload' => $point['payload'] ?? []];
            }

            $offset = $response->json('result.next_page_offset');

            if ($offset === null) {
                break;
            }
        }

        // Qdrant makes no pagination-order promise: sort here so every
        // page of the keyset contract stays deterministic.
        usort($points, fn (array $a, array $b) => [(string) ($a['payload']['document_key'] ?? ''), (int) ($a['payload']['chunk_index'] ?? 0)]
                <=> [(string) ($b['payload']['document_key'] ?? ''), (int) ($b['payload']['chunk_index'] ?? 0)]);

        if ($afterDocumentKey !== null) {
            $points = array_values(array_filter($points, function (array $point) use ($afterDocumentKey, $afterChunkIndex): bool {
                return [(string) ($point['payload']['document_key'] ?? ''), (int) ($point['payload']['chunk_index'] ?? 0)]
                    > [$afterDocumentKey, $afterChunkIndex ?? -1];
            }));
        }

        return array_map(fn (array $point) => new RagChunk(
            documentKey: (string) ($point['payload']['document_key'] ?? ''),
            index: (int) ($point['payload']['chunk_index'] ?? 0),
            text: (string) ($point['payload']['text'] ?? ''),
            metadata: $point['payload']['metadata'] ?? null,
            vector: null,
            profileFingerprint: isset($point['payload']['profile_fingerprint'])
                ? (string) $point['payload']['profile_fingerprint']
                : null,
            id: $point['id'],
        ), array_slice($points, 0, $limit));
    }

    /**
     * Scope payload filter: a null constraint is not narrowed; a set one
     * is a hard must.
     *
     * @return array{must: list<array<string, mixed>>}
     */
    private function payloadFilter(RagFilter $filter): array
    {
        $must = [];

        if ($filter->tenantId !== null) {
            $must[] = ['key' => 'scope.tenant_id', 'match' => ['value' => $filter->tenantId]];
        }

        if ($filter->userId !== null) {
            $must[] = ['key' => 'scope.user_id', 'match' => ['value' => $filter->userId]];
        }

        return ['must' => $must];
    }

    /**
     * @param  array{key: string, match: array{value: mixed}}|null  $extraCondition
     * @return int Number of points in scope (used as the delete count).
     */
    private function countMatching(RagFilter $filter, ?array $extraCondition = null): int
    {
        $filterPayload = $this->payloadFilter($filter);

        if ($extraCondition !== null) {
            $filterPayload['must'][] = $extraCondition;
        }

        $response = $this->client()->post(
            '/collections/'.$this->safeCollection($filter->collection).'/points/count',
            ['filter' => $filterPayload, 'exact' => true],
        );

        $this->failOnError($response, 'Qdrant count failed');

        return (int) $response->json('result.count', 0);
    }

    private function ensureCollection(string $collection): void
    {
        if ($this->dimensions === null) {
            throw new RuntimeException(
                'Qdrant requires fixed vector dimensions: set the dimensions option on the qdrant store.',
            );
        }

        $collectionPath = $this->safeCollection($collection);

        $response = $this->client()->get('/collections/'.$collectionPath);

        if ($response->status() === 404) {
            $created = $this->client()->put('/collections/'.$collectionPath, [
                'vectors' => ['size' => $this->dimensions, 'distance' => 'Cosine'],
            ]);

            $this->failOnError($created, 'Qdrant collection creation failed');

            return;
        }

        $this->failOnError($response, 'Qdrant collection lookup failed');
    }

    /**
     * Collections are addressed by name; only safe characters pass.
     */
    private function safeCollection(string $collection): string
    {
        if ($collection === '' || ! preg_match('/^[A-Za-z0-9_][A-Za-z0-9_-]{0,127}$/', $collection)) {
            throw new InvalidArgumentException(
                'Collection names must be 1-128 chars of A-Za-z0-9, _ and - (not starting with -).',
            );
        }

        return $collection;
    }

    private function client(): PendingRequest
    {
        $client = Http::baseUrl(rtrim($this->baseUrl, '/'))
            ->timeout($this->timeout)
            ->acceptJson();

        if ($this->apiKey !== null) {
            $client = $client->withToken($this->apiKey);
        }

        return $client;
    }

    private function failOnError(Response $response, string $context): void
    {
        if ($response->successful()) {
            return;
        }

        throw new RuntimeException(sprintf(
            '%s: Qdrant responded %d %s',
            $context,
            $response->status(),
            mb_substr($response->body(), 0, 500),
        ));
    }
}
