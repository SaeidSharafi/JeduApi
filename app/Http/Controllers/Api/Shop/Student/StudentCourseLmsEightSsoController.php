<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Shop\Student;

use App\Actions\Shop\Student\GetLmsEightEntryUrlAction;
use App\Contracts\ApiResponseInterface;
use App\Exceptions\EnrollmentAccessDeniedException;
use App\Exceptions\Integrations\UnrecoverableProvisioningException;
use App\Http\Controllers\Controller;
use App\Models\Enrollment;
use Illuminate\Http\Request;

/**
 * @group Shop - Student - Courses
 *
 * @authenticated user
 */
final class StudentCourseLmsEightSsoController extends Controller
{
    /**
     * Create a one-time LMS Eight course entry URL.
     *
     * Mints a fresh single-use ticket for a provisioned LMS Eight enrollment.
     * The browser must navigate to the returned URL directly: the first request
     * consumes it. The API never fetches, caches or logs the URL.
     *
     * @responseFile resources/responses/shop/enrollments/lms-eight-sso.json
     *
     * @response 404 {"message": "Enrollment not found."}
     * @response 422 {"message": "This enrollment is not an LMS Eight enrollment."}
     * @response 422 {"message": "LMS Eight provisioning is incomplete for this enrollment."}
     * @response 422 {"message": "The enrollment access window has expired or has not started."}
     */
    public function __invoke(
        Request $request,
        Enrollment $enrollment,
        GetLmsEightEntryUrlAction $action,
    ): ApiResponseInterface {
        if ($enrollment->customer_id !== $request->user()?->id) {
            return apiResponse()->notFound(__('messages.enrollments.not_found'));
        }

        try {
            return apiResponse()->success($action->handle($enrollment));
        } catch (EnrollmentAccessDeniedException|UnrecoverableProvisioningException $e) {
            return apiResponse()->validationError($e->getMessage());
        }
    }
}
