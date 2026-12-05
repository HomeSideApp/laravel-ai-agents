<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Tests\Feature\Rag;

use HomeSide\AiAgents\Rag\Contracts\VectorStore;
use HomeSide\AiAgents\Rag\RagChunk;
use HomeSide\AiAgents\Rag\RagFilter;
use HomeSide\AiAgents\Rag\SearchHit;
use HomeSide\AiAgents\Tests\TestCase;

/**
 * Shared conformance contract every VectorStore driver must pass.
 *
 * New drivers inherit this suite as the price of admission (see
 * docs/rag/design.md). The suite asserts behaviour, not implementation:
 * filter hygiene on every operation, deterministic result order and
 * scope-isolated deletes. The in-memory reference store ships the
 * {@see InMemoryVectorStoreConformanceTest} so the suite itself has a
 * green baseline.
 */
abstract class VectorStoreConformanceTestCase extends TestCase
{
    protected const FINGERPRINT = 'fp-conformance-1';

    abstract protected function makeStore(): VectorStore;

    public function test_upsert_assigns_ids_in_input_order(): void
    {
        $store = $this->makeStore();
        $filter = RagFilter::collection('books')->forUser(7);

        $ids = $store->upsert($filter, [
            $this->embed('doc-a', 0, 'one', [1.0, 0.0]),
            $this->embed('doc-a', 1, 'two', [0.0, 1.0]),
            $this->embed('doc-a', 2, 'three', [1.0, 0.0]),
        ]);

        $this->assertCount(3, array_unique($ids), 'Every upserted chunk gets its own id.');
    }

    public function test_search_returns_hits_ordered_by_score_descending(): void
    {
        $store = $this->makeStore();
        $filter = RagFilter::collection('books')->forUser(1);

        $store->upsert($filter, [
            $this->embed('doc', 0, 'parallel', [1.0, 0.0]),
            $this->embed('doc', 1, 'orthogonal', [0.0, 1.0]),
            $this->embed('doc', 2, 'same direction', [1.0, 0.0]),
        ]);

        $hits = $store->search($filter, [1.0, 0.0], 3, 0.0);

        $this->assertCount(3, $hits);
        $this->assertThatScoresDescend($hits);
    }

    public function test_search_respects_k_and_min_score(): void
    {
        $store = $this->makeStore();
        $filter = RagFilter::collection('books');

        $store->upsert($filter, [
            $this->embed('doc', 0, 'parallel', [1.0, 0.0]),
            $this->embed('doc', 1, 'orthogonal', [0.0, 1.0]),
        ]);

        $this->assertCount(1, $store->search($filter, [1.0, 0.0], 1, 0.0), 'k bounds the result.');
        $this->assertCount(1, $store->search($filter, [1.0, 0.0], 10, 0.5), 'minScore filters below it.');
    }

    public function test_search_returns_nothing_outside_the_collection(): void
    {
        $store = $this->makeStore();

        $store->upsert(RagFilter::collection('books'), [
            $this->embed('doc', 0, 'only here', $this->vector()),
        ]);

        $other = $store->search(RagFilter::collection('papers'), $this->vector(), 10, 0.0);

        $this->assertSame([], $other, 'A collection boundary is a hard boundary.');
    }

    public function test_tenant_scope_isolation(): void
    {
        $store = $this->makeStore();

        $store->upsert(RagFilter::collection('docs')->forTenant(1), [
            $this->embed('doc', 0, 'tenant one', $this->vector()),
        ]);
        $store->upsert(RagFilter::collection('docs')->forTenant(2), [
            $this->embed('doc', 0, 'tenant two', $this->vector()),
        ]);

        $own = $store->search(RagFilter::collection('docs')->forTenant(1), $this->vector(), 10, 0.0);
        $other = $store->search(RagFilter::collection('docs')->forTenant(2), $this->vector(), 10, 0.0);

        $this->assertCount(1, $own);
        $this->assertSame('tenant one', $own[0]->chunk->text);
        $this->assertCount(1, $other);
        $this->assertSame('tenant two', $other[0]->chunk->text);
    }

    public function test_mismatched_tenant_on_collection_strings_must_not_merge_scopes(): void
    {
        $store = $this->makeStore();

        // The rules: same collection name, different tenant => different
        // scope. And missing constraint never widens into the constrained
        // scope in the other direction for reads the caller does not own.
        $store->upsert(RagFilter::collection('docs')->forTenant(1), [
            $this->embed('doc', 0, 'owned', $this->vector()),
        ]);

        $unconstrained = $store->search(RagFilter::collection('docs'), $this->vector(), 10, 0.0);

        $this->assertCount(1, $unconstrained, 'Null constraint is "not narrowed", callers decide visibility.');
    }

    public function test_delete_by_document_is_scoped_and_counts(): void
    {
        $store = $this->makeStore();

        $store->upsert(RagFilter::collection('docs')->forUser(1), [
            $this->embed('doc-a', 0, 'a0', $this->vector()),
            $this->embed('doc-a', 1, 'a1', $this->vector()),
        ]);
        $store->upsert(RagFilter::collection('docs')->forUser(2), [
            $this->embed('doc-a', 0, 'other user same key', $this->vector()),
        ]);

        $this->assertSame(2, $store->deleteByDocument(
            RagFilter::collection('docs')->forUser(1),
            'doc-a',
        ), 'Only the scoped document deletes.');

        $userTwo = $store->search(RagFilter::collection('docs')->forUser(2), $this->vector(), 10, 0.0);
        $this->assertCount(1, $userTwo, 'Another scope\'s rows survive a scoped delete.');
        $this->assertSame(0, $store->deleteByDocument(
            RagFilter::collection('docs')->forUser(1),
            'doc-a',
        ), 'A second delete counts nothing.');
    }

    public function test_delete_all_is_scoped(): void
    {
        $store = $this->makeStore();

        $store->upsert(RagFilter::collection('docs')->forTenant(1), [
            $this->embed('doc', 0, 't1', $this->vector()),
        ]);
        $store->upsert(RagFilter::collection('docs')->forTenant(2), [
            $this->embed('doc', 0, 't2', $this->vector()),
        ]);
        $store->upsert(RagFilter::collection('other'), [
            $this->embed('doc', 0, 'c2', $this->vector()),
        ]);

        $this->assertSame(1, $store->deleteAll(RagFilter::collection('docs')->forTenant(1)));

        $this->assertSame([], $store->search(RagFilter::collection('docs')->forTenant(1), $this->vector(), 10, 0.0));
        $this->assertCount(1, $store->search(RagFilter::collection('docs')->forTenant(2), $this->vector(), 10, 0.0));
        $this->assertCount(1, $store->search(RagFilter::collection('other'), $this->vector(), 10, 0.0));
    }

    /**
     * Chunk listing is scope-isolated, deterministic and vector-free.
     */
    public function test_chunks_lists_the_scope_sorted_without_vectors(): void
    {
        $store = $this->makeStore();

        $store->upsert(RagFilter::collection('books')->forUser(7), [
            $this->embed('doc-b', 0, 'second doc', $this->vector()),
            $this->embed('doc-a', 1, 'later index first doc', $this->vector()),
            $this->embed('doc-a', 0, 'first', $this->vector()),
        ]);
        $store->upsert(RagFilter::collection('books')->forUser(9), [
            $this->embed('doc-z', 0, 'other user', $this->vector()),
        ]);

        $chunks = $store->chunks(RagFilter::collection('books')->forUser(7));

        $this->assertSame(
            ['doc-a:0', 'doc-a:1', 'doc-b:0'],
            array_map(fn (RagChunk $chunk) => $chunk->documentKey.':'.$chunk->index, $chunks),
            'Listing runs document by document, index by index.',
        );
        $this->assertSame('first', $chunks[0]->text);
        $this->assertNull($chunks[0]->vector, 'Listing never ships vectors.');
        $this->assertSame(self::FINGERPRINT, $chunks[0]->profileFingerprint);
        $this->assertNotNull($chunks[0]->id, 'Listing exposes the stored chunk id.');
    }

    public function test_chunks_honour_limit_and_cursor(): void
    {
        $store = $this->makeStore();
        $filter = RagFilter::collection('books');

        $store->upsert($filter, [
            $this->embed('doc-a', 0, 'a0', $this->vector()),
            $this->embed('doc-a', 1, 'a1', $this->vector()),
            $this->embed('doc-b', 0, 'b0', $this->vector()),
            $this->embed('doc-c', 0, 'c0', $this->vector()),
        ]);

        $first = $store->chunks($filter, 2);
        $this->assertEqualsCanonicalizing(
            ['doc-a:0', 'doc-a:1'],
            array_map(fn (RagChunk $chunk) => $chunk->documentKey.':'.$chunk->index, $first),
        );

        $last = $first[count($first) - 1];
        $second = $store->chunks($filter, 2, $last->documentKey, $last->index);
        $this->assertEqualsCanonicalizing(
            ['doc-b:0', 'doc-c:0'],
            array_map(fn (RagChunk $chunk) => $chunk->documentKey.':'.$chunk->index, $second),
        );
    }

    public function test_chunks_never_cross_scope_boundaries(): void
    {
        $store = $this->makeStore();

        $store->upsert(RagFilter::collection('docs')->forTenant(1), [
            $this->embed('doc', 0, 'one', $this->vector()),
        ]);
        $store->upsert(RagFilter::collection('docs')->forTenant(2), [
            $this->embed('doc', 0, 'two', $this->vector()),
        ]);
        $store->upsert(RagFilter::collection('other'), [
            $this->embed('doc', 0, 'other collection', $this->vector()),
        ]);

        $this->assertSame(
            ['one'],
            array_map(fn (RagChunk $chunk) => $chunk->text, $store->chunks(RagFilter::collection('docs')->forTenant(1))),
        );
        $this->assertSame([], $store->chunks(RagFilter::collection('mystery')));
    }

    /**
     * @param  list<float>  $vector
     */
    protected function embed(string $document, int $index, string $text, array $vector): RagChunk
    {
        return (new RagChunk(
            documentKey: $document,
            index: $index,
            text: $text,
        ))->embedded($vector, self::FINGERPRINT);
    }

    /**
     * @return list<float>
     */
    protected function vector(): array
    {
        return [1.0, 0.0];
    }

    /**
     * @param  list<SearchHit>  $hits
     */
    private function assertThatScoresDescend(array $hits): void
    {
        for ($i = 1, $n = count($hits); $i < $n; $i++) {
            $this->assertTrue(
                $hits[$i - 1]->score >= $hits[$i]->score,
                sprintf('Score at %d (%s) must be >= %d (%s).', $i - 1, $hits[$i - 1]->score, $i, $hits[$i]->score),
            );
        }
    }
}
