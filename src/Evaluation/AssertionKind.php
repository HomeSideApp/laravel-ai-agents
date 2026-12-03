<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Evaluation;

/**
 * The built-in assertion kinds a case's expected payload may declare.
 */
enum AssertionKind: string
{
    case Contains = 'contains';
    case ContainsAll = 'contains_all';
    case NotContains = 'not_contains';
    case Equals = 'equals';
    case Regex = 'regex';
    case MaxTokens = 'max_tokens';
}
