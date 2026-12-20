<?php

declare(strict_types=1);

namespace App\Services\Enrollment;

use App\Models\Enrollment;

/**
 * Answers whether an Enrollment supports managed catalog provisioning,
 * recovery, retries, plan rebuilding, and provider jobs.
 */
final readonly class EnrollmentManagementPolicy
{
    public function __construct(private EnrollmentCourseResolver $courses) {}

    public function supportsManagedProvisioning(Enrollment $enrollment): bool
    {
        return $this->courses->hasCatalogBackedSource($enrollment);
    }
}
