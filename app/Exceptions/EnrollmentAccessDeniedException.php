<?php

declare(strict_types=1);

namespace App\Exceptions;

use Exception;

/**
 * An entry surface refused because the enrollment's own state or access window
 * does not allow entry right now.
 *
 * It is deliberately distinct from provider/configuration failures: controllers
 * translate this exception into a 422 with the carried localized message, while
 * genuine provider failures keep their existing mapping. The message is always
 * one of the `messages.enrollments.access_*` keys.
 */
final class EnrollmentAccessDeniedException extends Exception {}
