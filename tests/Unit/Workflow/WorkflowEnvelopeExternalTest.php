<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Tests\Unit\Workflow;

use HomeSide\AiAgents\Tests\TestCase;
use HomeSide\AiAgents\Workflow\Envelope\WorkflowEnvelope;

/**
 * Externalized branch references in the envelope: strict serialization,
 * round trip, external branches drop their inline state.
 */
final class WorkflowEnvelopeExternalTest extends TestCase
{
    private function envelope(): WorkflowEnvelope
    {
        return (new WorkflowEnvelope(
            WorkflowEnvelope::SCHEMA,
            ['seed' => true],
            1,
            null,
            'fork',
            [
                'left' => ['inline' => 'state'],
                'right' => ['inline' => 'state'],
            ],
            ['left' => 1, 'right' => 1],
            ['left' => ['left_a'], 'right' => ['right_a']],
            ['summary'],
            true,
        ))->withExternalizedBranches([
            'left' => ['reference' => 'ref-1', 'hash' => 'abc123'],
        ], ['left']);
    }

    public function test_offloaded_branches_drop_inline_state_and_carry_the_reference(): void
    {
        $envelope = $this->envelope();

        $this->assertArrayNotHasKey('left', $envelope->branches, 'The offloaded branch drops its inline payload.');
        $this->assertArrayHasKey('right', $envelope->branches);
        $this->assertSame('ref-1', $envelope->branchExternal['left']['reference']);
        $this->assertSame('abc123', $envelope->branchExternal['left']['hash']);
    }

    public function test_external_references_round_trip_through_json(): void
    {
        $restored = WorkflowEnvelope::fromJson($this->envelope()->toJson());

        $this->assertSame('ref-1', $restored->branchExternal['left']['reference']);
        $this->assertSame('abc123', $restored->branchExternal['left']['hash']);
        $this->assertArrayNotHasKey('left', $restored->branches);
        $this->assertSame(['inline' => 'state'], $restored->branches['right']);
    }

    public function test_malformed_external_entries_are_dropped_on_load(): void
    {
        $json = (string) json_encode([
            'schema' => 1,
            'state' => [],
            'node_key' => 'x',
            'step_index' => 0,
            'wait' => null,
            'branches' => null,
            'branch_pointers' => null,
            'branch_targets' => null,
            'branch_merge_into' => null,
            'branch_namespaced' => null,
            'fork_pause_node' => null,
            'fork_pause_branch' => null,
            'fork_pause_wait' => null,
            'branch_external' => [
                'left' => 'not-an-array',
                'right' => ['reference' => 'ok', 'hash' => 'ok'],
            ],
        ]);

        $restored = WorkflowEnvelope::fromJson($json);

        $this->assertArrayNotHasKey('left', $restored->branchExternal ?? []);
        $this->assertSame('ok', $restored->branchExternal['right']['reference']);
    }
}
