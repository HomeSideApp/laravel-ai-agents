<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Tests\Feature\Rag;

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * A stateful in-memory emulation of the Pinecone data-plane endpoints the
 * driver uses (describe_index_stats, vectors/upsert, query, vectors/
 * delete) with real cosine scoring semantics, so conformance exercises
 * the wire protocol end to end. NOT a Pinecone replacement.
 */
final class PineconeHttpFake
{
    /**
     * @var array<string, list<array{id: string, values: list<float>, metadata: array<string, mixed>}>>
     */
    private array $namespaces = [];

    public function handle(Request $request): PromiseInterface
    {
        $method = $request->method();
        $path = parse_url($request->url(), PHP_URL_PATH) ?? '';
        $body = $request->data() ?: [];

        $respond = fn (array $json, int $status = 200) => Http::response($json, $status);

        // POST /describe_index_stats
        if ($method === 'POST' && $path === '/describe_index_stats') {
            $counts = [];

            foreach ($this->namespaces as $namespace => $points) {
                $counts[$namespace] = ['vectorCount' => count($this->filtered($points, $body['filter'] ?? []))];
            }

            return $respond(['namespaces' => $counts]);
        }

        // POST /vectors/upsert
        if ($method === 'POST' && $path === '/vectors/upsert') {
            $namespace = (string) ($body['namespace'] ?? '');
            $this->namespaces[$namespace] ??= [];

            foreach ($body['vectors'] ?? [] as $vector) {
                // Pinecone replaces vectors with the same id.
                $this->namespaces[$namespace] = array_values(array_filter(
                    $this->namespaces[$namespace],
                    fn ($existing) => $existing['id'] !== $vector['id'],
                ));

                $this->namespaces[$namespace][] = $vector;
            }

            return $respond(['upsertedCount' => count($body['vectors'] ?? [])]);
        }

        // POST /query
        if ($method === 'POST' && $path === '/query') {
            $matches = [];

            foreach ($this->filtered($this->namespaces[$body['namespace'] ?? ''] ?? [], $body['filter'] ?? []) as $point) {
                $score = self::cosine($body['vector'], $point['values']);

                if ($score >= 0.0) {
                    $matches[] = ['id' => $point['id'], 'score' => $score, 'metadata' => $point['metadata']];
                }
            }

            usort($matches, fn ($a, $b) => $b['score'] <=> $a['score']);
            $matches = array_slice($matches, 0, (int) ($body['topK'] ?? 10));

            return $respond(['matches' => $matches]);
        }

        // POST /vectors/list — paginated vector ids per namespace
        if ($method === 'POST' && $path === '/vectors/list') {
            $namespace = (string) ($body['namespace'] ?? '');
            $points = $this->namespaces[$namespace] ?? [];
            $ids = array_map(fn ($point) => $point['id'], $points);

            $limit = (int) ($body['limit'] ?? 100);
            $offset = (int) ($body['paginationToken'] ?? 0);
            $ids = array_slice($ids, $offset, $limit);
            $next = $offset + $limit < count($this->namespaces[$namespace] ?? []) ? (string) ($offset + $limit) : null;

            $result = ['vectorIds' => $ids];

            if ($next !== null) {
                $result['paginationToken'] = $next;
            }

            return $respond($result);
        }

        // POST /vectors/fetch — batch metadata by ids
        if ($method === 'POST' && $path === '/vectors/fetch') {
            $namespace = (string) ($body['namespace'] ?? '');
            $wanted = array_flip((array) ($body['ids'] ?? []));
            $vectors = [];

            foreach ($this->namespaces[$namespace] ?? [] as $point) {
                if (isset($wanted[$point['id']])) {
                    $vectors[$point['id']] = ['id' => $point['id'], 'metadata' => $point['metadata']];
                }
            }

            return $respond(['vectors' => $vectors]);
        }

        // POST /vectors/delete
        if ($method === 'POST' && $path === '/vectors/delete') {
            $namespace = (string) ($body['namespace'] ?? '');

            if (! empty($body['deleteAll'])) {
                $this->namespaces[$namespace] = [];

                return $respond([]);
            }

            $this->namespaces[$namespace] = array_values(array_filter(
                $this->namespaces[$namespace] ?? [],
                fn ($point) => ! $this->matchesFilter($point['metadata'], $body['filter'] ?? []),
            ));

            return $respond([]);
        }

        return $respond(['error' => 'unhandled '.$method.' '.$path], 500);
    }

    /**
     * Points passing the metadata $eq filter (top-level conditions).
     *
     * @param  list<array{id: string, values: list<float>, metadata: array<string, mixed>}>  $points
     * @return list<array{id: string, values: list<float>, metadata: array<string, mixed>}>
     */
    private function filtered(array $points, array $filter): array
    {
        return array_values(array_filter(
            $points,
            fn ($point) => $this->matchesFilter($point['metadata'], $filter),
        ));
    }

    /**
     * Pinecone top-level metadata $eq conditions.
     */
    private function matchesFilter(array $metadata, array $filter): bool
    {
        foreach ($filter as $key => $condition) {
            if (($metadata[$key] ?? null) !== $condition['$eq']) {
                return false;
            }
        }

        return true;
    }

    /**
     * Pinecone cosine similarity.
     *
     * @param  list<float>  $a
     * @param  list<float>  $b
     */
    private static function cosine(array $a, array $b): float
    {
        $dot = 0.0;
        $na = 0.0;
        $nb = 0.0;

        foreach ($a as $i => $x) {
            $dot += $x * $b[$i];
            $na += $x * $x;
            $nb += $b[$i] * $b[$i];
        }

        if ($na === 0.0 || $nb === 0.0) {
            return 0.0;
        }

        return $dot / sqrt($na * $nb);
    }
}
