<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Tests\Feature\Rag;

use HomeSide\AiAgents\Rag\Contracts\VectorStore;
use HomeSide\AiAgents\Rag\VectorStores\InMemoryVectorStore;

/**
 * Green baseline of the conformance suite against the in-memory reference
 * store. The suite itself ships with the package, so every real driver
 * test case reuses this baseline's expectations unchanged.
 */
final class InMemoryVectorStoreConformanceTest extends VectorStoreConformanceTestCase
{
    protected function makeStore(): VectorStore
    {
        return new InMemoryVectorStore;
    }
}
