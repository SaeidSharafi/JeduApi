<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin\Enrollment;

use App\Actions\Admin\Enrollment\RefreshEnrollmentProgressAction;
use App\Contracts\ApiResponseInterface;
use App\Http\Controllers\Controller;
use App\Models\Enrollment;
use Illuminate\Support\Facades\Gate;

/**
 * @group Admin - Enrollment
 *
 * @subgroup Enrollment Progress
 *
 * @authenticated
 */
final class RefreshEnrollmentProgressController extends Controller
{
    /**
     * Force an LMS Eight progress refresh for support.
     *
     * Unlike the panel read path, this dispatch is not throttled.
     *
     * @responseFile 200 resources/responses/admin/enrollment/refresh-progress.json
     * @responseFile 403 resources/responses/403.json
     * @responseFile 404 resources/responses/404.json
     * @responseFile 422 resources/responses/422.json
     */
    public function __invoke(Enrollment $enrollment, RefreshEnrollmentProgressAction $action): ApiResponseInterface
    {
        Gate::authorize('refreshProgress', $enrollment);

        $result = $action->handle($enrollment);

        return apiResponse()->success(
            data: $result,
            message: $result['message'],
        );
    }
}
