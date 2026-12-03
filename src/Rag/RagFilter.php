<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Rag;

/**
 * Scope selector applied to every VectorStore operation.
 *
 * All operations — upsert, search, deletes — must honour every present
 * field; a driver that leaks results across tenants or users fails the
 * conformance suite, never production. Null means "not constrained by
 * this dimension", never "wildcard in a production tenant".
 */
final readonly class RagFilter
{
    public function __construct(
        public string $collection = 'default',
        public int|string|null $tenantId = null,
        public int|string|null $userId = null,
    ) {}

    public static function collection(string $collection): self
    {
        return new self(collection: $collection);
    }

    public function forTenant(int|string $tenantId): self
    {
        return new self($this->collection, $tenantId, $this->userId);
    }

    public function forUser(int|string $userId): self
    {
        return new self($this->collection, $this->tenantId, $userId);
    }

    /**
     * The dimensions that can narrow a scope, in priority order.
     *
     * @return list<string>
     */
    public function constrainedBy(): array
    {
        $constraints = ['collection'];

        if ($this->tenantId !== null) {
            $constraints[] = 'tenant';
        }

        if ($this->userId !== null) {
            $constraints[] = 'user';
        }

        return $constraints;
    }
}
