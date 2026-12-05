<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Rag\Contracts;

use HomeSide\AiAgents\Rag\RagChunk;
use HomeSide\AiAgents\Rag\RagFilter;
use HomeSide\AiAgents\Rag\SearchHit;

/**
 * A persistence backend for embedded chunks.
 *
 * Implementations must honour every field of {@see RagFilter} on every
 * operation, include deletes: tenant and user scoping is a package
 * invariant, asserted by the shared conformance suite. A driver never
 * resolves providers or profiles itself — callers hand it chunks already
 * embedded and fingerprinted ({@see RagChunk::$profileFingerprint}).
 */
interface VectorStore
{
    /**
     * Insert or replace chunks, keeping collection scope from the filter.
     *
     * Implementations should batch network calls; ingest calls this once
     * per document. Must not silently create a second scope: the filter's
     * tenant/user constraints are part of the row identity, not an index
     * hint.
     *
     * @param  list<RagChunk>  $chunks  Each chunk carries its own vector and
     *                                  profile fingerprint; mixing chunks of
     *                                  different fingerprints in one call is
     *                                  a caller error, validated before upsert.
     * @return list<string> The assigned chunk ids, in input order.
     */
    public function upsert(RagFilter $filter, array $chunks): array;

    /**
     * Similarity search within the filter's scope only.
     *
     * @param  list<float>  $queryVector  Embedded with the profile whose
     *                                    fingerprint is stamped on the
     *                                    stored chunks; space identity is
     *                                    verified by the retriever, but a
     *                                    store MAY refuse queries whose
     *                                    fingerprint is absent from scope.
     * @param  int  $k  Maximum hits returned, before minScore filtering.
     * @param  float  $minScore  Similarity lower bound, inclusive (1.0
     *                           identical direction).
     * @return list<SearchHit> Ordered by score descending; ties broken
     *                         deterministically (document key, chunk index)
     *                         so pagination and tests stay stable.
     */
    public function search(RagFilter $filter, array $queryVector, int $k, float $minScore): array;

    /**
     * List the stored chunks of one scope for admin visibility.
     *
     * Inventory, not retrieval: results run document by document and index
     * by index, without vectors (search is the vector path) and without
     * exhausting deep pages eagerly. A scope with no rows returns []
     * exactly like an empty scope. Keyset cursoring keeps every page stable:
     * hand back the last chunk's document key and index for the next page.
     *
     * Text comes back exactly as the store holds it (ChunkContentPolicy
     * decides what that is), so listing is never a plaintext side channel.
     *
     * @param  RagFilter  $filter  Scope to list; constraints narrow exactly like search.
     * @param  int  $limit  Maximum chunks per page.
     * @param  string|null  $afterDocumentKey  Keyset: first document of the page.
     * @param  int|null  $afterChunkIndex  Keyset: first index inside that document.
     * @return list<RagChunk> Ordered by (document key, chunk index); chunk vectors are null.
     */
    public function chunks(RagFilter $filter, int $limit = 100, ?string $afterDocumentKey = null, ?int $afterChunkIndex = null): array;

    /**
     * Delete every chunk of one document within the filter's scope.
     *
     * @return int The number of chunks deleted.
     */
    public function deleteByDocument(RagFilter $filter, string $documentKey): int;

    /**
     * Delete every chunk within the filter's scope. A filter without
     * tenant/user constraints wipes exactly its collection; with a
     * tenant, only that tenant's rows.
     *
     * @return int The number of chunks deleted.
     */
    public function deleteAll(RagFilter $filter): int;
}
