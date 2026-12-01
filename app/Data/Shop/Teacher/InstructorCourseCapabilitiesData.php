<?php

declare(strict_types=1);

namespace App\Data\Shop\Teacher;

use Spatie\LaravelData\Data;

final class InstructorCourseCapabilitiesData extends Data
{
    public function __construct(
        public InstructorCourseCapabilityData $grades,
        public InstructorCourseCapabilityData $attendance,
        public InstructorCourseSsoCapabilityData $sso,
    ) {}
}
