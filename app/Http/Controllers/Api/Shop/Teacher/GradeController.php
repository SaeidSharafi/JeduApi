<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Shop\Teacher;

use App\Actions\Shop\Teacher\BuildInstructorCourseHeaderAction;
use App\Contracts\ApiResponseInterface;
use App\Contracts\Integrations\ImsClientContract;
use App\Data\Shop\Teacher\StoreBulkGradeData;
use App\Data\Shop\Teacher\StoreGradeData;
use App\Exceptions\Integrations\UnrecoverableProvisioningException;
use App\Helpers\JalaliDateHelper;
use App\Http\Controllers\Controller;
use App\Models\Teacher;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;

/**
 * @group Shop - Teacher - Grades
 *
 * APIs for managing course grade records via the IMS system.
 * All endpoints proxy requests to the external IMS grade service.
 *
 * @authenticated user
 */
final class GradeController extends Controller
{
    public function __construct(
        private readonly ImsClientContract $imsService,
        private readonly BuildInstructorCourseHeaderAction $buildCourseHeader,
    ) {}

    /**
     * List grades for a course.
     *
     * Retrieves grade records from the IMS system for the given course.
     *
     * @urlParam courseCode string required The IMS course code. Example: IMS-100
     *
     * @responseFile 200 resources/responses/shop/teacher/grade/index.json
     */
    public function index(
        Request $request,
        string $courseCode,
    ): ApiResponseInterface {
        /** @var Teacher|null $teacher */
        $teacher = Auth::user()?->teacherData;
        abort_unless((bool) $teacher, 403);

        /** @var User $user */
        $user = Auth::user();

        $data = $this->imsService->getGrades(
            $courseCode,
            (string) $user->civil_id,
            $user->civil_id_type,
            $request->query(),
        );

        // Build the header from the raw IMS course before dates are converted.
        $imsCourse = is_array($data['course'] ?? null) ? $data['course'] : ['code' => $courseCode];

        $data           = JalaliDateHelper::responseDatesToJalali($data);
        $data['course'] = $this->buildCourseHeader
            ->handle($teacher, $courseCode, $imsCourse)
            ->toArray();

        return apiResponse()->success($data);
    }

    /**
     * Store a single grade for a course.
     *
     * Creates a new grade record via the IMS system.
     *
     * @urlParam courseCode string required The IMS course code. Example: IMS-100
     *
     * @responseFile 200 resources/responses/shop/teacher/grade/store.json
     * @responseFile 422 resources/responses/422.json
     */
    public function store(StoreGradeData $data, string $courseCode): JsonResponse
    {        /** @var Teacher|null $teacher */
        $teacher = Auth::user()?->teacherData;
        abort_unless((bool) $teacher, 403);

        $teacherCivilId  = Auth::user()?->civil_id;
        $civilIdTypeEnum = Auth::user()?->civil_id_type;

        $response = $this->imsService->storeGrade($courseCode, $teacherCivilId, $civilIdTypeEnum, $data->toArray());

        return response()->json(JalaliDateHelper::responseDatesToJalali($response));
    }

    /**
     * Store bulk grades for a course.
     *
     * Creates multiple grade records in a single request via the IMS system.
     *
     * @urlParam courseCode string required The IMS course code. Example: IMS-100
     *
     * @responseFile 200 resources/responses/shop/teacher/grade/bulk.json
     * @responseFile 422 resources/responses/422.json
     */
    public function storeBulk(StoreBulkGradeData $data, string $courseCode): ApiResponseInterface
    {
        /** @var Teacher|null $teacher */
        $teacher = Auth::user()?->teacherData;
        abort_unless((bool) $teacher, 403);

        $teacherCivilId  = Auth::user()?->civil_id;
        $civilIdTypeEnum = Auth::user()?->civil_id_type;

        try {
            $response = $this->imsService->storeBulkGrades($courseCode, $teacherCivilId, $civilIdTypeEnum, $data->toArray());
        } catch (UnrecoverableProvisioningException $e) {
            return apiResponse()->validationErrors(
                $e->getValidationErrors(),
                metadata: $e->debugContext()
            );
        }

        return apiResponse()->success(JalaliDateHelper::responseDatesToJalali($response));
    }

    /**
     * Delete a course grade record.
     *
     * Deletes the grade record in the IMS by its grade ID.
     *
     * @urlParam courseCode string required The IMS course code. Example: IMS-100
     * @urlParam grade integer required The IMS grade ID (`grade_id` from the index response). Example: 82
     *
     * @response 204
     * @response 404
     */
    public function destroy(string $courseCode, string $grade): Response
    {
        /** @var Teacher|null $teacher */
        $teacher = Auth::user()?->teacherData;
        abort_unless((bool) $teacher, 403);

        $gradeId = filter_var($grade, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        abort_if($gradeId === false, 404);

        /** @var User $user */
        $user = Auth::user();

        $this->imsService->destroyGrade(
            $courseCode,
            (string) $user->civil_id,
            $user->civil_id_type,
            $gradeId,
        );

        return response()->noContent();
    }
}
