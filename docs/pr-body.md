# PR: RAG, Evals y Workflow — las tres features (días 1-4)

**Base:** `master` ← **Head:** `develop` · **45 commits** · **678 tests / 1841 assertions** (con PG + MariaDB reales), phpstan limpio.

## Resumen

Completa el roadmap aprobado: retrieval-augmented generation (RAG),
quality regression (Evals) y un motor de workflows con checkpointing —
las tres capas Laravel-native, reusando la gobernanza del paquete
(privacidad, tenancy, recording) en todo el recorrido.

## RAG (12 commits, `83ec5f4..d41211e`)

- Contracts `VectorStore`/`Chunker` + suite de **conformidad compartida**
  (todo driver nuevo debe pasarla).
- Drivers: **pgvector** (verificado contra Postgres real en Docker),
  **Qdrant** y **Pinecone** (fakes HTTP stateful con coseno real),
  **MariaDB VECTOR** (verificado contra MariaDB 11.7 real, día 2).
- `SimpleTextChunker` (jerarquía de corte párrafo→oración→palabra,
  determinista), `RagIngestor` (idempotente por document key, fingerprint
  del perfil de embeddings), `RagRetriever` (drift = excepción estructurada,
  nunca resultados en espacio equivocado).
- `ChunkContentPolicy`: el texto de chunks es contenido de usuario —
  **encriptado by default con la DEK del dueño**, mismo retention ceiling
  que runs y conversaciones; crypto-shredding invalida chunks como runs.
- `RagContextProvider` (key `rag`): el agente declara colecciones; query
  via context extra; hits con documento + score para atribución.

## Evals (10 commits, `17ee7e7..fcef36d` + `3d92948`)

- Assertions puras: Contains/NotContains/Equals/Regex, Structured
  (dot-notation, campos opcionales con `null`), MaxTokens.
- `JudgeAssertion`: **juez LLM explícito** (rubric + threshold), corre por
  `AiAgentManager` — grabado como ejecución real con privacidad/firewall.
- `EvalRunner`: expected por caso → assertion kinds; error precedence
  (run fallido = caso ERROR y el dataset continúa); metadata `eval.*` en
  las corridas de eval.
- `ai_eval_runs`: persistencia de reportes con cases completos;
  `evals:history` + `--trend` (avg/worst/best pass rate per dataset).
- Comando `ai-agents:evals:run` con `--json` + exit code contra
  `min_pass_rate` para CI.

## Workflow (22 commits, `02fd994..2823aec`)

- **Nodos tipados** con requerimientos de estado declarados y validación
  en definition-time; plan lineal + branches vía `WorkflowPlannedDefinition`.
- **Checkpoints atómicos**: commit de nodo = envelope (estado + puntero) +
  evento de audit en UNA transacción; crash → el nodo re-ejecuta ( nodo
  idempotente = contrato del host), el último checkpoint queda intacto.
- **Drift refusal**: hash del definition (keys + clases + requires + versión)
  — `resume()` rechaza runs cuya definición cambió.
- **Esperas**: humanos con metadata, **programadas** (`wakeAt` +
  `resume-due` + scheduler opt-in), **TTL** (`ttlSeconds` + `expire`),
  **en branches** (la familia pausa, payload branch-scoped, re-drive parcial),
  **cross-run signals** (`AwaitSignal` + `SignalDispatcher` scoped).
- **Revival**: `resumeExpired` para runs vencidos por TTL (operador decide).
- **Retry**: `HasRetryPolicy` (maxAttempts + backoff exponencial, eventos de
  intento) — en plan lineal **y en branches** (fix del hardening día 4).
- **Delegación**: `Delegate` corre agentes por `AiAgentManager`; los runs
  delegados quedan flaggeados `workflow.*` para auditoría y gasto.
- HITL: `WaitFor` con opción `proposal` materializa **Action Proposals**
  (autorización/expiración/auditoría heredadas); la decisión reanuda el run.
- Comandos: `workflow:start/resume/cancel/show/resume-due/expire`.

## Bug acá desenterrado y arreglado

- **Migraciones en PG real** (`2f14067`): `RefreshDatabase` fallaba porque
  las migraciones de test no estaban registradas para `migrate:fresh` en BD
  real + `down()` pg-unsafe en proposals (drop constraint fantasma).
- **Replay de branches en waits** (`9ee5d6a`): el pause no persistía el
  envelope con el fork-pause → resume re-ejecutaba branches completadas en
  loop (trace: 3813 ejecuciones del waiter). El pause persiste ahora el
  envelope y las keys de resume son node-keyed.

## Riesgos de review

- El motor (`WorkflowEngine`, ~800 líneas) es el archivo más grande —
  revisar `drive()` / `runBranches()` / `resume()` y la disciplina de
  transacción.
- Fingerprint de definiciones es **estructural + versión semántica**:
  cambios de código de nodo requieren bump de `version()` para ser
  detectados al resume.
- Los tests de conformidad pg/mariadb se saltean limpiamente sin DSN de
  entorno (`AI_RAG_TEST_PG_DSN`, `AI_RAG_TEST_MARIADB_DSN`,
  `AI_WORKFLOW_TEST_PG_DSN`).
