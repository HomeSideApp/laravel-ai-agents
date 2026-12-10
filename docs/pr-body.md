# PR: RAG, Evals and Workflow — the three features (days 1-4)

**Base:** `master` ← **Head:** `develop` · **45 commits** · **678 tests / 1841 assertions** (against real PG + MariaDB), PHPStan clean.

## Summary

Completes the approved roadmap: retrieval-augmented generation (RAG),
quality regression (Evals) and a workflow engine with checkpointing —
all three layers Laravel-native, reusing the package governance
(privacy, tenancy, recording) end to end.

## RAG (12 commits, `83ec5f4..d41211e`)

- `VectorStore`/`Chunker` contracts + a **shared conformance** suite
  (every new driver must pass it).
- Drivers: **pgvector** (verified against real Postgres in Docker),
  **Qdrant** and **Pinecone** (stateful HTTP fakes with real cosine),
  **MariaDB VECTOR** (verified against real MariaDB 11.7, day 2).
- `SimpleTextChunker` (paragraph→sentence→word split hierarchy,
  deterministic), `RagIngestor` (idempotent per document key, embedding
  profile fingerprint), `RagRetriever` (drift = structured exception,
  never results in the wrong space).
- `ChunkContentPolicy`: chunk text is user content —
  **encrypted by default with the owner's DEK**, same retention ceiling
  as runs and conversations; crypto-shredding invalidates chunks like runs.
- `RagContextProvider` (key `rag`): the agent declares collections; the query
  arrives via context extra; hits carry document + score for attribution.

## Evals (10 commits, `17ee7e7..fcef36d` + `3d92948`)

- Pure assertions: Contains/NotContains/Equals/Regex, Structured
  (dot-notation, optional fields with `null`), MaxTokens.
- `JudgeAssertion`: **explicit LLM judge** (rubric + threshold), runs through
  `AiAgentManager` — recorded as a real execution with privacy/firewall.
- `EvalRunner`: expected per case → assertion kinds; error precedence
  (a failed run = ERROR case and the dataset continues); `eval.*` metadata on
  eval runs.
- `ai_eval_runs`: report persistence with complete cases;
  `evals:history` + `--trend` (avg/worst/best pass rate per dataset).
- `ai-agents:evals:run` command with `--json` + exit code against
  `min_pass_rate` for CI.

## Workflow (22 commits, `02fd994..2823aec`)

- **Typed nodes** with declared state requirements and validation
  at definition time; linear plan + branches via `WorkflowPlannedDefinition`.
- **Atomic checkpoints**: a node commit = envelope (state + pointer) +
  audit event in ONE transaction; a crash → the node re-executes (an
  idempotent node = the host's contract), the last checkpoint stays intact.
- **Drift refusal**: definition hash (keys + classes + requires + version)
  — `resume()` rejects runs whose definition changed.
- **Waits**: human waits with metadata, **scheduled** (`wakeAt` +
  `resume-due` + opt-in scheduler), **TTL** (`ttlSeconds` + `expire`),
  **in branches** (the family pauses, branch-scoped payload, partial re-drive),
  **cross-run signals** (`AwaitSignal` + scoped `SignalDispatcher`).
- **Revival**: `resumeExpired` for runs expired by TTL (operator decides).
- **Retry**: `HasRetryPolicy` (maxAttempts + exponential backoff, attempt
  events) — on the linear plan **and in branches** (day-4 hardening fix).
- **Delegation**: `Delegate` runs agents through `AiAgentManager`; delegated
  runs stay flagged `workflow.*` for auditing and spend.
- HITL: `WaitFor` with the `proposal` option materializes **Action Proposals**
  (authorization/expiry/audit inherited); the decision resumes the run.
- Commands: `workflow:start/resume/cancel/show/resume-due/expire`.

## Bugs unearthed here and fixed

- **Migrations on real PG** (`2f14067`): `RefreshDatabase` failed because
  the test migrations were not registered for `migrate:fresh` on a real
  database + pg-unsafe `down()` in proposals (ghost constraint drop).
- **Branch replay on waits** (`9ee5d6a`): the pause did not persist the
  envelope with the fork-pause → resume re-executed completed branches in a
  loop (trace: 3813 executions of the waiter). The pause now persists the
  envelope and the resume keys are node-keyed.

## Review risks

- The engine (`WorkflowEngine`, ~800 lines) is the largest file —
  review `drive()` / `runBranches()` / `resume()` and the transaction
  discipline.
- The definition fingerprint is **structural + semantic version**:
  node code changes require a `version()` bump to be detected on resume.
- The pg/mariadb conformance tests skip cleanly without an environment DSN
  (`AI_RAG_TEST_PG_DSN`, `AI_RAG_TEST_MARIADB_DSN`,
  `AI_WORKFLOW_TEST_PG_DSN`).
