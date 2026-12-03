<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Tests\Feature\Rag;

use HomeSide\AiAgents\Configuration\Capability;
use HomeSide\AiAgents\Embeddings\EmbeddingManager;
use HomeSide\AiAgents\Enums\ContentMode;
use HomeSide\AiAgents\Enums\PrivacyLevel;
use HomeSide\AiAgents\Models\AiProvider;
use HomeSide\AiAgents\Models\AiProviderModel;
use HomeSide\AiAgents\Privacy\UserContentCipher;
use HomeSide\AiAgents\Privacy\UserContentKeyManager;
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
 * Chunk text content-mode discipline: the host retention ceiling applies
 * to chunk text exactly like run content, before any store sees it, and
 * retrieval reverses what is reversible.
 */
final class RagChunkContentPolicyTest extends TestCase
{
    private InMemoryVectorStore $store;

    protected function setUp(): void
    {
        parent::setUp();

        $this->store = new InMemoryVectorStore;
    }

    private function makeProviderWithEmbeddings(string $privacy = 'cloud'): void
    {
        $provider = AiProvider::createValidated([
            'name' => 'P'.uniqid(),
            'type' => 'openai',
            'base_url' => 'https://api.openai.com/v1',
            'model' => 'gpt-4o',
            'api_key' => 'sk-test-1234',
            'module' => 'assistant',
            'privacy_level' => $privacy,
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

        $this->app->make(ProviderModelDefaults::class)->set($provider, Capability::Embeddings, $embedding);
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

    private function ingest(string $text, int $userId = 7): void
    {
        (new RagIngestor(
            $this->app->make(EmbeddingManager::class),
            $this->store,
            new SimpleTextChunker(size: 500, overlap: 0),
            $this->app->make(ChunkContentPolicy::class),
        ))->ingest(
            new RagDocument('doc-1', $text),
            RagFilter::collection('docs')->forUser($userId),
            userId: $userId,
            module: 'assistant',
        );
    }

    private function retriever(): RagRetriever
    {
        return new RagRetriever(
            $this->app->make(EmbeddingManager::class),
            $this->store,
            $this->app->make(ChunkContentPolicy::class),
        );
    }

    private function hitText(int|string $userId): string
    {
        $hits = $this->retriever()->search(
            'query',
            RagFilter::collection('docs')->forUser($userId),
            userId: $userId,
            module: 'assistant',
        );

        return $hits[0]->chunk->text;
    }

    public function test_default_ceiling_stores_encrypted_and_retrieval_decrypts(): void
    {
        config()->set('ai-agents.logging.retention.cloud', 'full');

        $this->makeProviderWithEmbeddings();
        $this->fakeDeterministicEmbeddings();
        $this->ingest('Sensitive recipe text.');

        $stored = $this->store->search(RagFilter::collection('docs')->forUser(7), [1.0, 0.0, 0.0, 0.0], 1, -1.0);

        $this->assertNotSame('Sensitive recipe text.', $stored[0]->chunk->text, 'No plaintext in the store.');
        $this->assertTrue(app(UserContentCipher::class)->isCiphertext($stored[0]->chunk->text));
        $this->assertSame('encrypted', $stored[0]->chunk->metadata['content_mode']);

        $this->assertSame(
            'Sensitive recipe text.',
            $this->hitText(7),
            'Retrieval decrypts transparently for the owning user.',
        );
    }

    public function test_redacted_ceiling_stores_only_digests(): void
    {
        config()->set('ai-agents.logging.retention.cloud', 'redacted');

        $this->makeProviderWithEmbeddings();
        $this->fakeDeterministicEmbeddings();
        $this->ingest('Sensitive recipe text.');

        $stored = $this->store->search(RagFilter::collection('docs')->forUser(7), [1.0, 0.0, 0.0, 0.0], 1, -1.0);

        $this->assertStringNotContainsString('recipe', strtolower($stored[0]->chunk->text));
        $this->assertSame('redacted', $stored[0]->chunk->metadata['content_mode']);
        $this->assertSame($stored[0]->chunk->text, $this->hitText(7), 'Digests are not decryptable.');
    }

    public function test_none_ceiling_stores_no_readable_text(): void
    {
        config()->set('ai-agents.logging.retention.cloud', 'none');

        $this->makeProviderWithEmbeddings();
        $this->fakeDeterministicEmbeddings();
        $this->ingest('Sensitive recipe text.');

        $stored = $this->store->search(RagFilter::collection('docs')->forUser(7), [1.0, 0.0, 0.0, 0.0], 1, -1.0);

        $this->assertSame('', $stored[0]->chunk->text);
        $this->assertSame('none', $stored[0]->chunk->metadata['content_mode']);
    }

    public function test_shredded_user_cannot_retrieve_encrypted_text(): void
    {
        config()->set('ai-agents.logging.retention.cloud', 'full');

        $this->makeProviderWithEmbeddings();
        $this->fakeDeterministicEmbeddings();
        $this->ingest('Sensitive recipe text.');

        app(UserContentKeyManager::class)->shred(7);

        $this->expectException(\RuntimeException::class);

        $this->hitText(7);
    }

    public function test_unknown_privacy_resolves_to_the_unknown_ceiling(): void
    {
        // The policy maps a missing profile privacy level to PrivacyLevel::Unknown,
        // so the host's 'unknown' ceiling governs — never a permissive default.
        config()->set('ai-agents.logging.retention.unknown', 'none');

        $policy = $this->app->make(ChunkContentPolicy::class);

        $this->assertSame(
            ContentMode::None,
            $policy->resolveMode(null),
        );

        config()->set('ai-agents.logging.retention.unknown', 'full');

        $this->assertSame(
            ContentMode::Encrypted,
            $policy->resolveMode(PrivacyLevel::Unknown),
        );
    }
}
