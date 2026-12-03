<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Tests\Feature\Rag;

use HomeSide\AiAgents\Configuration\Capability;
use HomeSide\AiAgents\Context\ContextBuilder;
use HomeSide\AiAgents\Context\Providers\RagContextProvider;
use HomeSide\AiAgents\Embeddings\EmbeddingManager;
use HomeSide\AiAgents\Execution\AiExecutionContextData;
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
use HomeSide\AiAgents\Tests\Unit\Fixtures\DummyAgent;
use Laravel\Ai\Embeddings;
use Laravel\Ai\Prompts\EmbeddingsPrompt;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\Usage;
use Laravel\Ai\Responses\EmbeddingsResponse;

/**
 * RagContextProvider: retrieval as agent context. The agent declares the
 * 'rag' key; the provider searches its collections, scoped to the
 * executing user, and hands attributed snippets to the ContextBuilder.
 */
final class RagContextProviderTest extends TestCase
{
    private InMemoryVectorStore $store;

    protected function setUp(): void
    {
        parent::setUp();

        $this->store = new InMemoryVectorStore;
    }

    private function makeProviderWithEmbeddings(): void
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
            'model' => 'text-embedding-3-small',
            'enabled' => true,
            'capabilities_override' => ['embeddings'],
            'embedding_dimensions' => 4,
        ]);

        $this->app->make(ProviderModelDefaults::class)->set(
            $provider,
            Capability::Embeddings,
            $embedding,
        );
        $this->app->make(DynamicProviderRegistrar::class)->register($provider);
    }

    private function fakeDeterministicEmbeddings(): void
    {
        Embeddings::fake(function (EmbeddingsPrompt $prompt) {
            $count = count($prompt->inputs);

            return new EmbeddingsResponse(
                array_fill(0, $count, [1.0, 0.0, 0.0, 0.0]),
                new Usage,
                new Meta('fake', 'fake-model'),
            );
        });
    }

    private function retriever(): RagRetriever
    {
        return new RagRetriever(
            $this->app->make(EmbeddingManager::class),
            $this->store,
            $this->app->make(ChunkContentPolicy::class),
        );
    }

    private function ingest(): void
    {
        (new RagIngestor(
            $this->app->make(EmbeddingManager::class),
            $this->store,
            new SimpleTextChunker(size: 500, overlap: 0),
            $this->app->make(ChunkContentPolicy::class),
        ))->ingest(
            new RagDocument('recipe-42', 'The retrieval snippet content.'),
            RagFilter::collection('recipes')->forUser(1),
            userId: 1,
            module: 'assistant',
        );
    }

    private function context(array $extra = []): AiExecutionContextData
    {
        return new AiExecutionContextData(userId: 1, extra: $extra);
    }

    public function test_retrieves_attributed_snippets_for_the_query(): void
    {
        $this->fakeDeterministicEmbeddings();
        $this->makeProviderWithEmbeddings();
        $this->ingest();

        $agent = new DummyAgent;
        $agent->contextProvidersReturnValue = ['rag'];

        $provider = new RagContextProvider($this->retriever(), collections: 'recipes', module: 'assistant');
        $builder = new ContextBuilder([$provider]);

        $built = $builder->build($agent, $this->context(['rag_query' => 'retrieval snippet']));

        $this->assertArrayHasKey('rag', $built);
        $this->assertCount(1, $built['rag']);
        $this->assertSame('recipe-42', $built['rag'][0]['document']);
        $this->assertSame(0, $built['rag'][0]['chunk']);
        $this->assertSame('The retrieval snippet content.', $built['rag'][0]['text']);
        $this->assertGreaterThan(0.0, $built['rag'][0]['score']);
    }

    public function test_without_a_query_the_provider_yields_nothing(): void
    {
        $this->fakeDeterministicEmbeddings();
        $this->makeProviderWithEmbeddings();
        $this->ingest();

        $agent = new DummyAgent;
        $agent->contextProvidersReturnValue = ['rag'];

        $provider = new RagContextProvider($this->retriever(), collections: 'recipes', module: 'assistant');
        $built = (new ContextBuilder([$provider]))->build($agent, $this->context());

        $this->assertSame([], $built['rag']);
    }

    public function test_scope_follows_the_executing_user(): void
    {
        $this->fakeDeterministicEmbeddings();
        $this->makeProviderWithEmbeddings();
        $this->ingest();

        $agent = new DummyAgent;
        $agent->contextProvidersReturnValue = ['rag'];

        $provider = new RagContextProvider($this->retriever(), collections: 'recipes', module: 'assistant');
        $built = (new ContextBuilder([$provider]))->build(
            $agent,
            new AiExecutionContextData(userId: 2, extra: ['rag_query' => 'retrieval snippet']),
        );

        $this->assertSame([], $built['rag'], 'Another user never retrieves scoped documents.');
    }

    public function test_multiple_collections_are_searched_in_order(): void
    {
        $this->fakeDeterministicEmbeddings();
        $this->makeProviderWithEmbeddings();
        $this->ingest();

        $agent = new DummyAgent;
        $agent->contextProvidersReturnValue = ['rag'];

        $provider = new RagContextProvider($this->retriever(), collections: ['other', 'recipes'], module: 'assistant');
        $built = (new ContextBuilder([$provider]))->build(
            $agent,
            $this->context(['rag_query' => 'retrieval snippet']),
        );

        $this->assertCount(1, $built['rag'], 'The empty collection contributes nothing.');
        $this->assertSame('recipe-42', $built['rag'][0]['document']);
    }
}
