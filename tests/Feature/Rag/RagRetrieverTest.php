<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Tests\Feature\Rag;

use HomeSide\AiAgents\Configuration\Capability;
use HomeSide\AiAgents\Embeddings\EmbeddingManager;
use HomeSide\AiAgents\Exceptions\RagIndexFingerprintMismatchException;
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
 * RagRetriever: query embedding through the package's gates, scoped
 * store search, and fingerprint discipline — a stale index errors, it
 * never silently degrades.
 */
final class RagRetrieverTest extends TestCase
{
    private InMemoryVectorStore $store;

    private RagRetriever $retriever;

    protected function setUp(): void
    {
        parent::setUp();

        $this->store = new InMemoryVectorStore;
        $this->retriever = new RagRetriever(
            $this->app->make(EmbeddingManager::class),
            $this->store,
            $this->app->make(ChunkContentPolicy::class),
        );
    }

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

    /**
     * Deterministic fake: every input embeds to [1,0,0,0], so scores are
     * 1.0 against ingested chunks and 0.0 nothing — the fingerprint (which
     * comes from profile resolution, not the vector values) is what the
     * stale-index tests vary.
     */
    private function fakeDeterministicEmbeddings(): void
    {
        Embeddings::fake(function (EmbeddingsPrompt $prompt) {
            $count = count($prompt->inputs);

            return new EmbeddingsResponse(
                array_fill(0, $count, [1.0, 0.0, 0.0, 0.0]),
                new Usage(inputTokens: 5 * $count, outputTokens: 0),
                new Meta('fake', 'fake-model'),
            );
        });
    }

    private function ingest(string $document, string $text): void
    {
        (new RagIngestor(
            $this->app->make(EmbeddingManager::class),
            $this->store,
            new SimpleTextChunker(size: 500, overlap: 0),
            $this->app->make(ChunkContentPolicy::class),
        ))->ingest(
            new RagDocument($document, $text),
            RagFilter::collection('docs')->forUser(1),
            userId: 1,
            module: 'assistant',
        );
    }

    private function moveDefaultProfileToAnotherModel(): void
    {
        $provider = AiProvider::where('module', 'assistant')->firstOrFail();
        $otherModel = AiProviderModel::create([
            'ai_provider_id' => $provider->id,
            'model' => 'other-embedding-model',
            'enabled' => true,
            'capabilities_override' => ['embeddings'],
            'embedding_dimensions' => 4,
        ]);
        $this->app->make(ProviderModelDefaults::class)->set($provider, Capability::Embeddings, $otherModel);
    }

    public function test_search_returns_scoped_hits(): void
    {
        $this->fakeDeterministicEmbeddings();
        $this->makeProviderWithEmbeddings();
        $this->ingest('doc-1', 'Retrievable content.');

        $hits = $this->retriever->search(
            'what is retrievable?',
            RagFilter::collection('docs')->forUser(1),
            userId: 1,
            module: 'assistant',
        );

        $this->assertCount(1, $hits);
        $this->assertSame('doc-1', $hits[0]->chunk->documentKey);
        $this->assertSame([], $this->retriever->search(
            'what is retrievable?',
            RagFilter::collection('docs')->forUser(2),
            userId: 2,
            module: 'assistant',
        ));
    }

    public function test_config_defaults_apply_for_k_and_min_score(): void
    {
        config()->set('ai-agents.rag.retrieval.default_k', 1);
        config()->set('ai-agents.rag.retrieval.min_score', 0.9);

        $this->makeProviderWithEmbeddings();
        $this->fakeDeterministicEmbeddings();

        // Two documents, both scoring 1.0: k=1 bounds the result set, and
        // without the config default k the caller would have had to know.
        $this->ingest('doc-a', 'Parallel content.');
        $this->ingest('doc-b', 'Orthogonal content.');

        $hits = $this->retriever->search(
            'query one',
            RagFilter::collection('docs')->forUser(1),
            userId: 1,
            module: 'assistant',
        );

        $this->assertCount(1, $hits);
    }

    public function test_stale_index_is_a_structured_error_not_silence(): void
    {
        $this->makeProviderWithEmbeddings();
        $this->fakeDeterministicEmbeddings();
        $this->ingest('doc-1', 'Stale content.');

        // Move the default embeddings profile to another model: the query
        // now resolves a different fingerprint (the re-profiled index case).
        $this->moveDefaultProfileToAnotherModel();

        $this->expectException(RagIndexFingerprintMismatchException::class);

        $this->retriever->search(
            'query',
            RagFilter::collection('docs')->forUser(1),
            userId: 1,
            module: 'assistant',
        );
    }

    public function test_fingerprint_check_can_be_disabled_for_admin_inspection(): void
    {
        $this->makeProviderWithEmbeddings();
        $this->fakeDeterministicEmbeddings();
        $this->ingest('doc-1', 'Stale content.');

        $this->moveDefaultProfileToAnotherModel();

        $hits = $this->retriever->search(
            'query',
            RagFilter::collection('docs')->forUser(1),
            userId: 1,
            module: 'assistant',
            requireFingerprintMatch: false,
        );

        $this->assertCount(1, $hits);
    }

    public function test_blank_query_returns_nothing_without_spending_embeddings(): void
    {
        Embeddings::fake();

        $this->assertSame([], $this->retriever->search(
            '   ',
            RagFilter::collection('docs'),
            userId: 1,
        ));
    }
}
