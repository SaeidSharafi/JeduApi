<?php

declare(strict_types=1);

namespace App\Actions\Shop\Student;

use App\Data\Shop\Student\Enrollment\EnrollmentData;
use App\Enums\Product\ProductableEnum;
use App\Exceptions\Integrations\UnrecoverableProvisioningException;
use App\Models\Category;
use App\Models\Enrollment;
use App\Models\User;
use App\Services\Enrollment\AccessWindowResolver;
use App\Services\Enrollment\EnrollmentAccessState;
use App\Services\Enrollment\EnrollmentCourseResolver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;

final readonly class ListStudentEnrollmentsAction
{
    public function __construct(
        private RedactStudentEnrollmentResultsAction $redactResults,
        private EnrollmentAccessState $accessState,
        private AccessWindowResolver $windows,
        private EnrollmentCourseResolver $courses,
    ) {}

    /**
     * Paginate the given customer's enrollments of a single productable type.
     *
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<int, EnrollmentData>
     */
    public function handle(
        User $user,
        ProductableEnum $productableType,
        array $filters,
        int $perPage,
    ): LengthAwarePaginator {
        $enrollments = $user->enrollments()
            ->where(function ($query) use ($filters, $productableType): void {
                $query->whereHas('productDeliveryOption', function ($query) use ($filters, $productableType): void {
                    $query->when(data_get($filters, 'fulfillment_type'), function ($query, $fulfillmentType): void {
                        $query->where('fulfillment_type', $fulfillmentType);
                    })->whereHas('product', function ($query) use ($filters, $productableType): void {
                        $query->where('productable_type', $productableType->value)
                            ->when(data_get($filters, 'name'), function ($query, $name): void {
                                $query->whereLike('name', "%{$name}%");
                            })
                            ->when($productableType === ProductableEnum::COURSE && filled(data_get($filters, 'category')), function ($query) use ($filters): void {
                                $query->whereHas('categories', function ($query) use ($filters): void {
                                    $query->whereNull('categories.parent_id')
                                        ->where('categories.slug', data_get($filters, 'category'));
                                });
                            });
                    });
                });

                if ($productableType !== ProductableEnum::COURSE) {
                    return;
                }

                if (filled(data_get($filters, 'category'))) {
                    return;
                }

                $query->orWhere(function ($query) use ($filters): void {
                    $query->whereNull('product_delivery_option_id')
                        ->whereHas('orderItem', function ($query) use ($filters): void {
                            $query->whereNotNull('product_data_snapshot_json->historical_course')
                                ->when(data_get($filters, 'fulfillment_type'), function ($query, $fulfillmentType): void {
                                    $query->where('product_data_snapshot_json->historical_course->fulfillment_type', $fulfillmentType);
                                })
                                ->when(data_get($filters, 'name'), function ($query, $name): void {
                                    $query->where('product_data_snapshot_json->historical_course->name', 'like', "%{$name}%");
                                });
                        });
                });
            })
            ->with([
                'productDeliveryOption.product.productableWithAllRelations',
                'productDeliveryOption.product.categories' => fn ($query) => $query
                    ->whereNull('categories.parent_id')
                    ->orderBy('categories.id'),
                'productDeliveryOption.teachers.media',
            ])
            ->with(['orderItem.vendor'])
            ->paginate($perPage)
            ->withQueryString();

        $enrollments->through(function (Enrollment $enrollment): EnrollmentData {
            $course     = $this->courses->resolve($enrollment);
            $enrollment = $this->projectAccess($this->redactResults->handle($enrollment, $course));

            return EnrollmentData::forResolvedCourse($enrollment, $course);
        });

        return $enrollments;
    }

    /**
     * Return the distinct root catalog categories on the current student's enrolled courses.
     *
     * @return array<int, array{name: string, slug: string}>
     */
    public function categoriesFor(User $user): array
    {
        return Category::query()
            ->whereNull('parent_id')
            ->whereHas('products', function (Builder $products) use ($user): void {
                $products->where('productable_type', ProductableEnum::COURSE->value)
                    ->whereHas('productDeliveryOptions.enrollments', fn (Builder $enrollments): Builder => $enrollments
                        ->where('customer_id', $user->id));
            })
            ->orderBy('name')
            ->get(['name', 'slug'])
            ->map(static fn (Category $category): array => [
                'name' => $category->name,
                'slug' => $category->slug,
            ])
            ->all();
    }

    private function projectAccess(Enrollment $enrollment): Enrollment
    {
        $enrollment->enrollment_status = $this->accessState->status($enrollment);

        try {
            $window                        = $this->windows->for($enrollment);
            $enrollment->access_start_date = $window->start;
            $enrollment->access_end_date   = $window->end;
        } catch (UnrecoverableProvisioningException) {
            // Preserve the original boundaries for an invalid window; status is still derived.
        }

        return $enrollment;
    }
}
