<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Workflow\StateStore;

/**
 * Externalized storage for oversized branch states.
 *
 * Day-one envelopes keep branch states inline (single row, single
 * transaction); a store lets the engine offload branch payloads that
 * outgrow the configured threshold. The store persists the serialized
 * state verbatim — the ENGINE owns privacy (content-mode ciphertext)
 * and integrity (hash), and the reference is opaque to everyone but
 * the store that produced it.
 */
interface BranchStateStore
{
    /**
     * Persist a serialized branch state, returning an opaque reference
     * the store can resolve later. Implementations must be idempotent
     * per (runId, branchKey): re-puting replaces the stored state.
     *
     * @return string The opaque reference.
     */
    public function put(string $runId, string $branchKey, string $serializedState): string;

    /**
     * Resolve a reference back to the serialized state.
     *
     * @throws \RuntimeException When the reference is unknown or unreadable.
     */
    public function get(string $reference): string;

    /**
     * Delete a stored state (no-op when unknown). Called by the engine's
     * completion cleanup and the orphan GC.
     */
    public function delete(string $reference): void;
}
