<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Workflow;

use HomeSide\AiAgents\Events\ActionProposalAccepted;
use HomeSide\AiAgents\Events\ActionProposalRejected;
use HomeSide\AiAgents\Models\AiActionProposal;
use HomeSide\AiAgents\Models\AiWorkflowRun;
use HomeSide\AiAgents\Workflow\Contracts\WorkflowDefinition;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The HITL approval bridge between workflow waits and Action Proposals.
 *
 * A node returning `WaitFor` with the bridge option (WAIT_OPTION) pauses
 * the run; the host (or the queued resume job) calls materialize() to
 * persist the wait as a durable proposal of type PROPOSAL_TYPE with the
 * run binding in the payload. From then on the package's ordinary
 * proposal lifecycle governs it: authorizer, expiry, audit, decisions.
 *
 * The decision listener closes the loop: accepted -> resume payload
 * `approved`; rejected -> `rejected` (plus the note). The waiting node
 * re-executes on resume and reads the decision from its state key.
 */
final class WorkflowApprovalBridge
{
    /** Metadata option on the WaitFor outcome that requests this bridge. */
    public const WAIT_OPTION = 'proposal';

    /** The proposal type this bridge materializes. */
    public const PROPOSAL_TYPE = 'workflow_approval';

    public function __construct(
        private readonly WorkflowEngine $engine,
    ) {}

    /**
     * Materialize a paused run's approval wait as an Action Proposal.
     *
     * Idempotent per run: an already-materialized pending proposal for
     * the same run+wait returns the existing one.
     *
     * @throws RuntimeException When the run is not paused with a wait, or
     *                          the wait did not request the bridge.
     */
    public function materialize(AiWorkflowRun $run): AiActionProposal
    {
        if ($run->status !== AiWorkflowRun::STATUS_PAUSED || $run->wait_key === null) {
            throw new RuntimeException(sprintf(
                'Run [%s] is not paused on a wait; nothing to materialize.',
                $run->id,
            ));
        }

        // Only waits that requested the bridge become proposals: a plain
        // human wait stays an external resume payload.
        $options = (array) ($run->metadata['wait_options'] ?? []);

        if (! ($options[self::WAIT_OPTION] ?? false)) {
            throw new RuntimeException(sprintf(
                'Run [%s] wait [%s] did not request the proposal bridge.',
                $run->id,
                $run->wait_key,
            ));
        }

        $existing = AiActionProposal::query()
            ->where('type', self::PROPOSAL_TYPE)
            ->where('payload->workflow_run_id', $run->id)
            ->where('payload->workflow_wait_key', $run->wait_key)
            ->where('status', AiActionProposal::STATUS_PENDING)
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        return AiActionProposal::createValidated([
            'user_id' => $run->user_id,
            'type' => self::PROPOSAL_TYPE,
            'payload' => [
                'workflow_run_id' => $run->id,
                'workflow_wait_key' => (string) $run->wait_key,
                'prompt' => (string) $run->wait_prompt,
            ],
            'reason' => (string) $run->wait_prompt,
        ]);
    }

    /**
     * Register the decision listeners (called from the service provider
     * when workflows are enabled).
     */
    public function listen(Dispatcher $events): void
    {
        $events->listen(ActionProposalAccepted::class, function (ActionProposalAccepted $event): void {
            $this->onDecision($event->proposal, true, $event->proposal->decision_note);
        });

        $events->listen(ActionProposalRejected::class, function (ActionProposalRejected $event): void {
            $this->onDecision($event->proposal, false, $event->proposal->decision_note);
        });
    }

    /**
     * Resume the bound run when a workflow approval proposal is decided.
     */
    private function onDecision(AiActionProposal $proposal, bool $approved, ?string $note): void
    {
        if ($proposal->type !== self::PROPOSAL_TYPE) {
            return;
        }

        $runId = $proposal->payload['workflow_run_id'] ?? null;
        $waitKey = $proposal->payload['workflow_wait_key'] ?? null;

        if (! is_string($runId) || ! is_string($waitKey)) {
            return;
        }

        /** @var AiWorkflowRun|null $run */
        $run = AiWorkflowRun::query()->find($runId);

        if ($run === null || $run->status !== AiWorkflowRun::STATUS_PAUSED || $run->wait_key !== $waitKey) {
            return; // Already resumed/cancelled; decision arrives late.
        }

        DB::transaction(fn () => $this->engine->resume(
            $run->id,
            // The definition comes from the run registry (W8 resolves it);
            // until then, the resume re-drive resolves nodes by definition
            // instance supplied by the caller side (workflow registry).
            $this->definitionFor($run),
            ['approved' => $approved, 'note' => $note],
        ));
    }

    /**
     * Resolve the definition a paused run belongs to (registry lookup,
     * W8 wires the concrete resolver; the engine's drift refusal still
     * applies inside resume()).
     */
    private function definitionFor(AiWorkflowRun $run): WorkflowDefinition
    {
        $resolver = app()->bound(ResolvesWorkflowDefinitions::class)
            ? app(ResolvesWorkflowDefinitions::class)
            : null;

        if ($resolver === null) {
            throw new RuntimeException(
                'No workflow definition resolver bound; register one to enable the approval bridge.',
            );
        }

        return $resolver->resolve($run->definition_key, (int) ($run->metadata['definition_version'] ?? 1));
    }
}
