<?php

declare(strict_types=1);

namespace App\Data\Shop\Teacher;

use Spatie\LaravelData\Data;

final class InstructorCourseCapabilityData extends Data
{
    public function __construct(
        public bool $enabled,
        public ?string $reason,
        public ?string $reason_label,
    ) {}
}
