<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Evaluation;

use InvalidArgumentException;

/**
 * Loads evaluation datasets from host files.
 *
 * Day-one formats: `.json` and `.php` array files. The format is inferred
 * from the extension so a dataset never travels without its file; unknown
 * extensions are construction errors.
 */
final class DatasetLoader
{
    public static function load(string $path): EvalDataset
    {
        if (! is_file($path)) {
            throw new InvalidArgumentException(sprintf('Dataset file [%s] not found.', $path));
        }

        $payload = match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
            'json' => json_decode((string) file_get_contents($path), true),
            'php' => require $path,
            default => throw new InvalidArgumentException(
                sprintf('Unsupported dataset format [%s]: use .json or .php.', pathinfo($path, PATHINFO_EXTENSION)),
            ),
        };

        if (! is_array($payload) || ! isset($payload['key']) || ! isset($payload['cases'])) {
            throw new InvalidArgumentException(sprintf('Dataset file [%s] must provide key and cases.', $path));
        }

        $cases = [];

        foreach ($payload['cases'] as $case) {
            $cases[] = new EvalCase(
                id: (string) ($case['id'] ?? ''),
                input: (string) ($case['input'] ?? ''),
                expected: $case['expected'] ?? null,
                options: (array) ($case['options'] ?? []),
                description: isset($case['description']) ? (string) $case['description'] : null,
            );
        }

        return new EvalDataset((string) $payload['key'], $cases);
    }
}
