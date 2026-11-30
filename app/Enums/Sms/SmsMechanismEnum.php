<?php

declare(strict_types=1);

namespace App\Enums\Sms;

/**
 * The transport that actually carried an SMS.
 *
 * A pattern is a pre-approved template and the only path that skips operator
 * content review. Service-line text is free text submitted immediately from a
 * transactional line, and bulk text is the queued path that may take an hour.
 */
enum SmsMechanismEnum: string
{
    case PATTERN      = 'pattern';
    case SERVICE_TEXT = 'service_text';
    case BULK_TEXT    = 'bulk_text';
}
