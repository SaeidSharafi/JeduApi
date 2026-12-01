<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Shop\Teacher;

use App\Actions\Shop\Teacher\BuildInstructorCourseHeaderAction;
use App\Contracts\ApiResponseInterface;
use App\Contracts\Integrations\ImsClientContract;
use App\Data\Shop\Teacher\DeleteAttendanceData;
use App\Data\Shop\Teacher\ShowAttendanceData;
use App\Data\Shop\Teacher\StoreAttendanceData;
use App\Data\Shop\Teacher\StoreEarlyLeaveData;
use App\Exceptions\Integrations\UnrecoverableProvisioningException;
use App\Helpers\JalaliDateHelper;
use App\Http\Controllers\Controller;
use App\Models\Teacher;
use App\Models\User;
use Illuminate\Support\Facades\Auth;

/**
 * @group Shop - Teacher - Attendance
 *
 * APIs for managing course attendance records via the IMS system.
 * All endpoints proxy requests to the external IMS attendance service.
 *
 * @authenticated user
 */
final class AttendanceController extends Controller
{
    public function __construct(
        private readonly ImsClientContract $imsService,
        private readonly BuildInstructorCourseHeaderAction $buildCourseHeader,
    ) {}

    /**
     * List attendance records for a course.
     *
     * Retrieves attendance records from the IMS system for the given course.
     *
     * @urlParam courseCode string required The IMS course code. Example: IMS-100
     *
     * @responseFile 200 resources/responses/shop/teacher/attendance/index.json
     */
    public function index(ShowAttendanceData $request, string $courseCode): ApiResponseInterface
    {
        /** @var Teacher|null $teacher */
        $teacher = Auth::user()?->teacherData;
        abort_unless((bool) $teacher, 403);

        /** @var User $user */
        $user = Auth::user();

        $data = $this->imsService->getAttendance(
            $courseCode,
            (string) $user->civil_id,
            $user->civil_id_type,
            $request->all(),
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
     * Create attendance records for a course.
     *
     * Stores new attendance records via the IMS system.
     *
     * @urlParam courseCode string required The IMS course code. Example: IMS-100
     *
     * @responseFile 200 resources/responses/shop/teacher/attendance/store.json
     * @responseFile 422 resources/responses/422.json
     */
    public function store(StoreAttendanceData $data, string $courseCode): ApiResponseInterface
    {
        $teacher = Auth::user()?->teacherData;
        abort_unless((bool) $teacher, 403);

        $teacherCivilId  = Auth::user()?->civil_id;
        $civilIdTypeEnum = Auth::user()?->civil_id_type;

        try {
            $response = $this->imsService->storeAttendance($courseCode, $teacherCivilId, $civilIdTypeEnum, $data->toArray());
        } catch (UnrecoverableProvisioningException $e) {
            return apiResponse()->validationErrors(
                $e->getValidationErrors(),
                metadata: $e->debugContext()
            );
        }

        return apiResponse()->success(JalaliDateHelper::responseDatesToJalali($response));
    }

    /**
     * Update attendance records for a course.
     *
     * Updates existing attendance records via the IMS system.
     *
     * @urlParam courseCode string required The IMS course code. Example: IMS-100
     *
     * @responseFile 200 resources/responses/shop/teacher/attendance/update.json
     * @responseFile 422 resources/responses/422.json
     */
    public function update(StoreAttendanceData $data, string $courseCode): ApiResponseInterface
    {
        $teacher = Auth::user()?->teacherData;
        abort_unless((bool) $teacher, 403);

        $teacherCivilId  = Auth::user()?->civil_id;
        $civilIdTypeEnum = Auth::user()?->civil_id_type;

        try {
            $response = $this->imsService->updateAttendance($courseCode, $teacherCivilId, $civilIdTypeEnum, $data->toArray());
        } catch (UnrecoverableProvisioningException $e) {
            return apiResponse()->validationErrors(
                $e->getValidationErrors(),
                metadata: $e->debugContext()
            );
        }

        return apiResponse()->success(JalaliDateHelper::responseDatesToJalali($response));
    }

    /**
     * Store an early leave for an attendance record.
     *
     * Sets the early-leave reason on the IMS attendance record (the IMS stamps
     * the exit time server-side, matching the web flow).
     *
     * @urlParam courseCode string required The IMS course code. Example: IMS-100
     *
     * @response 200 {"message": "خروج زودهنگام ثبت شد."}
     * @response 404
     * @response 422
     */
    public function storeEarlyLeave(StoreEarlyLeaveData $data, string $courseCode): ApiResponseInterface
    {
        /** @var Teacher|null $teacher */
        $teacher = Auth::user()?->teacherData;
        abort_unless((bool) $teacher, 403);

        /** @var User $user */
        $user = Auth::user();

        try {
            $response = $this->imsService->storeEarlyLeave(
                $courseCode,
                (string) $user->civil_id,
                $user->civil_id_type,
                $data->toArray(),
            );
        } catch (UnrecoverableProvisioningException $exception) {
            if ($exception->getCode() === 404) {
                return apiResponse()->notFound(__('messages.resource_not_found'));
            }

            return apiResponse()->validationErrors(
                $exception->getValidationErrors(),
                metadata: $exception->debugContext(),
            );
        }

        return apiResponse()->success($response);
    }

    /**
     * Delete attendance records for a course.
     *
     * Removes attendance records via the IMS system.
     *
     * @urlParam courseCode string required The IMS course code. Example: IMS-100
     */
    public function destroy(DeleteAttendanceData $attendanceData, string $courseCode): ApiResponseInterface
    {
        $teacher = Auth::user()?->teacherData;
        abort_unless((bool) $teacher, 403);

        $teacherCivilId  = Auth::user()?->civil_id;
        $civilIdTypeEnum = Auth::user()?->civil_id_type;

        $response = $this->imsService->destroyAttendance($courseCode, $teacherCivilId, $civilIdTypeEnum, $attendanceData->toArray());

        return apiResponse()->success(JalaliDateHelper::responseDatesToJalali($response));
    }
}
