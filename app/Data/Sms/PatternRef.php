<?php

declare(strict_types=1);

namespace App\Data\Sms;

/**
 * One provider pattern plus the semantic order of its variables.
 *
 * `variables` is the ordered list of names the approved template expects, for
 * example `['order_id', 'amount']`. The adapter maps that order onto its own
 * request format (named, ordered or positional), so a notification only ever
 * declares semantic values.
 */
final readonly class PatternRef
{
    /**
     * @param  list<string>  $variables
     */
    public function __construct(
        public string $code,
        public array $variables = [],
    ) {}
}
