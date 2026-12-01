<?php

declare(strict_types=1);

namespace App\Actions\Shop\Teacher;

use App\Data\Shop\Teacher\InstructorCourseData;
use App\Enums\Product\ProductableEnum;
use App\Models\ProductDeliveryOption;
use App\Models\Teacher;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * Builds the instructor course list as a union of IMS and Shop courses.
 *
 * A Shop delivery option whose `ims_course_code` matches an IMS row is the same
 * course (`shop_ims`); unmatched Shop delivery options and IMS rows become
 * one-sided rows. The merged set is filtered and ordered in memory, then sliced
 * into a paginator whose total and page boundaries come from that snapshot.
 */
final readonly class ListTeacherCoursesAction
{
    public function __construct(
        private GetTeacherImsCoursesAction $getImsCourses,
        private BuildInstructorCourseDataAction $buildCourse,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return array{courses: LengthAwarePaginator<int, InstructorCourseData>, ims_available: bool}
     */
    public function handle(
        User $user,
        Teacher $teacher,
        array $filters,
        ?string $period,
        int $perPage,
    ): array {
        $ims      = $this->getImsCourses->handle($user);
        $shopPdos = $this->shopCourses($teacher);

        [$matchedPdos, $shopOnlyPdos] = $this->splitShopCourses($shopPdos, $ims['courses']);

        $rows = [];

        foreach ($ims['courses'] as $code => $imsCourse) {
            $productDeliveryOption = $matchedPdos[$code] ?? null;

            $rows[] = $this->row($productDeliveryOption, $imsCourse, $ims['available']);
        }

        foreach ($shopOnlyPdos as $productDeliveryOption) {
            $rows[] = $this->row($productDeliveryOption, null, $ims['available']);
        }

        $nameFilter = data_get($filters, 'name');

        $rows = $this->filterRows(
            $rows,
            $period,
            is_string($nameFilter) ? $nameFilter : null,
        );
        $rows = $this->sortRows($rows);

        $page    = LengthAwarePaginator::resolveCurrentPage();
        $perPage = max(1, $perPage);

        $paginator = new LengthAwarePaginator(
            collect($rows)->forPage($page, $perPage)->pluck('course')->values(),
            count($rows),
            $perPage,
            $page,
            ['path' => LengthAwarePaginator::resolveCurrentPath()],
        );

        $paginator->withQueryString();

        return [
            'courses'       => $paginator,
            'ims_available' => $ims['available'],
        ];
    }

    /**
     * @return EloquentCollection<int, ProductDeliveryOption>
     */
    private function shopCourses(Teacher $teacher): EloquentCollection
    {
        return $teacher->products()
            ->with(['product.productable.media', 'product.term', 'teachers'])
            ->whereHas('product', fn (Builder $query): Builder => $query
                ->where('productable_type', ProductableEnum::COURSE->value))
            ->orderBy('product_delivery_options.id')
            ->get();
    }

    /**
     * @param  EloquentCollection<int, ProductDeliveryOption>  $shopPdos
     * @param  array<string, array<string, mixed>>  $imsCourses
     * @return array{array<string, ProductDeliveryOption>, array<int, ProductDeliveryOption>}
     */
    private function splitShopCourses(
        EloquentCollection $shopPdos,
        array $imsCourses,
    ): array {
        $matchedPdos = [];
        $shopOnly    = [];
        $seen        = [];

        foreach ($shopPdos as $productDeliveryOption) {
            $code = $productDeliveryOption->ims_course_code;
            $key  = $code !== '' ? $code : $productDeliveryOption->uuid;

            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;

            if ($code !== '' && isset($imsCourses[$code])) {
                $matchedPdos[$code] = $productDeliveryOption;

                continue;
            }

            $shopOnly[] = $productDeliveryOption;
        }

        return [$matchedPdos, $shopOnly];
    }

    /**
     * @param  array<string, mixed>|null  $imsCourse
     * @return array{course: InstructorCourseData, is_current: bool, start_sort: ?string, search: string}
     */
    private function row(
        ?ProductDeliveryOption $productDeliveryOption,
        ?array $imsCourse,
        bool $imsAvailable,
    ): array {
        $course = $this->buildCourse->handle($productDeliveryOption, $imsCourse, $imsAvailable);

        $search = mb_strtolower(mb_trim(implode(' ', array_filter([
            $course->title,
            $productDeliveryOption?->product?->name,
        ]))));

        return [
            'course'     => $course,
            'is_current' => $this->buildCourse->isCurrent($productDeliveryOption, $imsCourse),
            'start_sort' => $this->buildCourse->startSort($productDeliveryOption, $imsCourse),
            'search'     => $search,
        ];
    }

    /**
     * @param  array<int, array{course: InstructorCourseData, is_current: bool, start_sort: ?string, search: string}>  $rows
     * @return array<int, array{course: InstructorCourseData, is_current: bool, start_sort: ?string, search: string}>
     */
    private function filterRows(array $rows, ?string $period, ?string $name): array
    {
        $name = $name !== null && mb_trim($name) !== '' ? mb_strtolower(mb_trim($name)) : null;

        return array_values(array_filter(
            $rows,
            function (array $row) use ($period, $name): bool {
                if ($period === 'current' && ! $row['is_current']) {
                    return false;
                }

                if ($period === 'past' && $row['is_current']) {
                    return false;
                }

                if ($name === null) {
                    return true;
                }

                return str_contains($row['search'], $name);
            },
        ));
    }

    /**
     * A total order is mandatory: without the key tie-breaker two courses that
     * share a start date could swap between pages.
     *
     * @param  array<int, array{course: InstructorCourseData, is_current: bool, start_sort: ?string, search: string}>  $rows
     * @return array<int, array{course: InstructorCourseData, is_current: bool, start_sort: ?string, search: string}>
     */
    private function sortRows(array $rows): array
    {
        usort($rows, static function (array $left, array $right): int {
            if ($left['is_current'] !== $right['is_current']) {
                return $left['is_current'] ? -1 : 1;
            }

            $leftStart  = $left['start_sort'];
            $rightStart = $right['start_sort'];

            if ($leftStart !== $rightStart) {
                if ($leftStart === null) {
                    return 1;
                }

                if ($rightStart === null) {
                    return -1;
                }

                return strcmp($rightStart, $leftStart);
            }

            return strcmp($left['course']->id, $right['course']->id);
        });

        return $rows;
    }
}
