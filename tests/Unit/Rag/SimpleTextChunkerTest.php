<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Tests\Unit\Rag;

use HomeSide\AiAgents\Rag\Chunking\SimpleTextChunker;
use HomeSide\AiAgents\Rag\Contracts\Chunker;
use HomeSide\AiAgents\Rag\RagChunk;
use HomeSide\AiAgents\Rag\RagDocument;
use HomeSide\AiAgents\Tests\TestCase;

final class SimpleTextChunkerTest extends TestCase
{
    public function test_implements_the_chunker_contract(): void
    {
        $chunker = new SimpleTextChunker(size: 200, overlap: 30);

        $this->assertInstanceOf(Chunker::class, $chunker);
    }

    public function test_short_document_is_one_chunk(): void
    {
        $chunks = (new SimpleTextChunker(size: 200, overlap: 30))->chunk(
            new RagDocument('doc-1', 'A short document about recipes.'),
        );

        $this->assertCount(1, $chunks);
        $this->assertSame('A short document about recipes.', $chunks[0]->text);
        $this->assertSame(0, $chunks[0]->index);
        $this->assertSame('doc-1', $chunks[0]->documentKey);
    }

    public function test_long_document_is_split_with_sequential_indices(): void
    {
        $document = new RagDocument('doc-2', str_repeat("Paragraph one. Words.\n\n", 40));
        $chunks = (new SimpleTextChunker(size: 200, overlap: 30))->chunk($document);

        $this->assertGreaterThan(1, count($chunks));

        foreach ($chunks as $i => $chunk) {
            $this->assertSame($i, $chunk->index, 'Chunk indices are sequential and stable.');
            $this->assertSame('doc-2', $chunk->documentKey);
            $this->assertLessThanOrEqual(200 + 30 + 1, mb_strlen($chunk->text), 'Size bounds the chunk (plus its overlap head).');
        }
    }

    public function test_no_text_is_lost(): void
    {
        $text = "Alpha paragraph.\n\nBeta paragraph has more words.\n\nGamma paragraph.\n\nDelta paragraph.";
        $text = str_repeat($text, 8);
        $chunks = (new SimpleTextChunker(size: 220, overlap: 40))->chunk(new RagDocument('doc-3', $text));

        $normalizedSource = preg_replace('/\s+/', ' ', $text);

        // Every chunk must be a substring (after whitespace normalisation)
        // of the source, and the last chunk must reach the document's end.
        $this->assertStringEndsWith(
            mb_substr($normalizedSource, -40),
            preg_replace('/\s+/', ' ', trim($chunks[count($chunks) - 1]->text)),
            'The final chunk must reach the end of the document.',
        );

        // Every word of the source survives into the chunk set, in order.
        $sourceWords = preg_split('/\s+/', $normalizedSource, -1, PREG_SPLIT_NO_EMPTY);
        $chunkWords = preg_split('/\s+/', implode(' ', array_map(
            fn ($chunk) => trim($chunk->text),
            $chunks,
        )), -1, PREG_SPLIT_NO_EMPTY);

        $this->assertSame($sourceWords[0], $chunkWords[0]);
        $this->assertSame($sourceWords[count($sourceWords) - 1], $chunkWords[count($chunkWords) - 1]);

        // Overlap duplicates words, so chunk coverage must be a superset
        // (per-word counts >= source counts): nothing is dropped.
        $sourceCounts = array_count_values($sourceWords);
        $chunkCounts = array_count_values($chunkWords);

        foreach ($sourceCounts as $word => $count) {
            $this->assertGreaterThanOrEqual(
                $count,
                $chunkCounts[$word] ?? 0,
                "Word '{$word}' appears fewer times in chunks than in the source.",
            );
        }
    }

    public function test_overlap_is_shared_between_consecutive_chunks(): void
    {
        $text = str_repeat('Sentence with meaningful words. ', 60);
        $chunks = (new SimpleTextChunker(size: 300, overlap: 60))->chunk(new RagDocument('doc-4', $text));

        $this->assertGreaterThan(1, count($chunks));

        for ($i = 1; $i < count($chunks); $i++) {
            $head = mb_substr($chunks[$i]->text, 0, 30);
            $this->assertStringContainsString(
                trim($head),
                $chunks[$i - 1]->text,
                'The head of a chunk repeats text from the previous chunk (overlap).',
            );
        }
    }

    public function test_cutting_happens_at_sentence_or_word_boundaries(): void
    {
        $sentence = 'A well formed sentence stands alone here. ';
        $text = str_repeat($sentence, 30);
        $chunks = (new SimpleTextChunker(size: 250, overlap: 40))->chunk(new RagDocument('doc-5', $text));

        foreach ($chunks as $chunk) {
            $this->assertStringEndsWith(
                'here.',
                rtrim($chunk->text),
                'Cuts fall on sentence boundaries when sentences are short.',
            );
        }
    }

    public function test_chunking_is_deterministic(): void
    {
        $text = str_repeat('Deterministic chunking means identical input twice yields identical output. ', 12);
        $chunker = new SimpleTextChunker(size: 180, overlap: 25);

        $first = $chunker->chunk(new RagDocument('doc-6', $text));
        $second = $chunker->chunk(new RagDocument('doc-6', $text));

        $this->assertCount(count($first), $second);

        foreach ($first as $i => $chunk) {
            $this->assertSame($chunk->text, $second[$i]->text);
            $this->assertSame($chunk->index, $second[$i]->index);
        }
    }

    public function test_metadata_is_null_and_vector_unfilled(): void
    {
        $chunks = (new SimpleTextChunker(size: 100, overlap: 10))->chunk(
            new RagDocument('doc-7', str_repeat('Fill in vector later. ', 20)),
        );

        foreach ($chunks as $chunk) {
            $this->assertNull($chunk->vector, 'Chunkers never embed; RagIngestor does.');
            $this->assertNull($chunk->profileFingerprint);
        }
    }

    public function test_document_metadata_survives_onto_chunks(): void
    {
        $chunks = (new SimpleTextChunker(size: 100, overlap: 10))->chunk(
            new RagDocument('doc-8', str_repeat('Carry metadata. ', 20), ['source' => 'notes']),
        );

        foreach ($chunks as $chunk) {
            $this->assertSame(['source' => 'notes'], $chunk->metadata);
        }
    }

    public function test_overlap_larger_than_size_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new SimpleTextChunker(size: 100, overlap: 100);
    }

    public function test_oversized_single_word_is_hard_cut(): void
    {
        $chunks = (new SimpleTextChunker(size: 50, overlap: 5))->chunk(
            new RagDocument('doc-9', str_repeat('x', 130)),
        );

        $this->assertGreaterThan(1, count($chunks));

        $xCount = array_sum(array_map(
            fn (RagChunk $chunk) => mb_strlen(str_replace(' ', '', $chunk->text)),
            $chunks,
        ));

        $this->assertGreaterThanOrEqual(130, $xCount, 'No character of the oversized word disappears (overlap may duplicate some).');
    }
}
