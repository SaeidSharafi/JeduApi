<?php

declare(strict_types=1);

namespace App\Actions\Shop\Teacher;

use App\Data\Shop\Teacher\InstructorCourseDetailData;
use App\Enums\Product\ProductableEnum;
use App\Models\ProductDeliveryOption;
use App\Models\Teacher;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Resolves one instructor course and its shared header.
 *
 * There is no identifier sniffing: the caller states what it holds. A Shop
 * delivery option UUID resolves the Shop row and enriches it with the IMS row
 * matching its code; a course code resolves the IMS row and the Shop delivery
 * option carrying that code. Both lookups are scoped to the authenticated
 * teacher.
 */
final readonly class GetTeacherCourseDetailAction
{
    public function __construct(
        private GetTeacherImsCoursesAction $getImsCourses,
        private BuildInstructorCourseDataAction $buildCourse,
    ) {}

    public function handleByUuid(User $user, Teacher $teacher, string $uuid): ?InstructorCourseDetailData
    {
        $ims = $this->getImsCourses->handle($user);

        $productDeliveryOption = $this->shopCourseQuery($teacher)
            ->where('uuid', $uuid)
            ->first();

        if ($productDeliveryOption === null) {
            return null;
        }

        $code = $productDeliveryOption->ims_course_code;

        return $this->build(
            $productDeliveryOption,
            $code !== '' ? ($ims['courses'][$code] ?? null) : null,
            $ims['available'],
        );
    }

    public function handleByCode(User $user, Teacher $teacher, string $courseCode): ?InstructorCourseDetailData
    {
        $ims = $this->getImsCourses->handle($user);

        $productDeliveryOption = $this->shopCourseQuery($teacher)
            ->where('details_json->ims_course_code', $courseCode)
            ->first();

        $imsCourse = $ims['courses'][$courseCode] ?? null;

        if ($productDeliveryOption === null && $imsCourse === null) {
            return null;
        }

        return $this->build($productDeliveryOption, $imsCourse, $ims['available']);
    }

    /**
     * @return Builder<ProductDeliveryOption>
     */
    private function shopCourseQuery(Teacher $teacher): Builder
    {
        return ProductDeliveryOption::query()
            ->whereHas('product', fn (Builder $query): Builder => $query
                ->where('productable_type', ProductableEnum::COURSE->value))
            ->whereHas('teachers', fn (Builder $query): Builder => $query->whereKey($teacher->id))
            ->with([
                'product.productable.media',
                'product.term',
                'teachers',
            ])
            ->orderBy('id');
    }

    /**
     * @param  array<string, mixed>|null  $imsCourse
     */
    private function build(
        ?ProductDeliveryOption $productDeliveryOption,
        ?array $imsCourse,
        bool $imsAvailable,
    ): InstructorCourseDetailData {
        $course = $this->buildCourse->handle($productDeliveryOption, $imsCourse, $imsAvailable);

        $description = $productDeliveryOption?->product?->short_description;

        return new InstructorCourseDetailData(
            course: $course,
            description: is_string($description) && $description !== '' ? $description : null,
        );
    }
}
