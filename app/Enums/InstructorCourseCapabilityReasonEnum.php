<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Stable machine reasons explaining why an instructor course capability is off.
 *
 * The API also returns the translated `reason_label`; the UI should key styling
 * or logic off this enum value, never off the translated string.
 */
enum InstructorCourseCapabilityReasonEnum: string
{
    case NOT_LINKED_TO_IMS        = 'not_linked_to_ims';
    case IMS_UNAVAILABLE          = 'ims_unavailable';
    case GRADES_NOT_CONFIGURED    = 'grades_not_configured';
    case ATTENDANCE_NOT_AVAILABLE = 'attendance_not_available';
    case NO_SSO_PROVIDER          = 'no_sso_provider';
    case COURSE_ARCHIVED          = 'course_archived';

    public function label(): string
    {
        return (string) __('messages.teacher_courses.capabilities.'.$this->value);
    }
}
