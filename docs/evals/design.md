# Evals

Status: **implemented** in `src/Evaluation` and `src/Console/Commands/RunEvalsCommand.php`.
Feature 2 of three approved roadmap features (RAG done, Workflow next).

## Why this exists

The package records every agent execution (`AiRun`) but never measures
whether replies are *good*. Quality is currently anecdote: a host cannot
regression-test prompts, cannot compare agent versions, and has no shared
vocabulary for "this reply is wrong". Neuron ships a full eval suite; this
feature ships the Laravel-native equivalent built on the package's own
boundaries: agent runs go through `AiAgentManager`, so every scripted
execution inherits provider resolution, privacy gates, the firewall and
execution recording.

## Scope

### Data types (`src/Evaluation`)

- `EvalCase` — one test: stable `id`, `input` (user message), optional
  `expected`, optional per-case `options` (module, privacy requirement,
  structured schema), optional `description`.
- `EvalDataset` — a named, ordered set of cases; loads from a PHP array
  file or JSON (path-based), keeping the format host-agnostic.
- `AssertionResult` — assertion id, passed, message, optional score and
  metadata (e.g. matched fragment, judge score).
- `CaseResult` — case id, assertion results, status (ok/error), usage
  (tokens, duration) and the recorded run id.
- `EvalReport` — dataset key, timing, per-case results aggregate: counts,
  pass rate, total tokens, estimated cost.

### Contracts

`Assertion` — evaluates one resolved case against the package's execution
result DTO: `evaluate(EvalCase $case, AiExecutionResultData $result):
AssertionResult`. Assertions are pure logic on hydrated values; they never
call providers, so they are trivially testable. Each case's assertion-shaped
`expected` payload builds its own built-in set (`contains`, `contains_all`,
`not_contains`, `equals`, `regex`, `max_tokens` via `AssertionKind`), merged
with a global `AssertionSet` for custom additions and judges. `null`
expectations in `AssertStructured` mark a field optional (never asserted).

### Built-in assertions (day 1)

- `AssertContains` — reply contains any/all fragments (case-insensitive).
- `AssertNotContains` — reply must not contain fragments.
- `AssertEquals` — exact match, with optional whitespace normalization.
- `AssertRegex` — reply matches a pattern.
- `AssertStructured` — for structured-output agents: expected fields are
  present and optionally equal (dot-notation keys).
- `AssertMaxTokens` — usage respects a token ceiling (e.g. catch runaway
  reasoning).
- `JudgeAssertion` — LLM-based rubric judge: a prompt calls the agent once
  more with the case input, reply and rubric, and returns a 0..1 score with
  threshold. Opt-in (it costs tokens) and requires an explicit judge agent
  class-string; the SDK fake covers tests.

### Runner

`EvalRunner::run(dataset, assertions, context)` — for each case build
`AiExecutionContextData` (user id, tenant), run through `AiAgentManager`,
apply the assertion set, collect results. A case whose run throws yields a
failed case result (error precedence over assertions) — a crashing agent is
a failing eval, never an exception that aborts the dataset.

### Execution recording and privacy

Every eval case is a real agent execution through the manager, so runs are
recorded with the same content-mode discipline as user traffic (ensvelope
encryption under the run user's DEK). Evaluator traffic is flagged in run
metadata (`eval.dataset`, `eval.case_id`) so hosts can distinguish or filter
it in spend analytics. The runner requires the host to pass a real user for
the eval context; anonymous/system eval runs are not supported — spend must
be attributable.

### Command

`ai-agents:evals:run {dataset} {--agent=} {--user=}` — runs the dataset,
prints a compact table (case, status, failing assertions), plus totals;
exit code 1 when the pass rate is below `min_pass_rate` (config
`ai-agents.evals.min_pass_rate`, default 0.8). JSON output flag for CI
(`--json`).
### Store integration (from RAG)

Eval datasets may reference a rag collection as context source, mirroring
real agent usage; the case-level `options` pass through to the context
provider bag. No day-1 coupling beyond that bag.

## Non-goals in this iteration

- No report persistence tables (report is an in-memory DTO + command
  output; persistence joins a later iteration with trend history).
- No statistical scorers or human annotation workflows.
- No multi-turn conversation evals (single-shot cases only).
- No dataset versioning beyond the key.

## Testing strategy

- Pure assertions unit-tested against hydrated DTOs (no fakes needed).
- Runner tests use the package's fakes (SDK text fake) — no live provider.
- Judge tests assert threshold behaviour against a deterministic fake score.
- Command tests assert table + JSON + exit codes via the test kernel.
