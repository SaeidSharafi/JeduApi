<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin;

use App\Actions\Admin\Staff\CreateStaffLmsEightSsoUrlAction;
use App\Contracts\ApiResponseInterface;
use App\Exceptions\Integrations\UnrecoverableProvisioningException;
use App\Http\Controllers\Controller;
use App\Models\Staff;

/**
 * @group Admin - LMS Eight
 *
 * @authenticated user
 */
final class LmsEightSsoController extends Controller
{
    /**
     * Generate an LMS Eight SSO URL for a staff/admin member.
     *
     * Returns a single-use LMS Eight login URL for the authenticated staff
     * member, identified by their email. The browser must navigate to the
     * returned URL directly; the API never fetches, caches or logs it.
     *
     * @responseFile resources/responses/admin/lms-eight/sso.json
     *
     * @response 401 {"message": "Unauthenticated."}
     * @response 422 {"message": "LMS Eight is not configured."}
     * @response 422 {"message": "LMS Eight username not found for staff member."}
     */
    public function __invoke(CreateStaffLmsEightSsoUrlAction $action): ApiResponseInterface
    {
        /** @var Staff|null $staff */
        $staff = auth('staff')->user();

        if (! $staff) {
            return apiResponse()->unauthorized();
        }

        try {
            return apiResponse()->success($action->handle($staff));
        } catch (UnrecoverableProvisioningException $exception) {
            return apiResponse()->validationError($exception->getMessage());
        }
    }
}
