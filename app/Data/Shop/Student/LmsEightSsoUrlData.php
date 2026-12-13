<?php

declare(strict_types=1);

namespace App\Data\Shop\Student;

use Hekmatinasser\Verta\Verta;
use Spatie\LaravelData\Data;

/**
 * A course-less LMS Eight SSO URL for the authenticated caller.
 *
 * Unlike the enrollment entry endpoint this is not tied to a course; the
 * provider opens its own panel. The URL is a one-time bearer credential and is
 * never persisted or logged.
 */
final class LmsEightSsoUrlData extends Data
{
    public function __construct(
        public string $url,
        public ?Verta $expires_at = null,
    ) {}
}
