<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Rag\VectorStores;

use HomeSide\AiAgents\Rag\Contracts\VectorStore;
use HomeSide\AiAgents\Rag\RagChunk;
use HomeSide\AiAgents\Rag\RagFilter;
use HomeSide\AiAgents\Rag\SearchHit;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

/**
 * pgvector-backed VectorStore (Postgres + the pgvector extension).
 *
 * Scope hygiene follows the package invariant: collection, tenant and
 * user constraints from {@see RagFilter} apply to every operation,
 * including deletes. Rows are keyed by (collection, user, document,
 * chunk index) — the same document key under two users is two documents.
 *
 * Vectors persist as pgvector literals; scores normalise to cosine
 * similarity (1 - cosine distance) so thresholds are backend-agnostic.
 * Ties break deterministically by (document, chunk index), matching the
 * conformance suite.
 */
final class PgVectorVectorStore implements VectorStore
{
    public function __construct(
        private readonly ?string $connection = null,
    ) {}

    public function upsert(RagFilter $filter, array $chunks): array
    {
        $documents = [];

        foreach ($chunks as $chunk) {
            if (! $chunk instanceof RagChunk) {
                throw new InvalidArgumentException('Upsert accepts RagChunk instances only.');
            }

            if ($chunk->vector === null || $chunk->profileFingerprint === null) {
                throw new InvalidArgumentException('Upsert requires embedded chunks (vector and profile fingerprint).');
            }

            $documents[$chunk->documentKey][] = $chunk;
        }

        return $this->connection()->transaction(function () use ($filter, $documents): array {
            // Idempotent per document: replacing document N only ever
            // touches document N, within the filter's scope.
            foreach (array_keys($documents) as $document) {
                $this->deleteByDocument($filter, $document);
            }

            $ids = [];

            foreach ($documents as $document => $documentChunks) {
                foreach ($documentChunks as $chunk) {
                    $id = Str::uuid()->toString();

                    $ids[] = $id;

                    $this->query()->insert([
                        'id' => $id,
                        'collection' => $filter->collection,
                        'user_id' => $filter->userId,
                        'tenant_id' => $filter->tenantId,
                        'document_key' => $chunk->documentKey,
                        'chunk_index' => $chunk->index,
                        'text' => $chunk->text,
                        'metadata' => $chunk->metadata === null ? null : json_encode($chunk->metadata, JSON_THROW_ON_ERROR),
                        'vector' => self::toLiteral($chunk->vector ?? throw new LogicException('Embedded chunk lost its vector.')),
                        'profile_fingerprint' => $chunk->profileFingerprint,
                    ]);
                }
            }

            return $ids;
        });
    }

    public function search(RagFilter $filter, array $queryVector, int $k, float $minScore): array
    {
        $literal = self::toLiteral($queryVector);

        $rows = $this->query()
            ->select('id', 'document_key', 'chunk_index', 'text', 'metadata', 'profile_fingerprint')
            ->selectRaw('1 - (vector <=> ?::vector) as score', [$literal])
            ->where('collection', $filter->collection)
            ->when($filter->tenantId !== null, fn ($query) => $query->where('tenant_id', $filter->tenantId))
            ->when($filter->userId !== null, fn ($query) => $query->where('user_id', $filter->userId))
            ->orderByRaw('vector <=> ?::vector ASC', [$literal])
            ->orderBy('document_key')
            ->orderBy('chunk_index')
            ->limit($k)
            ->get();

        $hits = [];

        foreach ($rows as $row) {
            $score = (float) $row->score;

            if ($score < $minScore) {
                continue;
            }

            $hits[] = new SearchHit(
                new RagChunk(
                    documentKey: (string) $row->document_key,
                    index: (int) $row->chunk_index,
                    text: (string) $row->text,
                    metadata: $row->metadata === null ? null : json_decode((string) $row->metadata, true),
                    profileFingerprint: (string) $row->profile_fingerprint,
                    id: (string) $row->id,
                ),
                $score,
            );
        }

        return $hits;
    }

    public function deleteByDocument(RagFilter $filter, string $documentKey): int
    {
        return $this->scopedQuery($filter)
            ->where('document_key', $documentKey)
            ->delete();
    }

    public function deleteAll(RagFilter $filter): int
    {
        return $this->scopedQuery($filter)->delete();
    }

    public function chunks(RagFilter $filter, int $limit = 100, ?string $afterDocumentKey = null, ?int $afterChunkIndex = null): array
    {
        $limit = max(0, $limit);

        if ($limit === 0) {
            return [];
        }

        $query = $this->scopedQuery($filter)
            ->select('id', 'document_key', 'chunk_index', 'text', 'metadata', 'profile_fingerprint');

        // Keyset pagination on (document_key, chunk_index): a later page
        // never shifts when documents are inserted or deleted mid-run.
        if ($afterDocumentKey !== null) {
            $query = $query->where(function ($cursor) use ($afterDocumentKey, $afterChunkIndex): void {
                $cursor->where('document_key', '>', $afterDocumentKey)
                    ->orWhere(function ($inside) use ($afterDocumentKey, $afterChunkIndex): void {
                        $inside->where('document_key', '=', $afterDocumentKey)
                            ->where('chunk_index', '>', $afterChunkIndex ?? -1);
                    });
            });
        }

        $rows = $query
            ->orderBy('document_key')
            ->orderBy('chunk_index')
            ->limit($limit)
            ->get();

        return array_values($rows->map(fn ($row) => new RagChunk(
            documentKey: (string) $row->document_key,
            index: (int) $row->chunk_index,
            text: (string) $row->text,
            metadata: $row->metadata === null ? null : json_decode((string) $row->metadata, true),
            vector: null,
            profileFingerprint: (string) $row->profile_fingerprint,
            id: (string) $row->id,
        ))->all());
    }

    /**
     * A pgvector literal: '[0.25,-1.0,...]'.
     *
     * @param  list<float>  $vector
     */
    public static function toLiteral(array $vector): string
    {
        $parts = [];

        foreach ($vector as $component) {
            if (! is_int($component) && ! is_float($component)) {
                throw new InvalidArgumentException('Vector components must be numeric.');
            }

            $parts[] = sprintf('%.12g', $component);
        }

        return '['.implode(',', $parts).']';
    }

    /**
     * A pgvector literal back to its components.
     *
     * @return list<float>
     */
    public static function fromLiteral(string $literal): array
    {
        $trimmed = trim($literal, " \t\n\r[]");

        if ($trimmed === '') {
            return [];
        }

        return array_map('floatval', explode(',', $trimmed));
    }

    /**
     * The table query with scope applied. Null constraints do not narrow;
     * a set constraint is a hard filter.
     */
    private function scopedQuery(RagFilter $filter): Builder
    {
        return $this->query()
            ->where('collection', $filter->collection)
            ->when($filter->tenantId !== null, fn ($query) => $query->where('tenant_id', $filter->tenantId))
            ->when($filter->userId !== null, fn ($query) => $query->where('user_id', $filter->userId));
    }

    /**
     * @return Builder
     */
    private function query()
    {
        return $this->connection()->table('ai_rag_chunks');
    }

    /**
     * Resolve the configured connection (or the default) eagerly so a
     * missing/misconfigured pgvector database fails loudly at the first
     * operation, not deep inside a request.
     */
    private function connection(): Connection
    {
        return DB::connection($this->connection);
    }
}
