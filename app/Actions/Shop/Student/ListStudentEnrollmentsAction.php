<?php

declare(strict_types=1);

namespace App\Actions\Shop\Student;

use App\Enums\Product\ProductableEnum;
use App\Exceptions\Integrations\UnrecoverableProvisioningException;
use App\Models\Enrollment;
use App\Models\User;
use App\Services\Enrollment\AccessWindowResolver;
use App\Services\Enrollment\EnrollmentAccessState;
use Illuminate\Pagination\LengthAwarePaginator;

final readonly class ListStudentEnrollmentsAction
{
    public function __construct(
        private RedactStudentEnrollmentResultsAction $redactResults,
        private EnrollmentAccessState $accessState,
        private AccessWindowResolver $windows,
    ) {}

    /**
     * Paginate the given customer's enrollments of a single productable type.
     *
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<int, Enrollment>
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
                            });
                    });
                });

                if ($productableType !== ProductableEnum::COURSE) {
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
            ->with(['productDeliveryOption.product.productableWithAllRelations', 'productDeliveryOption.teachers.media'])
            ->with(['orderItem.vendor'])
            ->paginate($perPage)
            ->withQueryString();

        $enrollments->setCollection($enrollments->getCollection()->map(
            fn (Enrollment $enrollment): Enrollment => $this->projectAccess($this->redactResults->handle($enrollment))
        ));

        return $enrollments;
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
