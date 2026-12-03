<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Tests\Feature\Rag;

use HomeSide\AiAgents\Configuration\Capability;
use HomeSide\AiAgents\Embeddings\EmbeddingManager;
use HomeSide\AiAgents\Exceptions\NoEmbeddingProviderException;
use HomeSide\AiAgents\Models\AiProvider;
use HomeSide\AiAgents\Models\AiProviderModel;
use HomeSide\AiAgents\Providers\DynamicProviderRegistrar;
use HomeSide\AiAgents\Providers\ProviderModelDefaults;
use HomeSide\AiAgents\Rag\ChunkContentPolicy;
use HomeSide\AiAgents\Rag\Chunking\SimpleTextChunker;
use HomeSide\AiAgents\Rag\RagDocument;
use HomeSide\AiAgents\Rag\RagFilter;
use HomeSide\AiAgents\Rag\RagIngestor;
use HomeSide\AiAgents\Rag\RagRetriever;
use HomeSide\AiAgents\Rag\VectorStores\InMemoryVectorStore;
use HomeSide\AiAgents\Tests\TestCase;
use Laravel\Ai\Embeddings;
use Laravel\Ai\Prompts\EmbeddingsPrompt;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\Usage;
use Laravel\Ai\Responses\EmbeddingsResponse;

/**
 * RagIngestor: chunk -> embed (through the package's own resolution and
 * privacy gates) -> upsert, stamped with the profile fingerprint and
 * idempotent per document key.
 */
final class RagIngestorTest extends TestCase
{
    private const QUERY = [1.0, 0.0, 0.0, 0.0];

    private function makeProviderWithEmbeddings(string $model = 'text-embedding-3-small', int $dimensions = 4): void
    {
        $provider = AiProvider::createValidated([
            'name' => 'P'.uniqid(),
            'type' => 'openai',
            'base_url' => 'https://api.openai.com/v1',
            'model' => 'gpt-4o',
            'api_key' => 'sk-test-1234',
            'module' => 'assistant',
            'privacy_level' => 'cloud',
            'fallback_policy' => 'same_privacy_level',
            'scope' => 'global',
        ]);

        $embedding = AiProviderModel::create([
            'ai_provider_id' => $provider->id,
            'model' => $model,
            'enabled' => true,
            'capabilities_override' => ['embeddings'],
            'embedding_dimensions' => $dimensions,
        ]);

        $this->app->make(ProviderModelDefaults::class)->set($provider, Capability::Embeddings, $embedding);
        $this->app->make(DynamicProviderRegistrar::class)->register($provider);
    }

    private function ingestor(): RagIngestor
    {
        return new RagIngestor(
            $this->app->make(EmbeddingManager::class),
            new InMemoryVectorStore,
            new SimpleTextChunker(size: 120, overlap: 20),
            $this->app->make(ChunkContentPolicy::class),
        );
    }

    public function test_ingest_chunks_embeds_and_stamps_fingerprint(): void
    {
        Embeddings::fake(function (EmbeddingsPrompt $prompt) {
            $count = count($prompt->inputs);

            return new EmbeddingsResponse(
                array_fill(0, $count, [1.0, 0.0, 0.0, 0.0]),
                new Usage(inputTokens: 12 * $count, outputTokens: 0),
                new Meta('fake', 'fake-model'),
            );
        });
        $this->makeProviderWithEmbeddings(dimensions: 4);

        $store = new InMemoryVectorStore;
        $ingestor = new RagIngestor(
            $this->app->make(EmbeddingManager::class),
            $store,
            new SimpleTextChunker(size: 120, overlap: 20),
            $this->app->make(ChunkContentPolicy::class),
        );

        $result = $ingestor->ingest(
            new RagDocument('doc-1', str_repeat('Recipe instructions with plenty of words. ', 10)),
            RagFilter::collection('recipes')->forUser(1),
            userId: 1,
            module: 'assistant',
        );

        $this->assertGreaterThan(1, $result->chunkCount);
        $this->assertNotSame('', $result->profileFingerprint);
        $this->assertSame(4, $result->dimensions);
        $this->assertGreaterThan(0, $result->inputTokens);

        $hits = $store->search(RagFilter::collection('recipes')->forUser(1), self::QUERY, 100, -1.0);

        $this->assertGreaterThan(0, count($hits));

        foreach ($hits as $hit) {
            $this->assertSame('doc-1', $hit->chunk->documentKey);
            $this->assertSame($result->profileFingerprint, $hit->chunk->profileFingerprint);
        }
    }

    public function test_reingest_replaces_the_document_without_duplicates(): void
    {
        // Deterministic vectors: with the default random fake a query can
        // score under min_score by chance (suite-order dependent).
        Embeddings::fake(function (EmbeddingsPrompt $prompt) {
            $count = count($prompt->inputs);

            return new EmbeddingsResponse(
                array_fill(0, $count, [1.0, 0.0, 0.0, 0.0]),
                new Usage,
                new Meta('fake', 'fake-model'),
            );
        });
        $this->makeProviderWithEmbeddings();

        $store = new InMemoryVectorStore;
        $ingestor = new RagIngestor(
            $this->app->make(EmbeddingManager::class),
            $store,
            new SimpleTextChunker(size: 120, overlap: 20),
            $this->app->make(ChunkContentPolicy::class),
        );
        $filter = RagFilter::collection('docs')->forUser(2);

        $first = $ingestor->ingest(
            new RagDocument('doc-9', str_repeat('First version text. ', 10)),
            $filter,
            userId: 2,
            module: 'assistant',
        );
        $second = $ingestor->ingest(
            new RagDocument('doc-9', str_repeat('Second version text. ', 10)),
            $filter,
            userId: 2,
            module: 'assistant',
        );

        $this->assertSame($first->chunkCount, $second->chunkCount);

        $hits = $this->retriever($store)->search('query', $filter, userId: 2, module: 'assistant');

        $this->assertCount($second->chunkCount, $hits, 'Re-ingestion leaves no duplicates.');
        $this->assertStringContainsString('Second version', $hits[0]->chunk->text, 'The new text replaced the old.');
    }

    private function retriever(InMemoryVectorStore $store): RagRetriever
    {
        return new RagRetriever(
            $this->app->make(EmbeddingManager::class),
            $store,
            $this->app->make(ChunkContentPolicy::class),
        );
    }

    public function test_ingest_without_embeddings_provider_fails_loudly(): void
    {
        Embeddings::fake();

        $this->expectException(NoEmbeddingProviderException::class);

        $this->ingestor()->ingest(
            new RagDocument('doc-x', 'Some text.'),
            RagFilter::collection('docs'),
            userId: 3,
            module: 'unconfigured',
        );
    }

    public function test_empty_document_clears_stale_chunks(): void
    {
        Embeddings::fake();
        $this->makeProviderWithEmbeddings();

        $store = new InMemoryVectorStore;
        $ingestor = new RagIngestor(
            $this->app->make(EmbeddingManager::class),
            $store,
            new SimpleTextChunker(size: 120, overlap: 20),
            $this->app->make(ChunkContentPolicy::class),
        );
        $filter = RagFilter::collection('docs')->forUser(4);

        $first = $ingestor->ingest(
            new RagDocument('doc-10', str_repeat('Text to be cleared. ', 10)),
            $filter,
            userId: 4,
            module: 'assistant',
        );
        $this->assertGreaterThan(0, $first->chunkCount);

        $cleared = $ingestor->ingest(
            new RagDocument('doc-10', ''),
            $filter,
            userId: 4,
            module: 'assistant',
        );

        $this->assertSame(0, $cleared->chunkCount);
        $this->assertSame([], $store->search($filter, self::QUERY, 100, -1.0));
    }

    public function test_ingest_respects_scope_isolation(): void
    {
        Embeddings::fake();
        $this->makeProviderWithEmbeddings();

        $store = new InMemoryVectorStore;
        $ingestor = new RagIngestor(
            $this->app->make(EmbeddingManager::class),
            $store,
            new SimpleTextChunker(size: 500, overlap: 20),
            $this->app->make(ChunkContentPolicy::class),
        );

        $ingestor->ingest(
            new RagDocument('doc-11', 'Owner one document.'),
            RagFilter::collection('docs')->forUser(1),
            userId: 1,
            module: 'assistant',
        );

        $this->assertSame([], $store->search(RagFilter::collection('docs')->forUser(2), self::QUERY, 10, -1.0));
        $this->assertSame([], $store->search(RagFilter::collection('other'), self::QUERY, 10, -1.0));
    }
}
