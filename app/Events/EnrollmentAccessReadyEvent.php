<?php

declare(strict_types=1);

namespace App\Events;

use App\Models\Enrollment;
use Illuminate\Foundation\Events\Dispatchable;

final class EnrollmentAccessReadyEvent
{
    use Dispatchable;

    public function __construct(public readonly Enrollment $enrollment) {}
}
