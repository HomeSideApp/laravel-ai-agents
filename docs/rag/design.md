# RAG

Status: **implemented** in `src/Rag` and `src/Context/Providers/RagContextProvider.php`,
with pgvector, Qdrant and Pinecone drivers sharing one conformance suite.
One of three approved roadmap features, alongside Evals and Workflow.

## Why this exists

The package already owns embeddings end to end: `EmbeddingManager` resolves an
embedding profile (provider, model, dimensions, options, fingerprint) through
the same provider resolution and privacy gates that agents use. What it
deliberately never owned is storage and retrieval. `EmbeddingManager` still
states that boundary:

> Vector storage (MariaDB VECTOR, pgvector, Qdrant...) is the host's concern,
> so the package never assumes a specific backend.

That boundary was correct when the package shipped no retrieval layer and hosts
had no better option than each re-implementing one. Re-implementing retrieval
per host is precisely the scattered-part problem this package exists to
prevent: every host invents chunking, dimension handling, tenant scoping and
profile-drift handling again, and none of them inherits the privacy posture the
rest of the package enforces.

**This feature supersedes that boundary.** The package now owns the official
retrieval layer: storage contracts, first-party drivers, chunking, ingest and
retrieval pipeline, agent integration. `EmbeddingManager` keeps its API and its
role: vector layers call it and receive `EmbeddingResultData`; the vector layer
never resolves providers itself. The historical wording in the
`EmbeddingManager` docblock is updated to point here when the contracts land.

An evaluated alternative was adopting `neuron-core/neuron-ai` (v4.1.x). It is a
capable framework (workflow engine with checkpointing, RAG pipelines, MCP,
evals), but it is a parallel ecosystem: taking it would abandon the package's
governance layer (privacy gates, crypto-shredding, prompt firewall, tenancy,
usage accounting) and re-implement host code on top of non-Laravel
abstractions. Building RAG natively, reusing `neuron-ai` only as a MIT-licensed
design reference where useful, was chosen.

## Decisions (locked by the product owner)

1. **Order**: RAG → Evals → Workflow. RAG first because `EmbeddingManager`
   already exists and agent-document use cases unlock immediately.
2. **Drivers**: multi-driver from day one — contract + pgvector + Qdrant +
   Pinecone. A shared conformance suite keeps extra drivers cheap later.
3. **Tenancy and privacy** apply from the first iteration, not retrofitted.

## What ships in this iteration

### Contracts and data types (`src/Rag/Contracts`, `src/Rag`)

- `VectorStore` — upsert chunks, similarity search, delete by filter and by
  document key. Implementations must honour `RagFilter` (collection, tenant,
  user) on **every** operation, including deletes; a driver that leaks across
  tenants fails the conformance suite, not production.
- `Chunker` — turns host-supplied document text into ordered `RagChunk`s.
- Data types stay plain and serialisable: `RagDocument` (text + metadata +
  stable `documentKey`), `RagChunk` (id, document key, index, text, vector,
  metadata), `RagFilter` (collection, tenant id, user id), `SearchHit`
  (chunk, score).

### Drivers (`src/Rag/VectorStores`)

- `PgVectorVectorStore` — Eloquent-backed table `ai_rag_chunks` with a
  `vector` column, cosine distance operator, and an HNSW index. `CREATE
  EXTENSION vector` is the host's migration concern; the package migration
  fails with a clear message if the extension is missing. A MariaDB VECTOR
  driver shares the contract but ships later if a host asks.
- `QdrantVectorStore` — HTTP client; package filters map to Qdrant payload
  filters and back. Collections map from `RagFilter::collection`.
- `PineconeVectorStore` — REST index/query; namespaces map from collections.
- Driver registration mirrors existing conventions:
  `config('ai-agents.rag.stores')` maps store names to factories, validated at
  boot the same way `agents`/`modules`/`context_providers` are.

### Chunking (`src/Rag/Chunking`)

`SimpleTextChunker` first: target size, overlap, hard caps, stable chunk
indices. Document loaders and parsing stay the host's concern — the package
never reads host disks or extracts PDFs itself.

### Ingest and retrieval

- `RagIngestor::ingest(document, filter)` — chunk → embed through the resolved
  profile → upsert, with **fingerprint stamping**: every stored vector records
  the `EmbeddingProfileFingerprint` used at ingest time. Ingest is idempotent
  per document key: re-ingesting replaces that document's chunks only.
- `RagRetriever::search(query, filter, k, minScore)` — embeds the query with
  the profile that produced the stored vectors in that scope. A stale index
  (fingerprint mismatch, model or dimensions changed) is a structured error,
  never silently degraded results: query with a different embedding space than
  the index is wrong by construction. Re-embedding is explicit (re-ingest the
  affected documents; see the config/commands section)

### Privacy of stored chunk text

Chunk text is user content. It is stored under the same discipline as
`ai_runs` content: the host ceiling from `config('ai-agents.logging.retention')`
maps to `plain` / `encrypted` / `redacted` / `none` for the chunk text column,
resolved with the same precedence rules (host ceiling always wins, most
restrictive wins). Vector embeddings themselves are not text and are not
reversible to prose in any proven way, so they stay plain; queries over exact
content therefore respect the same guarantees as run history. External stores
(Qdrant/Pinecone) store text payloads only when the resolved mode is
`plain`; otherwise the payload holds document/index references and text stays
in the package-owned table (or nowhere). The asymmetry is deliberate and
documented: third-party stores must not become a plaintext side channel that
bypasses the retention ceiling.

### Agent integration (`src/Rag/Integration`)

- `RagContextProvider` (key `rag`) fetches top-k hits for the executing
  agent's collections and hands them to `ContextBuilder`, honouring the
  agent's `maxContextTokens` budget. Hits arrive as quoted snippets with
  document references, so the model can attribute them.
- The agent's `requiredPrivacyLevel()` propagates to embedding calls and
  therefore to store selection: an agent that forbids cloud providers never
  retrieves from a cloud-hosted vector store. Store drivers carry the privacy
  level of their endpoint, checked with the existing
  `PrivacyLevel::isAtLeast()` gate.

### Configuration and commands

`config('ai-agents.rag')`: stores (name → driver + options), default chunking,
default k/score thresholds, content policy mapping. Migrations ship inside the
existing `ai-agents-scoped-migrations` / `ai-agents-migrations` tags; no
dedicated tag was needed. No `ai:rag:reindex` command shipped: document loaders
are the host's concern, so re-indexing a document IS re-ingesting it — the
package would otherwise need to re-implement host-side document sourcing.

## Non-goals in this iteration

- No document loaders parsers (PDF/HTML/Office extraction) — host concern.
- No reranking beyond similarity score sorting; a reranker contract may come
  later behind the same `RagRetriever` signature.
- No MariaDB VECTOR driver (contract-ready, ships on demand).
- No hybrid/keyword search. Vector similarity only.
- No Workflow integration. That is feature 3 of the roadmap and will compose
  on top of these same building blocks.

## Testing strategy

- Shared conformance suite (`VectorStoreConformanceTest`) every driver must
  pass: filter hygiene, idempotent upsert, dimension mismatch, fingerprint
  stamping, deletion scoping. New drivers inherit the suite as the price of
  admission.
- pgvector runs in real Postgres in CI; the suite runs for Qdrant/Pinecone
  against recorded HTTP fakes per the package's existing network-test
  conventions.
- Pipeline tests use Laravel AI's embeddings fakes; no live provider calls.
- Tenancy tests assert cross-tenant retrieval returns nothing, including after
  deletes.
