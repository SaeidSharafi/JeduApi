<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Provider that can open an SSO session for a Shop-backed course.
 *
 * Only Moodle exists today. New providers add a case and their own launch
 * endpoint; the capability tells the client which provider to use.
 */
enum SsoProviderEnum: string
{
    case MOODLE = 'moodle';
}
