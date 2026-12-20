<?php

declare(strict_types=1);

namespace App\Exceptions;

use LogicException;

/**
 * Raised when an Enrollment does not resolve its course from exactly one
 * valid source: a live delivery option or its historical purchase snapshot.
 */
final class InvalidEnrollmentCourseSourceException extends LogicException
{
    public function __construct(string $message = 'Enrollment must resolve its course from exactly one live delivery option or purchase snapshot.')
    {
        parent::__construct($message);
    }
}
