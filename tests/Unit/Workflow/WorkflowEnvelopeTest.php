<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Tests\Unit\Workflow;

use HomeSide\AiAgents\Tests\TestCase;
use HomeSide\AiAgents\Workflow\Envelope\WorkflowEnvelope;

/**
 * The state envelope: strict versioned shape, round-trip fidelity, and
 * content-mode discipline for the serialized text.
 */
final class WorkflowEnvelopeTest extends TestCase
{
    private function envelope(array $state = ['text' => 'hola'], string $node = 'extract'): WorkflowEnvelope
    {
        return (new WorkflowEnvelope(
            schema: 1,
            state: $state,
            stepIndex: 1,
            wait: null,
        ))->withStepIndex($node, 1);
    }

    public function test_round_trip_preserves_state_and_pointer(): void
    {
        $envelope = $this->envelope(node: 'review');

        $json = $envelope->toJson();
        $restored = WorkflowEnvelope::fromJson($json);

        $this->assertSame(1, $restored->schema);
        $this->assertSame('hola', $restored->state['text']);
        $this->assertSame('review', $restored->nodeKey);
        $this->assertSame(1, $restored->stepIndex);
        $this->assertNull($restored->wait);
    }

    public function test_unknown_schema_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        WorkflowEnvelope::fromJson('{"schema": 999, "state": {}, "node_key": "x", "step_index": 0}');
    }

    public function test_malformed_json_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        WorkflowEnvelope::fromJson('{not json');
    }
}
