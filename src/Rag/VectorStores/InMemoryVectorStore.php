<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Rag\VectorStores;

use HomeSide\AiAgents\Rag\Contracts\VectorStore;
use HomeSide\AiAgents\Rag\RagChunk;
use HomeSide\AiAgents\Rag\RagFilter;
use HomeSide\AiAgents\Rag\SearchHit;
use InvalidArgumentException;
use LogicException;

/**
 * In-memory VectorStore used by the package test suite.
 *
 * NOT a production driver: it exists to validate the shared conformance
 * suite itself and to serve tests that need a predictable store without
 * network or SQL. It implements the contract exactly as a real driver
 * must — including filter hygiene and deterministic tie-breaks — so any
 * conformance failure here means the suite (not a driver) is wrong.
 */
final class InMemoryVectorStore implements VectorStore
{
    /**
     * @var array<string, array{text: string, metadata: ?array<string, mixed>, vector: list<float>, fingerprint: ?string, collection: string, tenant: int|string|null, user: int|string|null, document: string, index: int}>
     */
    private array $rows = [];

    private int $seq = 0;

    public function upsert(RagFilter $filter, array $chunks): array
    {
        $ids = [];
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

        foreach ($documents as $document => $documentChunks) {
            // Idempotent per document within the filter's scope: re-upserting
            // document N replaces document N's rows only — real drivers
            // (pgvector, Qdrant) behave the same way. Drop once per document,
            // then insert every chunk of it.
            $this->dropInScope($filter, $document);

            foreach ($documentChunks as $chunk) {
                $vector = $chunk->vector ?? throw new LogicException('Embedded chunk lost its vector.');
                $fingerprint = $chunk->profileFingerprint ?? throw new LogicException('Embedded chunk lost its fingerprint.');

                $id = 'chunk-'.(++$this->seq);

                $ids[] = $id;

                $this->rows[$id] = [
                    'text' => $chunk->text,
                    'metadata' => $chunk->metadata,
                    'vector' => $vector,
                    'fingerprint' => $fingerprint,
                    'collection' => $filter->collection,
                    'tenant' => $filter->tenantId,
                    'user' => $filter->userId,
                    'document' => $chunk->documentKey,
                    'index' => $chunk->index,
                ];
            }
        }

        return $ids;
    }

    public function search(RagFilter $filter, array $queryVector, int $k, float $minScore): array
    {
        $hits = [];

        foreach ($this->rows as $id => $row) {
            if (! $this->matches($filter, $row)) {
                continue;
            }

            $hit = new SearchHit(
                new RagChunk(
                    documentKey: $row['document'],
                    index: $row['index'],
                    text: $row['text'],
                    metadata: $row['metadata'],
                    vector: $row['vector'],
                    profileFingerprint: $row['fingerprint'],
                    id: $id,
                ),
                self::similarity($queryVector, $row['vector']),
            );

            if ($hit->score >= $minScore) {
                $hits[] = $hit;
            }
        }

        usort(
            $hits,
            fn (SearchHit $a, SearchHit $b) => [$b->score, $a->chunk->documentKey, $a->chunk->index]
                <=> [$a->score, $b->chunk->documentKey, $b->chunk->index],
        );

        return array_slice($hits, 0, $k);
    }

    public function deleteByDocument(RagFilter $filter, string $documentKey): int
    {
        return $this->dropInScope($filter, $documentKey);
    }

    public function chunks(RagFilter $filter, int $limit = 100, ?string $afterDocumentKey = null, ?int $afterChunkIndex = null): array
    {
        $rows = [];

        foreach ($this->rows as $id => $row) {
            if (! $this->matches($filter, $row)) {
                continue;
            }

            if ($afterDocumentKey !== null) {
                $position = [$row['document'], $row['index']] <=> [$afterDocumentKey, $afterChunkIndex ?? -1];

                if ($position < 1) {
                    continue;
                }
            }

            $rows[] = $row + ['id' => $id];
        }

        usort($rows, fn (array $a, array $b) => [$a['document'], $a['index']] <=> [$b['document'], $b['index']]);

        return array_map(fn (array $row) => new RagChunk(
            documentKey: (string) $row['document'],
            index: (int) $row['index'],
            text: $row['text'],
            metadata: $row['metadata'],
            vector: null,
            profileFingerprint: $row['fingerprint'],
            id: $row['id'],
        ), array_slice($rows, 0, max(0, $limit)));
    }

    public function deleteAll(RagFilter $filter): int
    {
        $deleted = 0;

        foreach ($this->rows as $id => $row) {
            if ($this->matches($filter, $row)) {
                unset($this->rows[$id]);
                $deleted++;
            }
        }

        return $deleted;
    }

    /**
     * Cosine similarity, shared across drivers as the score semantics.
     *
     * @param  list<float>  $a
     * @param  list<float>  $b
     */
    public static function similarity(array $a, array $b): float
    {
        if (count($a) !== count($b)) {
            throw new LogicException('Vectors must have the same dimensions.');
        }

        $dot = 0.0;
        $normA = 0.0;
        $normB = 0.0;

        for ($i = 0, $n = count($a); $i < $n; $i++) {
            $dot += $a[$i] * $b[$i];
            $normA += $a[$i] * $a[$i];
            $normB += $b[$i] * $b[$i];
        }

        if ($normA === 0.0 || $normB === 0.0) {
            return 0.0;
        }

        return $dot / sqrt($normA * $normB);
    }

    /**
     * Drop every row of one document within the filter's scope.
     */
    private function dropInScope(RagFilter $filter, string $documentKey): int
    {
        $deleted = 0;

        foreach ($this->rows as $id => $row) {
            if ($row['document'] === $documentKey && $this->matches($filter, $row)) {
                unset($this->rows[$id]);
                $deleted++;
            }
        }

        return $deleted;
    }

    /**
     * Scope matcher every driver must be equivalent to.
     *
     * @param  array{tenant: int|string|null, user: int|string|null, collection: string}  $row
     */
    private function matches(RagFilter $filter, array $row): bool
    {
        if ($row['collection'] !== $filter->collection) {
            return false;
        }

        if ($filter->tenantId !== null && $row['tenant'] !== $filter->tenantId) {
            return false;
        }

        if ($filter->userId !== null && $row['user'] !== $filter->userId) {
            return false;
        }

        return true;
    }
}
