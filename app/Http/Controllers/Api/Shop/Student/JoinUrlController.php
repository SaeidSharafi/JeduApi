<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Shop\Student;

use App\Actions\Shop\Student\GetJoinUrlAction;
use App\Contracts\ApiResponseInterface;
use App\Exceptions\EnrollmentAccessDeniedException;
use App\Exceptions\Integrations\ResourceNotProvisionedException;
use App\Exceptions\Integrations\UnrecoverableProvisioningException;
use App\Http\Controllers\Controller;
use App\Models\Enrollment;
use App\Services\Enrollment\EnrollmentAccessState;
use Exception;
use InvalidArgumentException;

/**
 * @group Shop - Student - Seminars
 *
 * @subgroup Join URL
 *
 * @authenticated user
 */
final class JoinUrlController extends Controller
{
    /**
     * Get join URL for a live session enrollment.
     *
     * Returns a time-limited join URL for Skyroom live sessions, and the Niliroom meeting join
     * URL for `live_session_niliroom` seminars.
     *
     * @responseFile resources/responses/shop/my-courses/join.json
     *
     * @response 404 {"message": "Enrollment not found."}
     * @response 422 {"message": "The enrollment access window has expired or has not started."}
     * @response 422 {"message": "Delivery method does not support join URLs."}
     * @response 503 {"message": "Niliroom nili_room_id is missing from delivery option details."}
     * @response 503 {"message": "Niliroom is not configured."}
     */
    public function __invoke(
        Enrollment $enrollment,
        GetJoinUrlAction $action,
        EnrollmentAccessState $accessState,
    ): ApiResponseInterface {
        if ($enrollment->customer_id !== auth()->id()) {
            return apiResponse()->notFound();
        }

        // The join URL is real access: refuse an ended, future or missing
        // window before the delivery method can issue one.
        try {
            $accessState->assertCanEnter($enrollment);
        } catch (EnrollmentAccessDeniedException|UnrecoverableProvisioningException $e) {
            return apiResponse()->validationError($e->getMessage());
        }

        try {
            $joinUrlData = $action->handle($enrollment);
        } catch (ResourceNotProvisionedException $e) {
            return apiResponse()->error($e->getMessage(), $e->status(), $e->debugContext());
        } catch (InvalidArgumentException $e) {
            return apiResponse()->validationError($e->getMessage());
        } catch (Exception $e) {
            report($e);

            return apiResponse()->serverError();
        }

        return apiResponse()->success($joinUrlData);
    }
}
