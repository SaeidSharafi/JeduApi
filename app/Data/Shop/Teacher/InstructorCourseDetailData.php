<?php

declare(strict_types=1);

namespace App\Data\Shop\Teacher;

use Spatie\LaravelData\Data;

final class InstructorCourseDetailData extends Data
{
    public function __construct(
        public InstructorCourseData $course,
        public ?string $description,
    ) {}
}
