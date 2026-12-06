<?php

declare(strict_types=1);

namespace App\Data\Shop\Student;

use Hekmatinasser\Verta\Verta;
use Spatie\LaravelData\Data;

/**
 * A one-time LMS Eight entry URL and its Jalali expiry.
 *
 * The URL is a bearer credential handed to the browser; it is never persisted
 * or cached by the API.
 */
final class CourseEntryUrlData extends Data
{
    public function __construct(
        public string $url,
        public ?Verta $expires_at = null,
    ) {}
}
