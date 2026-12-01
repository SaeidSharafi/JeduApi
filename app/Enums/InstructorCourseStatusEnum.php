<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Unified lifecycle status for an instructor course.
 *
 * Shop product status and IMS lifecycle are mapped into this vocabulary so the
 * client does not have to branch on the source.
 */
enum InstructorCourseStatusEnum: string
{
    case DRAFT     = 'draft';
    case SCHEDULED = 'scheduled';
    case ACTIVE    = 'active';
    case COMPLETED = 'completed';
    case ARCHIVED  = 'archived';
}
