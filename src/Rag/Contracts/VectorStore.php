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
