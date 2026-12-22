<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Shop\Student;

use App\Actions\Shop\Student\GetEnrollmentDetailAction;
use App\Actions\Shop\Student\ListStudentEnrollmentsAction;
use App\Actions\Shop\Student\QueueCourseProgressRefreshAction;
use App\Contracts\ApiResponseInterface;
use App\Data\Shop\Student\Enrollment\EnrollmentData;
use App\Enums\Product\ProductableEnum;
use App\Http\Controllers\Controller;
use App\Models\Enrollment;
use App\Models\User;
use App\Services\Enrollment\EnrollmentCourseResolver;

/**
 * @group Shop - Student - Courses
 *
 * @authenticated user
 */
final class CourseController extends Controller
{
    /**
     * Get a paginated list of the authenticated user's course enrollments.
     *
     * Only enrollments whose product is of course type are returned; seminars and digital
     * assets have their own listings.
     *
     * @queryParam filter[fulfillment_type] string Filter by fulfillment type. Example: digital
     * @queryParam filter[name] string Filter by product name. Example: Course Name
     * @queryParam filter[category] string Filter by enrolled school's root category slug. Example: programming
     * @queryParam page integer Page number for pagination. Example: 1
     * @queryParam per_page integer Number of results per page. Example: 15
     *
     * @responseFile 200 resources/responses/shop/courses/index.json
     */
    public function index(ListStudentEnrollmentsAction $action): ApiResponseInterface
    {
        /** @var User $user */
        $user = auth()->user();

        $enrollments = $action->handle(
            $user,
            ProductableEnum::COURSE,
            request()->array('filter'),
            request()->integer('per_page', config('app.page_size')),
        );

        return apiResponse()->success(
            EnrollmentData::collect($enrollments),
            metadata: ['categories' => $action->categoriesFor($user)],
        );
    }

    /**
     * Show a specific course enrollment.
     *
     * Retrieve detailed information, including the enrolled course, teachers and related Moodle progress, for a
     * single course enrollment owned by the authenticated user.
     *
     * @responseFile 200 resources/responses/shop/courses/show.json
     *
     * @response 404 {"message": "Enrollment not found."}
     */
    public function show(
        Enrollment $enrollment,
        GetEnrollmentDetailAction $action,
        QueueCourseProgressRefreshAction $refresh,
        EnrollmentCourseResolver $courses,
    ): ApiResponseInterface {
        /** @var User $user */
        $user = auth()->user();

        if ($user->id                                            !== $enrollment->customer_id
            || $courses->resolve($enrollment)->productableType() !== ProductableEnum::COURSE
        ) {
            return apiResponse()->notFound(__('messages.enrollments.not_found'));
        }

        $enrollment->loadMissing([
            'productDeliveryOption.product.productableWithAllRelations',
            'productDeliveryOption.product.categories' => fn ($query) => $query
                ->whereNull('categories.parent_id')
                ->orderBy('categories.id'),
            'productDeliveryOption.teachers.media',
            'orderItem.vendor',
        ]);

        $refresh->handle($enrollment);

        return apiResponse()->success($action->handle($enrollment));
    }
}
