<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One embedded chunk of a host document, persisted for retrieval.
 *
 * Scope is denormalised (collection + user_id + tenant_id when the tenant
 * migration is loaded) so every VectorStore operation filters by it
 * directly; scope hygiene is a package invariant asserted by the shared
 * conformance suite.
 *
 * @property string $id The unique identifier for the chunk (UUID).
 * @property string $collection The logical collection name.
 * @property string|null $user_id The owning user (scope).
 * @property string $document_key Host-controlled document identity.
 * @property int $chunk_index Position within the document.
 * @property string $text Chunk text; storage respects the content-mode policy.
 * @property array<string, mixed>|null $metadata Host metadata.
 * @property string|null $vector pgvector literal ('[0.1,0.2,...]').
 * @property string $profile_fingerprint Embedding space identity.
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class AiRagChunk extends Model
{
    use HasUuids;

    protected $fillable = [
        'collection',
        'user_id',
        'tenant_id',
        'document_key',
        'chunk_index',
        'text',
        'metadata',
        'vector',
        'profile_fingerprint',
    ];

    /**
     * Get the attribute casts for the model.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'chunk_index' => 'integer',
            'metadata' => 'array',
        ];
    }
}
