# Workflow

Status: **proposed** — awaiting maintainer review before implementation.
Feature 3 of three approved roadmap features (RAG done, Evals done). The
product owner locked the depth decision: a **full checkpointing engine**,
not a light orchestrator. This document proposes the architecture; when
approved, implementation follows it task by task (`feat(workflow): ...`).

## Why this exists

Real agent systems are long-running, stateful and sometimes risky:
multi-step extraction pipelines, agent chains, flows that need a human
decision in the middle, jobs that survive a deploy or a queue restart.
Today every host assembles that from raw queues and ad-hoc state JSON —
repeating the scattered-parts problem this package exists to prevent, and
without the package's privacy, tenancy and recording guarantees. The
evaluated alternative (`neuron-ai` v4.1.x) ships a strong workflow engine,
but adopting it would leave the package's governance layer behind; the
engine below is the Laravel-native equivalent built on the package's own
 Gates (`AiAgentManager`, approvals, validated writes, tenancy).

## Core model

### Runs, not graphs

A **workflow definition** is host code: an ordered/branched set of typed
nodes. The package persists **runs** — one execution attempt of a
definition, holding its state envelope, its checkpoint pointer, its event
log and its status. Definitions are never stored; the package stores a
`definition_key` + `definition_hash` (content hash) per run so drift is
detectable.


WorkflowDefinition            (host code)
 ├─ key(): string             stable identity, e.g. 'contracts.pipeline'
 └─ nodes(): list<Node>       typed nodes with declared edges

WorkflowEngine                (the package)
 ├─ start(definition, input, scoped owner) -> AiWorkflowRun
 ├─ resume(runId, payload?)       external signal / approval decision
 ├─ cancel(runId)                 (idempotent, only when not terminal)
 └─ status/runs queries via models


### Typed nodes

A node declares what it consumes and produces (state keys, not classes —
the persisted envelope is JSON):

php
interface ContributesStep
{
    public function key(): string;                    // stable, unique in definition
    public function requires(): array;                // state keys required to execute
    public function execute(WorkflowContext $ctx): StepOutcome;
}


`StepOutcome` is one of:

- `StateChange::to(state keys: values...)` — normal advance.
- `WaitFor::human(key, prompt, options)` — pause the run (HITL, input, timer).
- `Delegate::agent(agentKey, message)` — run an agent through
  `AiAgentManager` (privacy + recording inherited), store the reply as state.
- `Fail::why(message)` — structured failure (retry semantics below).

Nodes are pure against external mutation except through declared
capabilities in `WorkflowContext` — no hidden DB access, no hidden config
reads. That is what makes replay and restore honest.

### Checkpointing and durability

- Table `ai_workflow_runs`: uuid id, `definition_key`, `definition_hash`,
  `version`, `status` (`running|paused|ok|error|cancelled`),
  `state` JSON (the full envelope), `current_step`, `step_index`,
  owner scope (user_id + tenant variant), `attempt_count`, timestamps.
  Package migrations + tenant column variant mirroring the existing scheme.
- **Checkpoint after every completed node commit**: the engine writes a
  new checkpoint (state + next node pointer) inside the same transaction
  as the event append — an update is atomic "advance or advance not".
- Re-drive happens on two triggers: a synchronous loop while nodes keep
  advancing (bounded per request), and a queued job per paused/waiting run.
- Crash recovery is trivial by construction: on `resume()`, the engine
  reads the last checkpoint and continues; a node that crashed mid-execution
  has not committed, so it re-executes. Nodes therefore MUST be idempotent
  or expose reverse actions; the engine records attempt counts per node.

### Interruptions and HITL

`WaitFor::human` pauses the run (`status=paused`, nothing left spinning).
The recorded reason and a stable `resume_point` go on the run row. Two
bridges ship day one:

1. **Approval bridge to the SDK's approvals**: a node requesting approval
   is represented as the package's durable **Action Proposal**
   (`Proposals` subsystem — authorizer, expiry, audit). The decision date
   (approve/deny) resumes the matching run with the decision payload, so
   HITL inherits the same authorization, auditing and expiry as ordinary
   proposals. No parallel approval system is created.
2. **Generic wait**: any state key can be a `resume` payload (human text
   input, external webhook data); the command/API resumes with it.

### Serialization and encryption

The state envelope is a JSON document owned by `WorkflowEnvelopeSerializer`
(strict shape: schema-versioned data + step pointer + named waits). State
is user content: the
`state` column follows the **same content-mode discipline as runs and RAG
chunks** — encrypted by default under the owner's DEK via
`UserContentCipher`, redacted/none per the retention ceiling, base64
binary-safe. Crypto-shredding a user invalidates their workflow state
exactly like run content (shredded state pausing makes the run
unresumable-by-design and marked as such).

### Integration and usage

- **Agent nodes** never talk to providers directly: they delegate through
  `AiAgentManager` (privacy gate, firewall, recording). A workflow never
  bypasses agent-level policy.
- The **evals suite** can drive workflows later — one workflow-run eval
  case executes a nested set of node assertions. Out of day-one scope.
- **Commands**: `ai-agents:workflow:start` (dev/testing convenience),
  `ai-agents:workflow:resume {run} {--payload=}`, and
  `ai-agents:workflow:cancel {run}`. Queue connectivity drives the
  scheduled resume job (existing scheduler conventions, off by default
  until the host opts in).
- **Config section** `workflow`: enabled flag, step concurrency per run
  (day one: 1 — sequential), checkpoint retention days, scheduled-resume
  toggle.

## Day five additions

- **Branch state externalization** (large tool-output payloads): branch
  states at or above `ai-agents.workflow.branch_state.threshold_bytes`
  offload to a `BranchStateStore` at commit time — the envelope shrinks
  to a reference + sealed-text hash, privacy applies BEFORE the store
  sees anything (DEK ciphertext), continuation materializes with
  integrity verification (hash mismatch fails loudly — tamper-evident
  for forensics), the join preserves references, completion cleanup
  deletes the payloads, and `ai-agents:workflow:gc-branches` sweeps
  orphans + long-terminal states (`--older-than`, `--dry-run`).
  Drivers: `database` (default) | `none` | class-string. The invariant
  learned on the way: EVERY envelope reconstruction in the engine must
  carry the state-carrying fields explicitly (branches, pointers,
  targets, merge, fork pause, external refs) — dropping one orphans
  stored payloads.

## Strictness rules

- **Definitions are versioned by content hash**; `resume()` on a mismatched
  hash errors with the run's original hash — resuming half a different
  workflow is never attempted silently. The fingerprint covers key, class,
  declared requirements AND the semantic `version()` per definition; node
  code changes are refused when the host bumps the version.
- **State keys are declared** in `requires()`; a node touching undeclared
  keys is a definition-time validation error, never a runtime surprise.
- **No wildcard node catch-all**: retries, failures and waits are typed
  states, not side channels.
- **The engine never mutates state without an event.** Every transition
  appends to `ai_workflow_events` (type, step, delta hash) — audit and
  debugging come from the log, not from reverse-engineering the state.
- **Privacy first**: workflow state belongs to the run owner; tenant
  scoping applies like every other subsystem.

## Day three additions

- **Expiry**: `WaitFor(ttlSeconds)` records `wait_expires_at`; the
  `ai-agents:workflow:expire` marks stale paused runs as errors with an
  error event — stale waits never sit forever.
- **Retry policy**: nodes implementing `HasRetryPolicy` retry thrown
  exceptions up to `maxAttempts()` with capped exponential backoff, one
  `retrying` audit event per failed attempt; `Fail` outcomes never retry.
- **Waits inside branches**: a branch `WaitFor` pauses the whole family
  with finished branches' states and pointers frozen in the envelope;
  the wait key is NODE-keyed (`branch.<nodeKey>.<resumeKey>`), resume
  re-drives only the unfinished branches before the join.
- **Cross-run signals**: `AwaitSignal` pauses under the SIGNAL key space
  (`signal.<namespace>.<name>`); `SignalDispatcher::send` delivers scoped
  payloads (sender's user/tenant guard) to awaiting runs.

## Non-goals day one (shipped on day two)

- ~~No parallelism inside a run~~ — **Fork/Join shipped (day 2)**: the
  `Branch` outcome fans out to parallel sub-branches driven round-robin
  with atomic per-step checkpoints into branch-scoped envelopes inside
  the single run row; the join folds branch state into the main state
  (`mergeInto`, namespaced by branch key). Branch-only nodes stay out of
  the linear plan via `WorkflowPlannedDefinition::plan()`; the drift
  fingerprint keys nodes by name and includes the plan. Waits inside
  branches refuse loudly (a branch cannot half-pause a fan-out).
- ~~No timers/scheduled waits~~ — **Scheduled waits shipped (day 2)**:
  `WaitFor(wakeAt, wakePayload)` pauses the run with a wake record
  (metadata `wait_wake_at`/`wait_wake_payload`; a past wakeAt is a
  construction error). The opt-in scheduler loop
  (`ai-agents.workflow.schedule_enabled`) runs
  `ai-agents:workflow:resume-due` every minute: paused runs whose wake
  time arrived get a queued resume carrying the wake payload, which the
  waiting node reads at its key.
- No visual designer/graph editor; definitions are code, inspected via
  `workflow:show` (day-two maybe).
- No cross-run coordination (joining/waiting on another run).

## Testing strategy

- Engine: unit-level state machine tests over the real DB migrations
  (testbench SQLite) — advance/checkpoint/recover, waits, cancels, hash
  mismatch, idempotent cancel.
- Determinism: crash simulation (exception from `execute()`) leaves the run
  resumable at the same node with the previous checkpoint.
- Privacy tests replicate the content-mode suite: encrypted state,
  shredded owner, read paths behave like runs.
- HITL bridge: approval decision (accept/deny) emits resume with recorded
  payload; the proposals' authorizer/expiry paths apply unchanged.
- Commands: exit codes, table/JSON output parity with other subsystems.

## Implementation plan (~12 tasks)

1. Contracts (definition, node, context, outcomes) + strict validation.
2. Envelope serializer (versioned, strict shape; + content-mode policy).
3. Models + migrations (+ tenant variant) + validated writes.
4. Engine core: start/advance/checkpoint over DB.
5. Event log + audit paths.
6. Wait/human pause + resume payload (state).
7. Approval bridge (Proposals).
8. Agent node delegation over AiAgentManager.
9. Queued resume job + schedule toggle.
10. Commands (start/resume/cancel/show).
11. Docs (config/README/design doc implemented) + full suite green.
