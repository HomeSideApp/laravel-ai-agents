<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Tests\Feature\Rag;

use HomeSide\AiAgents\Rag\Contracts\VectorStore;
use HomeSide\AiAgents\Rag\VectorStores\PineconeVectorStore;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * Pinecone conformance against a stateful HTTP fake with real cosine
 * scoring, mirroring the Qdrant approach: the suite exercises the wire
 * protocol (auth header, namespaces, metadata filters) end to end; the
 * real engine belongs to CI against the official container.
 */
final class PineconeVectorStoreConformanceTest extends VectorStoreConformanceTestCase
{
    private PineconeHttpFake $pinecone;

    protected function setUp(): void
    {
        parent::setUp();

        $this->pinecone = new PineconeHttpFake;

        Http::fake(fn (Request $request) => $this->pinecone->handle($request));
    }

    protected function makeStore(): VectorStore
    {
        return new PineconeVectorStore(
            host: 'test-index-abc123.svc.test.pinecone.io',
            apiKey: 'test-api-key',
        );
    }
}
