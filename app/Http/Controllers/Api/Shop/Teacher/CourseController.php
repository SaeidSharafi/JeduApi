<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Shop\Teacher;

use App\Actions\Shop\Teacher\GetTeacherCourseDetailAction;
use App\Actions\Shop\Teacher\ListTeacherCoursesAction;
use App\Contracts\ApiResponseInterface;
use App\Data\Shop\Teacher\InstructorCourseData;
use App\Data\Shop\Teacher\InstructorCourseDetailData;
use App\Http\Controllers\Controller;
use App\Models\Teacher;
use App\Models\User;
use Illuminate\Support\Facades\Auth;

/**
 * @group Shop - Teacher - Courses
 *
 * The instructor "My Courses" surface.
 *
 * The list is a union of the courses the teacher teaches in the Shop and the
 * courses the IMS reports for them. Every row is the same `InstructorCourseData`
 * header used by the detail and the grades/attendance pages, and carries the
 * `capabilities` that tell the client what can be done with the course.
 *
 * The detail has two explicit lookup routes, one per identifier: a Shop
 * delivery option UUID, or a course code. There is no identifier sniffing.
 *
 * @authenticated user
 */
final class CourseController extends Controller
{
    /**
     * Get the authenticated teacher's courses.
     *
     * Merged Shop and IMS list. IMS rows supply the course dates and grading
     * capabilities; Shop rows supply the product image, public page and
     * delivery option. Rows are filtered and ordered after the merge, so a
     * page can mix both sources.
     *
     * @queryParam period string Filter courses by time period. Supported values: current, past. Example: current
     * @queryParam filter[name] string Filter by course or product name. Example: Excel
     * @queryParam page integer Page number for pagination. Example: 1
     * @queryParam per_page integer Number of results per page. Example: 15
     *
     * @responseFile 200 resources/responses/shop/teacher/courses/index.json
     */
    public function index(ListTeacherCoursesAction $action): ApiResponseInterface
    {
        [$user, $teacher] = $this->teacherContext();

        $period = request()->query('period');

        $result = $action->handle(
            $user,
            $teacher,
            request()->array('filter'),
            is_string($period) ? $period : null,
            request()->integer('per_page', config('app.page_size')),
        );

        return apiResponse()->success(
            InstructorCourseData::collect($result['courses']),
            metadata: ['ims_available' => $result['ims_available']],
        );
    }

    /**
     * Show a teacher course by Shop delivery option UUID.
     *
     * Use this route for a row whose `id` is a delivery option UUID (`source:
     * shop` without a course code). The IMS fields are added when the delivery
     * option's `ims_course_code` also exists in the teacher's IMS list.
     *
     * @urlParam deliveryOption string required The Shop delivery option UUID. Example: 01a0a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b
     *
     * @responseFile 200 resources/responses/shop/teacher/courses/show.json
     *
     * @response 404
     */
    public function show(string $deliveryOption, GetTeacherCourseDetailAction $action): ApiResponseInterface
    {
        [$user, $teacher] = $this->teacherContext();

        return $this->detailResponse($action->handleByUuid($user, $teacher, $deliveryOption));
    }

    /**
     * Show a teacher course by course code.
     *
     * Use this route for a row whose `id` is a course code (every IMS row and
     * every Shop row that has `details_json.ims_course_code`). The code is
     * resolved against the teacher's IMS list and their Shop delivery options;
     * a code belonging to neither is a 404.
     *
     * @urlParam courseCode string required The IMS course code. Example: 02-14051-288-0002
     *
     * @responseFile 200 resources/responses/shop/teacher/courses/show.json
     *
     * @response 404
     */
    public function showByCode(string $courseCode, GetTeacherCourseDetailAction $action): ApiResponseInterface
    {
        [$user, $teacher] = $this->teacherContext();

        return $this->detailResponse($action->handleByCode($user, $teacher, $courseCode));
    }

    private function detailResponse(?InstructorCourseDetailData $detail): ApiResponseInterface
    {
        if ($detail === null) {
            return apiResponse()->notFound(
                __('messages.not_found', ['model' => __('messages.models.course')]),
            );
        }

        return apiResponse()->success($detail);
    }

    /**
     * @return array{User, Teacher}
     */
    private function teacherContext(): array
    {
        /** @var User|null $user */
        $user = Auth::user();

        $teacher = $user?->teacherData;

        abort_unless($user !== null && $teacher !== null, 403);

        return [$user, $teacher];
    }
}
