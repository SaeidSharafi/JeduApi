<?php

declare(strict_types=1);

namespace App\Data\Shop\Student\Enrollment;

use Carbon\CarbonImmutable;
use Hekmatinasser\Verta\Verta;
use Spatie\LaravelData\Data;

/**
 * The single normalized access window the panel shows for a delivery method.
 *
 * `ends_at` is null when `is_unlimited` is true, so "no end date" can never be
 * read as "expired".
 */
final class AccessWindowData extends Data
{
    public function __construct(
        public ?Verta $starts_at,
        public ?Verta $ends_at,
        public bool $is_unlimited,
    ) {}

    public static function forBoundaries(?CarbonImmutable $start, ?CarbonImmutable $end): self
    {
        return new self(
            starts_at: $start !== null ? Verta::instance($start->startOfDay()->toDateTime()) : null,
            ends_at: $end     !== null ? Verta::instance($end->startOfDay()->toDateTime()) : null,
            is_unlimited: $end === null,
        );
    }
}
