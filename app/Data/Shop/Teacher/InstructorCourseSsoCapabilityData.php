<?php

declare(strict_types=1);

namespace App\Data\Shop\Teacher;

use Spatie\LaravelData\Data;

final class InstructorCourseSsoCapabilityData extends Data
{
    public function __construct(
        public bool $enabled,
        public ?string $provider,
        public ?string $reason,
        public ?string $reason_label,
    ) {}
}
