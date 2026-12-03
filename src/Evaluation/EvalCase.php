<?php

declare(strict_types=1);

namespace HomeSide\AiAgents\Evaluation;

/**
 * One evaluation test case.
 *
 * `$expected` is assertion-shaped, not free prose: text assertions read a
 * string, structured assertions read an array of field expectations. Case
 * options refine the runtime context (module, privacy requirement) without
 * redefining it per assertion.
 */
final readonly class EvalCase
{
    /**
     * @param  mixed  $expected  Assertion-specific payload (string for text
     *                           assertions, array{field?: mixed} for the
     *                           structured assertion; null when unused).
     * @param  array<string, mixed>  $options  Per-case runtime overrides:
     *                                         `module`, private
     *                                         `requiredPrivacyLevel`
     *                                         (class-string) — the
     *                                         runner maps known keys
     *                                         only.
     */
    public function __construct(
        public string $id,
        public string $input,
        public mixed $expected = null,
        public array $options = [],
        public ?string $description = null,
    ) {}
}
