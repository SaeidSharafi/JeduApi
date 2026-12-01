<?php

declare(strict_types=1);

namespace App\Actions\Shop\Teacher;

use App\Data\Shop\Teacher\InstructorCourseData;
use App\Enums\Product\ProductableEnum;
use App\Models\ProductDeliveryOption;
use App\Models\Teacher;
use Illuminate\Database\Eloquent\Builder;

/**
 * Builds the unified course header for a course code when the caller already
 * has the IMS course payload (the grades and attendance pages do).
 *
 * It only needs a local delivery option lookup; no second IMS request is made.
 */
final readonly class BuildInstructorCourseHeaderAction
{
    public function __construct(
        private BuildInstructorCourseDataAction $buildCourse,
    ) {}

    /**
     * @param  array<string, mixed>|null  $imsCourse
     */
    public function handle(
        Teacher $teacher,
        string $courseCode,
        ?array $imsCourse,
        bool $imsAvailable = true,
    ): InstructorCourseData {
        $productDeliveryOption = ProductDeliveryOption::query()
            ->where('details_json->ims_course_code', $courseCode)
            ->whereHas('product', fn (Builder $query): Builder => $query
                ->where('productable_type', ProductableEnum::COURSE->value))
            ->whereHas('teachers', fn (Builder $query): Builder => $query->whereKey($teacher->id))
            ->with([
                'product.productable.media',
                'product.term',
                'teachers',
            ])
            ->orderBy('id')
            ->first();

        return $this->buildCourse->handle($productDeliveryOption, $imsCourse, $imsAvailable);
    }
}
