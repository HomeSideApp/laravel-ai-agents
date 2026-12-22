<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Execution;

use InvalidArgumentException;

/**
 * Execution context passed to an agent.
 *
 * Contains all the information needed to run an agent, including user
 * identity, optional tenant (household/team/workspace — whatever the host
 * calls it), locale, timezone, etc. The tenant is only meaningful when
 * tenant support is enabled in config('ai-agents.tenant.enabled').
 */
final readonly class AiExecutionContextData
{
    /**
     * @param  int|string  $userId  The host user identifier (integer or UUID).
     * @param  int|string|null  $tenantId  The optional tenant identifier (integer or UUID).
     * @param  int|string|null  $conversationId  The optional conversation identifier.
     * @param  list<int|string>  $participantUserIds
     * @param  string|null  $runId  The UUID of the AiRun this context belongs to, if any.
     * @param  array<string, mixed>  $extra  Extra context data.
     * @param  bool  $useTenantConfiguration  Whether tenant-scoped AI configuration (providers,
     *                                        configuration rows and extra prompts) applies.
     *                                        False keeps the tenant id for data scoping only.
     */
    public function __construct(
        public int|string $userId,
        public int|string|null $tenantId = null,
        public int|string|null $conversationId = null,
        public string $locale = 'en-US',
        public string $timezone = 'UTC',
        public array $participantUserIds = [],
        public ?string $requestId = null,
        /** @var array<string, mixed> */
        public array $extra = [],
        public ?string $runId = null,
        public bool $useTenantConfiguration = true,
    ) {}

    /**
     * Create from an HTTP request.
     */
    public static function fromRequest(
        int|string $userId,
        int|string|null $tenantId = null,
        int|string|null $conversationId = null,
        bool $useTenantConfiguration = true,
    ): self {
        $request = request();

        return new self(
            userId: $userId,
            tenantId: $tenantId,
            conversationId: $conversationId,
            locale: $request->getLocale(),
            timezone: $request->header('X-Timezone', 'UTC'),
            useTenantConfiguration: $useTenantConfiguration,
        );
    }

    /**
     * Create from an array (snake_case or camelCase keys).
     *
     * The useTenantConfiguration flag defaults to true for backwards
     * compatibility with contexts built before the flag existed.
     *
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $userId = $data['userId'] ?? $data['user_id'] ?? null;

        if (! is_int($userId) && ! is_string($userId)) {
            throw new InvalidArgumentException('An execution context array requires a userId (or user_id).');
        }

        /** @var list<int|string> $participantUserIds */
        $participantUserIds = (array) ($data['participantUserIds'] ?? $data['participant_user_ids'] ?? []);

        /** @var array<string, mixed> $extra */
        $extra = (array) ($data['extra'] ?? []);

        $runId = $data['runId'] ?? $data['run_id'] ?? null;
        $requestId = $data['requestId'] ?? $data['request_id'] ?? null;

        return new self(
            userId: $userId,
            tenantId: $data['tenantId'] ?? $data['tenant_id'] ?? null,
            conversationId: $data['conversationId'] ?? $data['conversation_id'] ?? null,
            locale: is_string($data['locale'] ?? null) ? $data['locale'] : 'en-US',
            timezone: is_string($data['timezone'] ?? null) ? $data['timezone'] : 'UTC',
            participantUserIds: $participantUserIds,
            requestId: is_string($requestId) ? $requestId : null,
            extra: $extra,
            runId: is_string($runId) ? $runId : null,
            useTenantConfiguration: (bool) ($data['useTenantConfiguration'] ?? $data['use_tenant_configuration'] ?? true),
        );
    }

    /**
     * Clone with a run ID added.
     *
     * Useful when the context is built before the AiRun is created so that
     * the manager can chain `.withRunId($run->id)` after creating the run.
     *
     * @param  string  $runId  The run UUID.
     */
    public function withRunId(string $runId): self
    {
        return new self(
            userId: $this->userId,
            tenantId: $this->tenantId,
            conversationId: $this->conversationId,
            locale: $this->locale,
            timezone: $this->timezone,
            participantUserIds: $this->participantUserIds,
            requestId: $this->requestId,
            extra: $this->extra,
            runId: $runId,
            useTenantConfiguration: $this->useTenantConfiguration,
        );
    }

    /**
     * Clone with a conversation ID set.
     *
     * Used by AiAgentManager once the conversation has been resolved and
     * authorised, so the run is recorded against the canonical conversation
     * and the SDK is told to continue it. Mirrors withRunId() and keeps the
     * object readonly.
     *
     * @param  int|string  $conversationId  The authorised conversation UUID.
     */
    public function withConversationId(int|string $conversationId): self
    {
        return new self(
            userId: $this->userId,
            tenantId: $this->tenantId,
            conversationId: $conversationId,
            locale: $this->locale,
            timezone: $this->timezone,
            participantUserIds: $this->participantUserIds,
            requestId: $this->requestId,
            extra: $this->extra,
            runId: $this->runId,
            useTenantConfiguration: $this->useTenantConfiguration,
        );
    }

    /**
     * Clone with the tenant-configuration flag set.
     */
    public function withTenantConfiguration(bool $useTenantConfiguration): self
    {
        return new self(
            userId: $this->userId,
            tenantId: $this->tenantId,
            conversationId: $this->conversationId,
            locale: $this->locale,
            timezone: $this->timezone,
            participantUserIds: $this->participantUserIds,
            requestId: $this->requestId,
            extra: $this->extra,
            runId: $this->runId,
            useTenantConfiguration: $useTenantConfiguration,
        );
    }

    /**
     * Serialize to an array for logging/debugging.
     *
     * @return array{user_id: int|string, tenant_id: int|string|null, conversation_id: int|string|null, locale: string, timezone: string, run_id: string|null, use_tenant_configuration: bool}
     */
    public function toArray(): array
    {
        return [
            'user_id' => $this->userId,
            'tenant_id' => $this->tenantId,
            'conversation_id' => $this->conversationId,
            'locale' => $this->locale,
            'timezone' => $this->timezone,
            'run_id' => $this->runId,
            'use_tenant_configuration' => $this->useTenantConfiguration,
        ];
    }
}
