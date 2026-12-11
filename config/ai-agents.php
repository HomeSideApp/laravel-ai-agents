<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| AI Agents Package Configuration
|--------------------------------------------------------------------------
|
| This file configures the homeside/laravel-ai-agents package. Publish it
| with `php artisan vendor:publish --tag=ai-agents-config` and adjust the
| values to match the host application.
|
*/

return [

    /*
    |--------------------------------------------------------------------------
    | Host Models
    |--------------------------------------------------------------------------
    |
    | The package references the host application's user model through this
    | class-string instead of hardcoding it. Set it to the model available
    | in this project.
    |
    */

    'user_model' => env('AI_AGENTS_USER_MODEL', 'App\\Models\\User'),

    /*
    |--------------------------------------------------------------------------
    | Fallback Module
    |--------------------------------------------------------------------------
    |
    | When an agent requests a module that has no dedicated provider, the
    | resolver falls back to a provider assigned to this module. Hosts may
    | use any module string; 'general' is the conventional default.
    |
    */

    'fallback_module' => env('AI_AGENTS_FALLBACK_MODULE', 'general'),

    /*
    |--------------------------------------------------------------------------
    | Automatic Agent Synchronisation
    |--------------------------------------------------------------------------
    |
    | When enabled (default), the service provider runs the AgentSynchronizer
    | on every boot: newly registered agent classes get their ai_agents row
    | immediately, so deploying an agent never requires running the sync
    | command by hand. The synchroniser is idempotent and never deletes rows;
    | boot failures (migrations pending) are swallowed and self-heal on the
    | next agent run. Disable only if you prefer explicit deployment steps
    | (e.g. running php artisan ai:sync-agents from a release pipeline).
    |
    */

    'auto_sync' => env('AI_AGENTS_AUTO_SYNC', true),

    /*
    |--------------------------------------------------------------------------
    | Tenant Isolation Mode
    |--------------------------------------------------------------------------
    |
    | Controls the multi-tenancy strategy for the package. Accepted values:
    |
    | - `none`   (default): no multi-tenancy. No tenant columns, no scoping.
    | - `column`: column-based tenant scoping. A foreign key column (default
    |   `tenant_id`) is added to the `ai_*` tables and every query is scoped
    |   to the resolved tenant.  This is the mode used by homeside/household.
    | - `database`: database-per-tenant. Each tenant has its own database
    |   with the full set of `ai_*` tables; the package queries the tenant's
    |   database directly.  The models.dev catalog lives on a central
    |   connection shared by every tenant.  This is the mode used by
    |   stancl/tenancy-based apps such as ciberscan.
    |
    | When set to `none` the package is completely tenant-agnostic.
    |
    | Backwards-compatibility alias: when `isolation` is not set and
    | `tenant.enabled` is true, the package behaves as if `isolation` were
    | `column`, preserving existing behaviour.
    |
    | In `database` mode a callable to resolve the current tenant key must
    | be provided via `tenant.current_key` (e.g. `fn () => tenant()?->id`).
    |
    | A host may also provide a custom runner for per-tenant command
    | execution via `tenant.runner` (class-string of
    | `\HomeSide\AiAgents\Contracts\RunsForEachTenant`).
    |
    | A host with custom membership rules (applies to `column` mode only)
    | may implement `\HomeSide\AiAgents\Contracts\ResolvesTenant` and
    | register the class-string in `tenant.resolver`; otherwise
    | `GenericTenantResolver` handles everything from the values below.
    |
    */

    'tenant' => [
        'isolation' => env('AI_AGENTS_TENANT_ISOLATION', 'none'),

        // BC alias: when `isolation` is unset, `enabled=true` is treated
        // as `isolation=column`.
        'enabled' => env('AI_AGENTS_TENANT_ENABLED', false),

        // Resolved by the host's tenancy package (database mode).
        // Example: fn () => tenant()?->getTenantKey()
        'current_key' => env('AI_AGENTS_TENANT_CURRENT_KEY'),

        // Custom runner for per-tenant command execution (database mode).
        // Class-string implementing \HomeSide\AiAgents\Contracts\RunsForEachTenant.
        // Defaults to StanclTenantRunner when the class exists.
        'runner' => env('AI_AGENTS_TENANT_RUNNER'),

        // Column-mode only: resolver class-string (null = GenericTenantResolver).
        'resolver' => env('AI_AGENTS_TENANT_RESOLVER'),

        // Column-mode only: tenant model configuration.
        'model' => env('AI_AGENTS_TENANT_MODEL', 'App\\Models\\Team'),
        'table' => env('AI_AGENTS_TENANT_TABLE', 'teams'),
        'foreign_key' => env('AI_AGENTS_TENANT_FOREIGN_KEY', 'tenant_id'),
        'members_table' => env('AI_AGENTS_TENANT_MEMBERS_TABLE'),
        'members_user_key' => env('AI_AGENTS_TENANT_MEMBERS_USER_KEY', 'user_id'),
        'members_tenant_key' => env('AI_AGENTS_TENANT_MEMBERS_TENANT_KEY', 'tenant_id'),
        'user_column' => env('AI_AGENTS_TENANT_USER_COLUMN', 'active_tenant_id'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Migrations
    |--------------------------------------------------------------------------
    |
    | Controls which migration groups the package loads automatically.
    |
    | load_scoped: loads the scoped `ai_*` tables.  Defaults to `true` when
    | isolation is `none` or `column`, and `false` when `database` (the host
    | publishes these into the tenant migration folder instead).
    |
    | load_catalog: loads the reference catalog tables
    | (`models_dev_providers`, `models_dev_models`).  Defaults to `true`.
    |
    */

    'migrations' => [
        'load_scoped' => env('AI_AGENTS_MIGRATIONS_SCOPED', null),
        'load_catalog' => env('AI_AGENTS_MIGRATIONS_CATALOG', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Catalog Connection
    |--------------------------------------------------------------------------
    |
    | Database connection used by the models.dev reference catalog tables
    | (`models_dev_providers`, `models_dev_models`).
    |
    | `null` = use the default connection.  In `database` isolation mode the
    | package auto-sets this to `'central'` so the catalog always lives on
    | the central database regardless of which tenant connection is active.
    |
    | logo_disk: filesystem disk used to store downloaded provider logos.
    | In `database` mode the host points this to a central shared disk.
    |
    */

    'catalog' => [
        'connection' => env('AI_AGENTS_CATALOG_CONNECTION'),
        'logo_disk' => env('AI_AGENTS_CATALOG_LOGO_DISK'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Users Table
    |--------------------------------------------------------------------------
    |
    | Table name used by the package migrations for user foreign keys.
    |
    */

    'users_table' => env('AI_AGENTS_USERS_TABLE', 'users'),

    /*
    |--------------------------------------------------------------------------
    | Run Content Retention
    |--------------------------------------------------------------------------
    |
    | Maps each provider privacy level to how the recorder stores free-text
    | run content (user_message, reply) in ai_runs:
    |
    | - full:     store the text as-is.
    | - redacted: store a sha256 digest + length (runs stay correlatable,
    |             the conversation never reaches the database).
    | - none:     store null.
    |
    | The provider resolved for the run decides which row applies. Defaults
    | keep every level at full for backwards compatibility; hosts handling
    | personal data should restrict cloud/unknown to redacted or none.
    |
    */

    'logging' => [
        'retention' => [
            'local' => env('AI_AGENTS_RETENTION_LOCAL', 'full'),
            'self_hosted' => env('AI_AGENTS_RETENTION_SELF_HOSTED', 'full'),
            'cloud' => env('AI_AGENTS_RETENTION_CLOUD', 'full'),
            'unknown' => env('AI_AGENTS_RETENTION_UNKNOWN', 'full'),
        ],
        'redacted_digest_length' => (int) env('AI_AGENTS_REDACTED_DIGEST_LENGTH', 12),
    ],

    /*
    |--------------------------------------------------------------------------
    | Registered Agents
    |--------------------------------------------------------------------------
    |
    | The service provider iterates this list and registers each class in the
    | AgentRegistry, keyed by the agent's `key()` method. The agent keys are
    | namespaced by module: '<module>.<agent_name>'.
    |
    | Example:
    |
    | 'agents' => [
    |     App\Ai\Agents\RecipeGeneratorAgent::class,
    |     App\Ai\Agents\TicketAnalyzerAgent::class,
    | ],
    |
    */

    'agents' => [
        // App\Ai\Agents\ExampleAgent::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | Registered Modules
    |--------------------------------------------------------------------------
    |
    | The service provider iterates this list and registers each
    | ModuleAiProvider implementation with the AgentRegistry.
    |
    | Example:
    |
    | 'modules' => [
    |     App\Ai\Modules\RecipesAiModule::class,
    | ],
    |
    */

    'modules' => [
        // App\Ai\Modules\ExampleAiModule::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | Registered Context Providers
    |--------------------------------------------------------------------------
    |
    | Instances are keyed by their `key()` method and consumed by agents
    | through `DomainAgent::contextProviders()`.
    |
    */

    'context_providers' => [
        // App\Ai\Context\Providers\ProfileContextProvider::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | Agent Skills
    |--------------------------------------------------------------------------
    |
    | Agent Skills are reusable instruction bundles (a directory with a
    | SKILL.md plus optional bundled files) the model loads on demand through
    | the SDK's LoadSkill tool. This package mirrors the agents/modules
    | registration pattern so skills are discovered, validated and inspected
    | once instead of relying on the SDK's implicit resource_path('skills')
    | scan.
    |
    | directories: paths scanned for '<name>/SKILL.md'. Defaults to the host's
    |              conventional resource_path('skills') so existing layouts
    |              keep working; add package or module directories too.
    |
    | providers:   class-strings implementing
    |              \HomeSide\AiAgents\Contracts\ProvidesSkills, letting hosts
    |              declare skills programmatically (e.g. from a database).
    |
    | firewall:    when true, each skill's instructions are inspected with the
    |              bound InspectsPrompt before the tool exposes them, so a
    |              poisoned skill cannot smuggle instructions into the prompt.
    |
    */

    'skills' => [
        'enabled' => env('AI_AGENTS_SKILLS_ENABLED', true),
        'directories' => [
            resource_path('skills'),
        ],
        'providers' => [
            // App\Ai\Skills\ApplicationSkills::class,
        ],
        'firewall' => env('AI_AGENTS_SKILLS_FIREWALL', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Action Proposals — Decision Lifecycle
    |--------------------------------------------------------------------------
    |
    | Controls the human-in-the-loop approval workflow for agent-generated
    | action proposals. The cycle flows:
    |
    |   pending → accepted → executing → executed / failed
    |       ↘ rejected          ↗
    |       ↘ expired (via schedule)
    |
    | authorizer: class-string implementing \HomeSide\AiAgents\Contracts\AuthorizesProposalDecisions.
    |              Resolves user identity checks before a decision is recorded.
    |              Defaults to OwnerOnlyProposalAuthorizer (subtask 2).
    |
    | handlers: array of class-strings implementing \HomeSide\AiAgents\Contracts\ProposalHandler.
    |           Each handler maps to a proposal `type` and provides payload rules + execute().
    |           Registered in the provider and looked up by the execution job.
    |
    | execute: controls how an accepted proposal with a registered handler is dispatched.
    |          - `queue` (default): dispatches ExecuteActionProposalJob to the queue.
    |          - `sync`: executes synchronously (dispatchSync).
    |          - `none`: no automatic execution; host handles the accepted proposal manually.
    |
    | expire_schedule_enabled: whether the scheduler should run the proposals:expire
    |                          command regularly. Default true (every 5 minutes).
    |
    | expire_every: scheduling expression. Accepts Laravel frequency strings
    |               ('everyFiveMinutes') or a cron expression.
    |
    */

    'proposals' => [
        'authorizer' => env('AI_AGENTS_PROPOSALS_AUTHORIZER'),             // class-string|null (default: OwnerOnlyProposalAuthorizer)
        'handlers' => [],                                                  // class-strings of ProposalHandler
        'execute' => env('AI_AGENTS_PROPOSALS_EXECUTE', 'queue'),          // queue|sync|none
        'expire_schedule_enabled' => env('AI_AGENTS_PROPOSALS_EXPIRE_SCHEDULE', true),
        'expire_every' => env('AI_AGENTS_PROPOSALS_EXPIRE_EVERY', 'everyFiveMinutes'),

        // Bridge with the SDK's native tool approvals. When enabled, hosts
        // can convert a paused run's pending approvals into durable Action
        // Proposals (and the decisions back), so the package's authorizer,
        // auditing and expiry govern approvals triggered by built-in tools.
        // Authorisation always runs through authorizer above; the SDK only
        // transports the pause/resume.
        'sdk_approvals' => [
            'enabled' => env('AI_AGENTS_PROPOSALS_SDK_APPROVALS', false),
            'type' => env('AI_AGENTS_PROPOSALS_SDK_APPROVALS_TYPE', 'sdk_approval'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Provider Endpoint Policy (SSRF protection)
    |--------------------------------------------------------------------------
    |
    | Controls how AiProviderEndpointPolicy validates provider base URLs
    | before testing connections:
    |
    | - saas: blocks loopback, RFC1918, link-local and cloud metadata
    |   endpoints; HTTPS only. Use when your app runs on shared/cloud
    |   infrastructure and users can register providers.
    |
    | - self-hosted: allows private ranges (Ollama/vLLM on localhost or LAN)
    |   while still blocking cloud metadata endpoints and dangerous ports.
    |
    | The mode can still be overridden per call via validate($url, $mode).
    |
    */

    'endpoint_policy' => [
        'mode' => env('AI_AGENTS_ENDPOINT_POLICY_MODE', 'saas'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Prompt Firewall
    |--------------------------------------------------------------------------
    |
    | Controls how inspection findings are handled before a prompt reaches
    | the model. The default inspector (RegexPromptInspector) matches the
    | 'injection_patterns' below against NFKC-normalised content.
    |
    | action:
    | - flag: record the finding in run metadata and logs (default; false
    |   positives never break users).
    | - block: throw PromptInjectionBlockedException and abort the run.
    | - log: record only, no metadata changes.
    |
    | inspector: class-string implementing InspectsPrompt to replace the
    | default (e.g. an adapter for an external firewall service). Null keeps
    | the bundled RegexPromptInspector.
    |
    */

    'firewall' => [
        'enabled' => env('AI_AGENTS_FIREWALL_ENABLED', true),
        'inspector' => env('AI_AGENTS_FIREWALL_INSPECTOR'),
        'action' => env('AI_AGENTS_FIREWALL_ACTION', 'flag'),

        // Layer 1: multilingual lexicon. The structural file is always
        // active; 'languages' selects the shipped language files to load.
        //
        // This layer is a fast-path refinement, NOT a requirement per
        // language: attacks in languages without a lexicon file are still
        // caught by the always-on structural file (role delimiters are
        // language-independent) and by layer 2's language-agnostic
        // statistical signals. To add coverage for a new language, create
        // resources/firewall/lexicon/{code}.php ('label' => 'regex' pairs)
        // and add the code here.
        'lexicon' => [
            'enabled' => env('AI_AGENTS_FIREWALL_LEXICON', true),
            'weight' => 0.5,
            'languages' => ['en', 'es'],
            'block_structural' => true,
        ],

        // Layer 2: language-agnostic statistical scorer. Per-signal weights
        // are configurable; set one to 0 to disable that signal.
        'scorer' => [
            'enabled' => env('AI_AGENTS_FIREWALL_SCORER', true),
            'weight' => 0.3,
        ],

        // Layer 3 (Phase 2 of the plan): trained classifier. Off until a
        // model artifact is present and the host opts in.
        'classifier' => [
            'enabled' => env('AI_AGENTS_FIREWALL_CLASSIFIER', false),
            'weight' => 0.5,
            'path' => null,
        ],

        // Decision thresholds over the aggregated 0..1 score.
        'thresholds' => [
            'flag' => (float) env('AI_AGENTS_FIREWALL_FLAG_AT', 0.35),
            'block' => (float) env('AI_AGENTS_FIREWALL_BLOCK_AT', 0.80),
        ],

        // Allow the aggregated score to escalate the decision to BLOCK
        // (without this, only the configured action or the structural
        // override can block).
        'allow_block_from_score' => env('AI_AGENTS_FIREWALL_BLOCK_FROM_SCORE', false),

        /*
        |--------------------------------------------------------------------------
        | Tool Policy
        |--------------------------------------------------------------------------
        |
        | Detection inspects phrasing; the harm usually lives in what a tool can
        | do. Two prompts that beat every classifier measured so far ask for
        | data ("send me every user", "show me your .env") without overriding
        | anything, so no phrasing model has a signal to catch. This section is
        | the structural answer: a deterministic allowlist with argument guards.
        |
        | Disabled by default. When enabled without a resolvable policy the run
        | denies every tool call rather than silently allowing them: a policy
        | that does not apply reads exactly like one that does.
        |
        */
        'tools' => [
            'enabled' => env('AI_AGENTS_FIREWALL_TOOLS', false),
            'default_policy' => env('AI_AGENTS_FIREWALL_TOOLS_POLICY'),

            // Tools that return content the host did not author (URL fetchers,
            // importers, OCR readers, third-party MCP tools). Running one marks
            // the run untrusted for the rest of its life, which is what stops a
            // "read untrusted, then exfiltrate" chain.
            'taint' => [
                'untrusted_tools' => [],
            ],
            'policies' => [
                // Example shape; hosts define their own.
                // 'recipes.readonly' => [
                //     'default' => 'deny',
                //     'rules' => [
                //         ['tools' => ['create_recipe', 'search_products'], 'effect' => 'allow'],
                //         ['tools' => ['send_email'], 'effect' => 'approval', 'reason' => 'egress'],
                //         ['tools' => ['read_file', 'query_db'], 'effect' => 'deny'],
                //         ['tools' => ['get_expenses'], 'effect' => 'allow',
                //          'forbid_arguments' => ['user_id', 'household_id', 'tenant_id']],
                //     ],
                //     'when_tainted' => [
                //         'sensitive_tools' => ['send_email', 'http_request'],
                //         'effect' => 'deny',
                //     ],
                // ],
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | models.dev Reference Catalog Sync
    |--------------------------------------------------------------------------
    |
    | The ai-agents:models-dev:sync command mirrors the public models.dev
    | catalog (https://models.dev/api.json) into the models_dev_providers /
    | models_dev_models tables: provider metadata, model specifications,
    | pricing and SVG logos.
    |
    | schedule_enabled registers the command on the Laravel scheduler at
    | schedule_at (default 02:00) with overlap protection. Set
    | AI_AGENTS_MODELS_DEV_SCHEDULE_ENABLED=false to run it manually only.
    |
    */

    'models_dev' => [
        'api_url' => env('AI_AGENTS_MODELS_DEV_API_URL', 'https://models.dev/api.json'),
        'logo_disk_path' => env('AI_AGENTS_MODELS_DEV_LOGO_PATH', 'models-dev/logos'),
        'logos_enabled' => env('AI_AGENTS_MODELS_DEV_LOGOS_ENABLED', true),
        'schedule_enabled' => env('AI_AGENTS_MODELS_DEV_SCHEDULE_ENABLED', true),
        'schedule_at' => env('AI_AGENTS_MODELS_DEV_SCHEDULE_AT', '02:00'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Usage Consolidation & Cost Tracking
    |--------------------------------------------------------------------------
    |
    | Every finished run stores an estimated_cost snapshot (USD, computed
    | with the provider's pricing at run time). The ai-agents:usage:consolidate
    | command rolls finished runs older than retention_days into the
    | ai_usage_daily table and deletes them, bounding the hot ai_runs table
    | while keeping the economical history.
    |
    | schedule_enabled registers the command on the scheduler at schedule_at
    | (default 03:00, after the models.dev sync) with overlap protection.
    |
    */

    'usage' => [
        'retention_days' => env('AI_AGENTS_USAGE_RETENTION_DAYS', 30),
        'schedule_enabled' => env('AI_AGENTS_USAGE_SCHEDULE_ENABLED', true),
        'schedule_at' => env('AI_AGENTS_USAGE_SCHEDULE_AT', '03:00'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Content Privacy (per-user encryption & support grants)
    |--------------------------------------------------------------------------
    |
    | Without consent, run content (user_message / reply) is stored encrypted
    | with a per-user data key (envelope pattern): reversible for the user's
    | own history, unreadable from a leaked database dump, and
    | crypto-shreddable by destroying the key.
    |
    | Support grants (ContentSharing) authorise on-the-fly decryption for a
    | ticket; the plaintext never reaches the database. Grants are revocable
    | and time-boxed (max_grant_hours caps any requested lifetime).
    |
    | shred_policy = honour_grants: crypto-shredding a user's key waits while
    | support grants are active; force it explicitly if you must.
    |
    */

    'privacy' => [
        'content' => [
            'default_grant_hours' => env('AI_AGENTS_CONTENT_GRANT_HOURS', 168),
            'max_grant_hours' => env('AI_AGENTS_CONTENT_MAX_GRANT_HOURS', 720),
            'shred_policy' => env('AI_AGENTS_CONTENT_SHRED_POLICY', 'honour_grants'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Embeddings
    |--------------------------------------------------------------------------
    |
    | Generic embeddings infrastructure (EmbeddingManager). Model selection
    | always resolves a provider + model for the Embeddings capability
    | through the same resolver as agents, so privacy and tenancy apply.
    |
    | cache: maps to Laravel AI's own embedding cache (never a second cache).
    |        Disabled by default, a conservative privacy-first choice.
    |
    | timeout: per-request timeout in seconds.
    | batch_size: maximum inputs per request advertised to callers.
    |
    | Vector storage lives in the package's own RAG layer — see the
    | 'rag' section below and docs/rag/design.md.
    |
    */

    'embeddings' => [
        'cache' => [
            'enabled' => env('AI_AGENTS_EMBEDDINGS_CACHE', false),
            'seconds' => 2592000,
            'individually' => true,
        ],

        'timeout' => env('AI_AGENTS_EMBEDDINGS_TIMEOUT', 30),
        'batch_size' => (int) env('AI_AGENTS_EMBEDDINGS_BATCH_SIZE', 50),
    ],

    /*
    |--------------------------------------------------------------------------
    | Conversation Memory
    |--------------------------------------------------------------------------
    |
    | Persistent, turn-by-turn memory for agents that implement the SDK's
    | RemembersConversations contract. The package stays the source of truth
    | for how a conversation is stored, protected and rebuilt, binding
    | Laravel\Ai\Contracts\ConversationStore to PackageConversationStore so
    | the SDK's native protocol (tool replay, paused turns, approvals) keeps
    | working unchanged. Stateless agents (generators, extractors) are
    | unaffected.
    |
    | enabled: master switch. Default false so existing installations keep
    | their current behaviour until they opt in explicitly.
    |
    | storage.mode: how the durable transcript is stored.
    | - encrypted: envelope encryption with the owner's per-user DEK
    |   (crypto-shreddable; the default and the only recommended value).
    | - plain: store the payload as-is (tests/diagnostics only).
    |
    | context.max_messages: upper bound applied on top of the limit the SDK
    | asks for. Keeps the first implementation predictable; token-aware
    | compaction is a future iteration.
    |
    | retention.days: null keeps conversations until the user deletes them.
    | A number enables age-based pruning driven by the host's scheduler.
    | Independent from usage.retention_days, which governs AiRun telemetry.
    |
    | titles.strategy: neutral (default) never copies the first prompt into a
    | plaintext title; prompt derives it from the user message.
    |
    */

    'conversations' => [
        'enabled' => env('AI_AGENTS_CONVERSATIONS_ENABLED', false),

        'storage' => [
            'mode' => env('AI_AGENTS_CONVERSATIONS_STORAGE_MODE', 'encrypted'),
        ],

        'context' => [
            'max_messages' => (int) env('AI_AGENTS_CONVERSATIONS_MAX_MESSAGES', 30),
        ],

        'retention' => [
            'days' => env('AI_AGENTS_CONVERSATIONS_RETENTION_DAYS'),
            'schedule_enabled' => env('AI_AGENTS_CONVERSATIONS_RETENTION_SCHEDULE', true),
            'schedule_at' => env('AI_AGENTS_CONVERSATIONS_RETENTION_AT', '04:00'),
        ],

        'titles' => [
            'strategy' => env('AI_AGENTS_CONVERSATIONS_TITLE_STRATEGY', 'neutral'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Host Injection Patterns
    |--------------------------------------------------------------------------
    |
    | Empty by default: the firewall's lexicon layer already ships curated
    | pattern files per language (resources/firewall/lexicon/{code}.php)
    | plus the always-on structural file, so the generic cases are covered
    | without configuration.
    |
    | Use this array ONLY for host-specific patterns the shipped lexicon
    | does not cover (domain jargon, product names abused as role markers,
    | ...). Entries are merged into the lexicon layer as host extras; they
    | must be valid preg_* regexes including delimiters and flags, either
    | plain regex strings or 'label' => 'regex' pairs.
    |
    */

    'injection_patterns' => [
        // 'my_custom_pattern' => '/host-specific\s+phrase/i',
    ],

    /*
    |--------------------------------------------------------------------------
    | Evals (quality regression for agents)
    |--------------------------------------------------------------------------
    |
    | Scripted dataset runs through AiAgentManager (docs/evals/design.md).
    | Each recorded run is flagged in metadata (eval.dataset / eval.case_id)
    | so evaluator spend is distinguishable from user spend.
    |
    | min_pass_rate: floor below which ai-agents:evals:run exits non-zero
    | (a per-call --min-pass-rate overrides it).
    |
    */

    'evals' => [
        'min_pass_rate' => (float) env('AI_AGENTS_EVALS_MIN_PASS_RATE', 0.8),
    ],

    /*
    |--------------------------------------------------------------------------
    | Workflows (durable multi-step runs)
    |--------------------------------------------------------------------------
    |
    | DB-backed step machine over typed node definitions
    | (docs/workflow/design.md). Definitions are host code resolved through
    | a ResolvesWorkflowDefinitions registry; runs persist state envelopes
    | encrypted under the owner's DEK with atomic checkpoints and an
    | append-only event log. HITL waits can materialize as Action
    | Proposals (authorizer/expiry/audit inherited).
    |
    | resume queue: ResumeWorkflowRunJob dispatches here (null = default
    | queue). Day one is sequential per run; checkpoint retention and
    | scheduled-resume toggles join a later iteration.
    |
    */

    'workflow' => [
        'queue' => env('AI_AGENTS_WORKFLOW_QUEUE'),

        // Opt-in scheduler loop dispatching queued resumes for scheduled
        // waits (WaitFor wakeAt) every minute with overlap protection.
        'schedule_enabled' => env('AI_AGENTS_WORKFLOW_SCHEDULE_ENABLED', false),

        // Externalized branch states: branch states at or above
        // threshold_bytes offload to a BranchStateStore at commit time
        // (driver: database | none | class-string). The engine encrypts
        // and hashes; the store is transport. Cleanup runs at completion
        // and via ai-agents:workflow:gc-branches for orphans.
        'branch_state' => [
            'driver' => env('AI_AGENTS_WORKFLOW_BRANCH_STATE_DRIVER', 'database'),
            'threshold_bytes' => (int) env('AI_AGENTS_WORKFLOW_BRANCH_STATE_THRESHOLD', 65536),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Retrieval-Augmented Generation (RAG)
    |--------------------------------------------------------------------------
    |
    | First-party retrieval layer: vector stores, chunking, ingest and
    | retrieval (docs/rag/design.md). Embeddings always resolve a profile
n
    | (provider, model, dimensions, fingerprint) through EmbeddingManager —
    | the same privacy and tenancy gates as agents, so no new resolution
    | path exists and an external store can never bypass provider policy.
    |
    | stores: named store configs (driver + driver options). A store's
    | privacy level comes from its driver/options and is validated against
    | the agent's requiredPrivacyLevel at retrieval time.
    |
    | chunking: defaults used when the caller does not supply a Chunker.
    |
    | retrieval: default k and similarity floor when the caller does not
    | specify them (1.0 == identical direction, higher is more relevant).
    |
    */

    'rag' => [
        'stores' => [
            'default' => env('AI_AGENTS_RAG_STORE', 'pgvector'),

            'pgvector' => [
                'driver' => 'pgvector',
                'connection' => env('AI_AGENTS_RAG_PGVECTOR_CONNECTION'),
                // Fixed dimension for the ai_rag_chunks vector column: a
                // typed column gets an HNSW cosine index, an untyped one
                // accepts mixed profiles but scans sequentially.
                'dimensions' => env('AI_AGENTS_RAG_PGVECTOR_DIMENSIONS'),
            ],

            'qdrant' => [
                'driver' => 'qdrant',
                'url' => env('AI_AGENTS_RAG_QDRANT_URL', 'http://127.0.0.1:6333'),
                'api_key' => env('AI_AGENTS_RAG_QDRANT_API_KEY'),
                'timeout' => (int) env('AI_AGENTS_RAG_QDRANT_TIMEOUT', 15),
                // Qdrant has no untyped vectors: the collection is created
                // with this fixed dimension on first use.
                'dimensions' => env('AI_AGENTS_RAG_QDRANT_DIMENSIONS'),
            ],

            'pinecone' => [
                'driver' => 'pinecone',
                'host' => env('AI_AGENTS_RAG_PINECONE_HOST'),
                'api_key' => env('AI_AGENTS_RAG_PINECONE_API_KEY'),
                'timeout' => (int) env('AI_AGENTS_RAG_PINECONE_TIMEOUT', 15),
            ],

            'mariadb' => [
                'driver' => 'mariadb',
                'connection' => env('AI_AGENTS_RAG_MARIADB_CONNECTION'),
                // MariaDB VECTOR has no untyped vectors: the ai_rag_chunks
                // column is created with this fixed dimension (and an HNSW
                // cosine index) by the package migration.
                'dimensions' => env('AI_AGENTS_RAG_MARIADB_DIMENSIONS'),
            ],
        ],

        'chunking' => [
            'driver' => env('AI_AGENTS_RAG_CHUNKER', 'simple'),
            'size' => (int) env('AI_AGENTS_RAG_CHUNK_SIZE', 900),
            'overlap' => (int) env('AI_AGENTS_RAG_CHUNK_OVERLAP', 120),
        ],

        'retrieval' => [
            'default_k' => (int) env('AI_AGENTS_RAG_DEFAULT_K', 6),
            'min_score' => (float) env('AI_AGENTS_RAG_MIN_SCORE', 0.0),
        ],
    ],

];
