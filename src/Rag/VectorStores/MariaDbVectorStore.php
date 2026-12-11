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
use RuntimeException;

/**
 * MariaDB VECTOR-backed VectorStore (MariaDB 11.7+, VECTOR type + cosine).
 *
 * Scope hygiene follows the package invariant (collection, tenant, user
 * constraints on every operation). Vectors persist via VEC_FromText
 * literals; scores normalise to cosine similarity (1 - VEC_DISTANCE_COSINE)
 * so thresholds stay backend-agnostic. Ties break deterministically like
 * every driver.
 *
 * MariaDB's VECTOR column REQUIRES a fixed dimension (no untyped vectors):
 * the migration creates the column only when the dimensions option is set,
 * and this driver refuses to work without it.
 */
final class MariaDbVectorStore implements VectorStore
{
    public function __construct(
        private readonly int $dimensions,
        private readonly ?string $connection = null,
    ) {
        if ($dimensions < 1) {
            throw new InvalidArgumentException('MariaDB VECTOR requires a positive fixed dimension.');
        }
    }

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
            $ids = [];

            foreach ($documents as $document => $documentChunks) {
                // Idempotent per document within the filter scope.
                $this->deleteByDocument($filter, $document);

                foreach ($documentChunks as $chunk) {
                    $vector = $chunk->vector ?? throw new LogicException('Embedded chunk lost its vector.');

                    if (count($vector) !== $this->dimensions) {
                        throw new RuntimeException(sprintf(
                            'Vector dimension mismatch: MariaDB store is fixed at %d, got %d.',
                            $this->dimensions,
                            count($vector),
                        ));
                    }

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
                        // MariaDB VECTOR binds through VEC_FROMTEXT, not a
                        // plain string parameter. The literal is PDO-quoted
                        // inline (a raw expression carries no bindings).
                        // @phpstan-ignore-next-line argument.type (PDO quote returns a safe SQL string literal)
                        'vector' => $this->connection()->raw(sprintf(
                            'VEC_FROMTEXT(%s)',
                            $this->connection()->getPdo()->quote(self::toLiteral($vector)),
                        )),
                        'profile_fingerprint' => $chunk->profileFingerprint,
                    ]);
                }
            }

            return $ids;
        });
    }

    public function search(RagFilter $filter, array $queryVector, int $k, float $minScore): array
    {
        if (count($queryVector) !== $this->dimensions) {
            throw new RuntimeException(sprintf(
                'Vector dimension mismatch: MariaDB store is fixed at %d, got %d.',
                $this->dimensions,
                count($queryVector),
            ));
        }

        $literal = self::toLiteral($queryVector);

        // Scores normalise to similarity: 1 - cosine distance. Order by
        // the distance ascending (closest first), break ties like the pg
        // driver, then filter by minScore on the normalised scale.
        $rows = $this->query()
            ->select('id', 'document_key', 'chunk_index', 'text', 'metadata', 'profile_fingerprint')
            ->selectRaw('VEC_DISTANCE_COSINE(VEC_FROMTEXT(?), `vector`) as distance', [$literal])
            ->where('collection', $filter->collection)
            ->when($filter->tenantId !== null, fn ($query) => $query->where('tenant_id', $filter->tenantId))
            ->when($filter->userId !== null, fn ($query) => $query->where('user_id', $filter->userId))
            ->orderByRaw('VEC_DISTANCE_COSINE(VEC_FROMTEXT(?), `vector`) ASC', [$literal])
            ->orderBy('document_key')
            ->orderBy('chunk_index')
            ->limit($k)
            ->get();

        $hits = [];

        foreach ($rows as $row) {
            $score = 1.0 - (float) $row->distance;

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
        return $this->scopedQuery($filter)->where('document_key', $documentKey)->delete();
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
     * A MariaDB VEC_FromText literal: '[0.25,-1.0,...]'.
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

    private function connection(): Connection
    {
        return DB::connection($this->connection);
    }
}
