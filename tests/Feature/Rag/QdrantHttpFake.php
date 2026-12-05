<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Tests\Feature\Rag;

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * A stateful in-memory emulation of the Qdrant REST endpoints the driver
 * uses. NOT a Qdrant replacement: it exists so conformance runs through
 * real HTTP requests with real scoring semantics.
 */
final class QdrantHttpFake
{
    /**
     * @var array<string, list<array{id: string, vector: list<float>, payload: array<string, mixed>}>>
     */
    private array $collections = [];

    public function handle(Request $request): PromiseInterface
    {
        $method = $request->method();
        $path = parse_url($request->url(), PHP_URL_PATH) ?? '';
        $body = $request->data() ?: [];

        $responseFactory = fn (array $json, int $status = 200) => Http::response($json, $status);

        // GET /collections/{name} -> 200 or 404
        if ($method === 'GET' && preg_match('#^/collections/([^/]+)$#', $path, $m)) {
            return $responseFactory(
                ['result' => ['status' => 'green']],
                isset($this->collections[$m[1]]) ? 200 : 404,
            );
        }

        // PUT /collections/{name} -> create
        if ($method === 'PUT' && preg_match('#^/collections/([^/]+)$#', $path, $m)) {
            $this->collections[$m[1]] ??= [];

            return $responseFactory(['result' => 'ok']);
        }

        // PUT /collections/{name}/points -> upsert
        if ($method === 'PUT' && preg_match('#^/collections/([^/]+)/points$#', $path, $m)) {
            foreach ($body['points'] ?? [] as $point) {
                $this->collections[$m[1]][] = $point;
            }

            return $responseFactory(['result' => ['operation_id' => 1, 'status' => 'completed']]);
        }

        // POST /collections/{name}/points/search
        if ($method === 'POST' && preg_match('#^/collections/([^/]+)/points/search$#', $path, $m)) {
            $hits = [];

            foreach ($this->scoped($m[1], $body['filter'] ?? []) as $point) {
                $score = QdrantHttpFake::cosine($body['vector'], $point['vector']);

                if ($score >= ($body['score_threshold'] ?? 0.0)) {
                    $hits[] = ['id' => $point['id'], 'score' => $score, 'payload' => $point['payload']];
                }
            }

            usort($hits, fn ($a, $b) => $b['score'] <=> $a['score']);
            $hits = array_slice($hits, 0, (int) ($body['limit'] ?? 10));

            return $responseFactory(['result' => $hits]);
        }

        // POST /collections/{name}/points/scroll
        if ($method === 'POST' && preg_match('#^/collections/([^/]+)/points/scroll$#', $path, $m)) {
            $points = $this->scoped($m[1], $body['filter'] ?? []);

            usort($points, fn ($a, $b) => [(string) ($a['payload']['document_key'] ?? ''), (int) ($a['payload']['chunk_index'] ?? 0)]
                    <=> [(string) ($b['payload']['document_key'] ?? ''), (int) ($b['payload']['chunk_index'] ?? 0)]);

            $offset = $body['offset'] ?? null;

            if ($offset !== null) {
                $points = array_slice($points, (int) $offset);
            }

            $limit = (int) ($body['limit'] ?? 100);
            $page = array_slice($points, 0, $limit);
            $result = ['points' => $page];

            if (count($points) > $limit) {
                $result['next_page_offset'] = $limit + (int) ($offset ?? 0);
            }

            return $responseFactory(['result' => $result]);
        }

        // POST /collections/{name}/points/count
        if ($method === 'POST' && preg_match('#^/collections/([^/]+)/points/count$#', $path, $m)) {
            return $responseFactory([
                'result' => ['count' => count($this->scoped($m[1], $body['filter'] ?? []))],
            ]);
        }

        // POST /collections/{name}/points/delete
        if ($method === 'POST' && preg_match('#^/collections/([^/]+)/points/delete$#', $path, $m)) {
            $kept = [];
            $removed = 0;

            foreach ($this->collections[$m[1]] ?? [] as $point) {
                if ($this->matchesFilter($point, $body['filter'] ?? [])) {
                    $removed++;
                } else {
                    $kept[] = $point;
                }
            }

            $this->collections[$m[1]] = $kept;

            return $responseFactory(['result' => ['operation_id' => 2, 'status' => 'completed']]);
        }

        return $responseFactory(['error' => 'unhandled '.$method.' '.$path], 500);
    }

    /**
     * Points passing the scope filter (must conditions on
     * scope.tenant_id / scope.user_id payloads).
     *
     * @return list<array{id: string, vector: list<float>, payload: array<string, mixed>}>
     */
    private function scoped(string $collection, array $filter): array
    {
        return array_values(array_filter(
            $this->collections[$collection] ?? [],
            fn ($point) => $this->matchesFilter($point, $filter),
        ));
    }

    /**
     * Qdrant must-conditions on payload keys with dotted paths.
     */
    private function matchesFilter(array $point, array $filter): bool
    {
        foreach ($filter['must'] ?? [] as $condition) {
            $value = data_get($point['payload'], $condition['key']);

            if ($value !== $condition['match']['value']) {
                return false;
            }
        }

        return true;
    }

    /**
     * Qdrant cosine similarity.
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
