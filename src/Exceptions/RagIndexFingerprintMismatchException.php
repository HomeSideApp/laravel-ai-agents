<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Exceptions;

/**
 * The query was embedded in a different space than the stored chunks.
 *
 * Retrieval across embedding spaces is wrong by construction, so this
 * never degrades silently: the index needs re-embedding (ai:rag:reindex,
 * or re-ingest the affected documents) with the current profile.
 */
final class RagIndexFingerprintMismatchException extends \RuntimeException {}
