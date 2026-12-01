<?php

declare(strict_types=1);

namespace App\Data\Shop\Teacher;

use Spatie\LaravelData\Data;
use Spatie\LaravelData\DataCollection;

/**
 * The one header returned by the course list, the course detail, and the
 * grades/attendance pages.
 *
 * Dates stay Jalali (`YYYY-MM-DD`), matching the rest of the instructor API.
 * `students_count` is null when the source cannot tell us the number; a real
 * zero is kept as zero.
 */
final class InstructorCourseData extends Data
{
    /**
     * @param  DataCollection<int, InstructorNameData>  $instructors
     */
    public function __construct(
        public string $id,
        public string $title,
        public string $status,
        public ?string $code,
        public ?string $term,
        public ?string $start_date,
        public ?string $end_date,
        public ?string $delivery_method,
        public ?string $thumbnail_url,
        public string $source,
        public ?string $public_url,
        public ?int $students_count,
        public DataCollection $instructors,
        public ?int $capacity,
        public InstructorCourseCapabilitiesData $capabilities,
        public ?string $product_delivery_option_uuid,
    ) {}
}
