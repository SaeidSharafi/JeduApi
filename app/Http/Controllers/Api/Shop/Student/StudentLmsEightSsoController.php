<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Shop\Student;

use App\Actions\Shop\Student\CreateLmsEightSsoUrlAction;
use App\Contracts\ApiResponseInterface;
use App\Exceptions\Integrations\UnrecoverableProvisioningException;
use App\Http\Controllers\Controller;
use App\Models\User;

/**
 * @group Shop - Student - LMS Eight
 *
 * @authenticated user
 */
final class StudentLmsEightSsoController extends Controller
{
    /**
     * Create a course-less LMS Eight SSO URL.
     *
     * The authenticated learner can enter LMS Eight without choosing an
     * enrollment or course. The provider opens its own panel; the returned URL
     * is single-use and must be navigated to directly.
     *
     * @responseFile resources/responses/shop/enrollments/lms-eight-generic-sso.json
     *
     * @response 422 {"message": "LMS Eight is not configured."}
     * @response 403 {"message": "Your profile is incomplete. Please complete your profile to proceed.", "error_code": "PROFILE_INCOMPLETE"}
     */
    public function __invoke(CreateLmsEightSsoUrlAction $action): ApiResponseInterface
    {
        /** @var User $user */
        $user = auth()->user();

        try {
            return apiResponse()->success($action->handle($user));
        } catch (UnrecoverableProvisioningException $exception) {
            return apiResponse()->validationError($exception->getMessage());
        }
    }
}
