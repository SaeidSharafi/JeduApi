<?php

declare(strict_types=1);

namespace App\Enums;

use App\Traits\AdvanceEnum;

enum ProvisioningProviderEnum: string
{
    /** @use AdvanceEnum<value-of<self>> */
    use AdvanceEnum;

    case IMS         = 'ims';
    case MOODLE      = 'moodle';
    case LMS_EIGHT   = 'lms_eight';
    case SPOTPLAYER  = 'spotplayer';
    case SKYROOM     = 'skyroom';
    case MOODLE_QUIZ = 'moodle_quiz';
}
