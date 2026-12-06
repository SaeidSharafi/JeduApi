<?php

declare(strict_types=1);

namespace App\Data\Shop\Student\Enrollment;

use Spatie\LaravelData\Data;

/**
 * One LMS Eight module row as the panel shows it.
 *
 * Progress module ids are provider strings (`lesson_1`) and statuses are not
 * Moodle's integer activity states, so this cannot reuse EnrollmentQuizData.
 */
final class EnrollmentModuleProgressData extends Data
{
    public function __construct(
        public string $id,
        public string $type,
        public string $title,
        public string $status,
        public ?float $progress_percent = null,
        public ?string $url = null,
        public ?float $grade_percent = null,
    ) {}
}
