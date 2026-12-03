<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Rag\Chunking;

use HomeSide\AiAgents\Rag\Contracts\Chunker;
use HomeSide\AiAgents\Rag\RagChunk;
use HomeSide\AiAgents\Rag\RagDocument;
use InvalidArgumentException;

/**
 * Character-budget chunker with sentence/word preference and overlap.
 *
 * Deterministic: identical text always produces an identical chunk list,
 * because re-ingestion replaces a document's chunks wholesale and drift
 * would strand stale chunks. Cuts prefer paragraph, then sentence, then
 * word boundaries; an oversized single token is hard-cut rather than
 * dropped — no text is ever lost. Each chunk after the first opens with
 * up to `$overlap` characters taken from the previous chunk's tail so
 * retrieval keeps cross-boundary sentences intact.
 *
 * Budgets are characters, not tokens: good enough and dependency-free
 * for day one; a token-aware chunker can join behind the same contract.
 */
final class SimpleTextChunker implements Chunker
{
    public function __construct(
        private readonly int $size = 900,
        private readonly int $overlap = 120,
    ) {
        if ($size < 1) {
            throw new InvalidArgumentException('Chunk size must be positive.');
        }

        if ($overlap < 0 || $overlap >= $size) {
            throw new InvalidArgumentException('Chunk overlap must be >= 0 and smaller than the size.');
        }
    }

    public function chunk(RagDocument $document): array
    {
        $text = str_replace(["\r\n", "\r"], "\n", $document->text);

        if ($text === '') {
            return [];
        }

        $body = $this->pack($this->segments($text), $this->size);

        $chunks = [];

        foreach ($body as $index => $piece) {
            $text = $piece;

            if ($index > 0 && $this->overlap > 0) {
                $head = mb_substr($body[$index - 1], -$this->overlap);

                if (mb_strlen($text) + mb_strlen($head) + 1 <= $this->size + $this->overlap) {
                    $text = trim($head).' '.$text;
                }
            }

            $chunks[] = new RagChunk(
                documentKey: $document->key,
                index: $index,
                text: $text,
                metadata: $document->metadata,
            );
        }

        return $chunks;
    }

    /**
     * Hierarchy of cut points: paragraphs, sentences, words.
     *
     * @return list<string>
     */
    private function segments(string $text): array
    {
        $segments = [];

        foreach (preg_split('/\n{2,}/', $text) ?: [] as $paragraph) {
            $paragraph = trim($paragraph);

            if ($paragraph === '') {
                continue;
            }

            if (mb_strlen($paragraph) <= $this->size) {
                $segments[] = $paragraph;

                continue;
            }

            // Long paragraph: sentences next.
            $sentences = preg_split('/(?<=[.!?])\s+/', $paragraph) ?: [];

            if (count($sentences) <= 1) {
                $segments = array_merge($segments, $this->splitLongSegment($paragraph));

                continue;
            }

            foreach ($sentences as $sentence) {
                $segments = array_merge(
                    $segments,
                    mb_strlen($sentence) <= $this->size
                        ? [$sentence]
                        : $this->splitLongSegment($sentence),
                );
            }
        }

        return $segments;
    }

    /**
     * Word-level split, hard-cutting tokens longer than the budget.
     *
     * @return list<string>
     */
    private function splitLongSegment(string $segment): array
    {
        $pieces = [];
        $current = '';

        foreach (mb_str_split($segment) as $char) {
            $length = mb_strlen($current);

            if ($length >= $this->size || ($char === ' ' && $length + 1 > $this->size)) {
                $pieces[] = $current;
                $current = '';
            }

            $current .= $char;
        }

        if ($current !== '') {
            $pieces[] = $current;
        }

        return $pieces;
    }

    /**
     * Greedy packing: consecutive segments join while they fit; larger
     * segments stand alone.
     *
     * @param  list<string>  $segments
     * @return list<string>
     */
    private function pack(array $segments, int $size): array
    {
        $pieces = [];
        $current = '';

        foreach ($segments as $segment) {
            $candidate = $current === '' ? $segment : $current.' '.$segment;

            if (mb_strlen($candidate) <= $size) {
                $current = $candidate;

                continue;
            }

            if ($current !== '') {
                $pieces[] = $current;
                $current = '';
            }

            if (mb_strlen($segment) <= $size) {
                $current = $segment;
            } else {
                // A segment larger than the budget lands here only when
                // the hierarchy above could not split it (hard cuts).
                foreach ($this->splitLongSegment($segment) as $piece) {
                    $pieces[] = $piece;
                }
            }
        }

        if ($current !== '') {
            $pieces[] = $current;
        }

        return $pieces;
    }
}
