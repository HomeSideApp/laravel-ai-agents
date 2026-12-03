<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Context\Providers;

use HomeSide\AiAgents\Context\ContextProvider;
use HomeSide\AiAgents\Enums\PrivacyLevel;
use HomeSide\AiAgents\Execution\AiExecutionContextData;
use HomeSide\AiAgents\Rag\RagFilter;
use HomeSide\AiAgents\Rag\RagRetriever;
use InvalidArgumentException;

/**
 * Context provider: retrieved document snippets (RAG).
 *
 * Agent declares the 'rag' key via contextProviders(); construction
 * declares WHICH collections to search and the retrieval budget. The
 * query comes from the execution context's extra bag under 'rag_query'
 * (AiAgentManager and hosts set it from the user message); without one
 * the provider yields nothing — it never invents a query.
 *
 * Retrieval goes through RagRetriever, so the agent's privacy
 * requirement applies to the query embedding and chunk text arrives
 * already content-mode-revealed. Hits keep their document key and score
 * so the model can attribute snippets, and the host can audit them.
 */
class RagContextProvider implements ContextProvider
{
    /**
     * @param  string|list<string>  $collections  Collection names to search,
     *                                            in order; first hit wins
     *                                            the budget per collection
     *                                            (k applies per collection).
     * @param  int|null  $k  Max hits per collection; null uses config.
     * @param  float|null  $minScore  Similarity floor; null uses config.
     * @param  string  $module  Module for embedding provider resolution.
     * @param  PrivacyLevel|null  $requiredPrivacyLevel  The agent's privacy
     *                                                   requirement; usually
     *                                                   passed by the host
     *                                                   from the agent.
     */
    public function __construct(
        private readonly RagRetriever $retriever,
        private readonly string|array $collections = ['default'],
        private readonly ?int $k = null,
        private readonly ?float $minScore = null,
        private readonly string $module = 'general',
        private readonly ?PrivacyLevel $requiredPrivacyLevel = null,
    ) {
        $collections = (array) $collections;

        if ($collections === []) {
            throw new InvalidArgumentException('RagContextProvider needs at least one collection.');
        }
    }

    public function key(): string
    {
        return 'rag';
    }

    public function provide(AiExecutionContextData $context): array
    {
        $query = trim((string) ($context->extra['rag_query'] ?? ''));

        if ($query === '') {
            return ['key' => $this->key(), 'data' => []];
        }

        $hits = [];

        foreach ((array) $this->collections as $collection) {
            $filter = (new RagFilter($collection))
                ->forUser($context->userId);

            if ($context->tenantId !== null) {
                $filter = $filter->forTenant($context->tenantId);
            }

            foreach ($this->retriever->search(
                $query,
                $filter,
                userId: $context->userId,
                tenantId: $context->tenantId,
                module: $this->module,
                requiredPrivacyLevel: $this->requiredPrivacyLevel,
                k: $this->k,
                minScore: $this->minScore,
            ) as $hit) {
                $hits[] = [
                    'document' => $hit->chunk->documentKey,
                    'chunk' => $hit->chunk->index,
                    'text' => $hit->chunk->text,
                    'score' => $hit->score,
                ];
            }
        }

        return [
            'key' => $this->key(),
            'data' => $hits,
        ];
    }
}
