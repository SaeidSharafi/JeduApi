<?php

declare(strict_types=1);

namespace App\Actions\Shop\Teacher;

use App\Data\Shop\Teacher\InstructorCourseCapabilitiesData;
use App\Data\Shop\Teacher\InstructorCourseCapabilityData;
use App\Data\Shop\Teacher\InstructorCourseSsoCapabilityData;
use App\Enums\InstructorCourseCapabilityReasonEnum;
use App\Enums\InstructorCourseStatusEnum;
use App\Enums\Product\DeliveryMethodEnum;
use App\Enums\SsoProviderEnum;
use App\Models\ProductDeliveryOption;

/**
 * The single place that decides what an instructor can do with a course.
 *
 * Grades and attendance are capability-flagged by the IMS (the IMS remains the
 * authority that authorizes each request). SSO capability only means the Shop
 * delivery option uses an SSO-capable provider; whether that provider's
 * configuration currently works is not checked here.
 */
final readonly class BuildInstructorCourseCapabilitiesAction
{
    /**
     * @param  array<string, mixed>|null  $imsCourse
     */
    public function handle(
        ?ProductDeliveryOption $productDeliveryOption,
        ?array $imsCourse,
        bool $imsAvailable,
        ?string $code,
        InstructorCourseStatusEnum $status,
    ): InstructorCourseCapabilitiesData {
        return new InstructorCourseCapabilitiesData(
            grades: $this->imsCapability(
                code: $code,
                imsCourse: $imsCourse,
                imsAvailable: $imsAvailable,
                status: $status,
                flag: 'has_grade_enabled',
                missingReason: InstructorCourseCapabilityReasonEnum::GRADES_NOT_CONFIGURED,
            ),
            attendance: $this->imsCapability(
                code: $code,
                imsCourse: $imsCourse,
                imsAvailable: $imsAvailable,
                status: $status,
                flag: 'has_attendance_enabled',
                missingReason: InstructorCourseCapabilityReasonEnum::ATTENDANCE_NOT_AVAILABLE,
            ),
            sso: $this->ssoCapability($productDeliveryOption),
        );
    }

    /**
     * @param  array<string, mixed>|null  $imsCourse
     */
    private function imsCapability(
        ?string $code,
        ?array $imsCourse,
        bool $imsAvailable,
        InstructorCourseStatusEnum $status,
        string $flag,
        InstructorCourseCapabilityReasonEnum $missingReason,
    ): InstructorCourseCapabilityData {
        if ($code === null) {
            return $this->disabled(InstructorCourseCapabilityReasonEnum::NOT_LINKED_TO_IMS);
        }

        if ($status === InstructorCourseStatusEnum::ARCHIVED) {
            return $this->disabled(InstructorCourseCapabilityReasonEnum::COURSE_ARCHIVED);
        }

        if (! $imsAvailable) {
            return $this->disabled(InstructorCourseCapabilityReasonEnum::IMS_UNAVAILABLE);
        }

        if ($imsCourse === null) {
            return $this->disabled(InstructorCourseCapabilityReasonEnum::NOT_LINKED_TO_IMS);
        }

        if (! (bool) ($imsCourse[$flag] ?? false)) {
            return $this->disabled($missingReason);
        }

        return new InstructorCourseCapabilityData(true, null, null);
    }

    private function ssoCapability(
        ?ProductDeliveryOption $productDeliveryOption,
    ): InstructorCourseSsoCapabilityData {
        if ($productDeliveryOption?->delivery_method !== DeliveryMethodEnum::LMS_MOODLE) {
            $reason = InstructorCourseCapabilityReasonEnum::NO_SSO_PROVIDER;

            return new InstructorCourseSsoCapabilityData(
                enabled: false,
                provider: null,
                reason: $reason->value,
                reason_label: $reason->label(),
            );
        }

        return new InstructorCourseSsoCapabilityData(
            enabled: true,
            provider: SsoProviderEnum::MOODLE->value,
            reason: null,
            reason_label: null,
        );
    }

    private function disabled(
        InstructorCourseCapabilityReasonEnum $reason,
    ): InstructorCourseCapabilityData {
        return new InstructorCourseCapabilityData(
            enabled: false,
            reason: $reason->value,
            reason_label: $reason->label(),
        );
    }
}
