<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Tests\Feature\Rag;

use HomeSide\AiAgents\Rag\Contracts\VectorStore;
use HomeSide\AiAgents\Rag\VectorStores\QdrantVectorStore;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * Qdrant conformance against a stateful HTTP fake.
 *
 * The fake emulates the Qdrant REST surface this driver uses (collections
 * lookup/create, point upsert, cosine search, count, delete-by-filter)
 * with real cosine scoring, so the suite's scoring, ordering and filter
 * hygiene expectations are exercised end-to-end through HTTP. Qdrant's
 * real engine is exercised in CI against the official container; here we
 * own the protocol, which is what the driver can actually get wrong.
 */
final class QdrantVectorStoreConformanceTest extends VectorStoreConformanceTestCase
{
    private QdrantHttpFake $qdrant;

    protected function setUp(): void
    {
        parent::setUp();

        // One stateful fake per test, shared by every request the driver
        // makes during the test.
        $this->qdrant = new QdrantHttpFake;

        Http::fake(fn (Request $request) => $this->qdrant->handle($request));
    }

    protected function makeStore(): VectorStore
    {
        return new QdrantVectorStore(
            baseUrl: 'http://qdrant.test',
            dimensions: 2,
        );
    }
}
