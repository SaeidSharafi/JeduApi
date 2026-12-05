<?php

declare(strict_types=1);

namespace App\Data\Provisioning\References;

use App\Contracts\Provisioning\ProvisioningReference;
use App\Data\Provisioning\References\Concerns\ReadsReferenceFields;
use App\Models\Enrollment;
use InvalidArgumentException;

/**
 * The canonical reference for an LMS Eight grant.
 *
 * The provider names learners by `username` and never returns a numeric learner
 * id, so the username is the identity. `course_url` is resolved from the
 * provider's own course list after the grant and is stored as null when the
 * provider does not list the course yet.
 */
final readonly class LmsEightProvisioningReference implements ProvisioningReference
{
    use ReadsReferenceFields;

    public function __construct(
        public string $lms_username,
        public int $lms_course_id,
        public ?string $course_url = null,
        public ?string $provisioned_at = null,
    ) {}

    public static function fromArray(array $data): static
    {
        return new self(
            lms_username: self::requiredString($data, 'lms_username'),
            lms_course_id: self::requiredInt($data, 'lms_course_id'),
            course_url: self::optionalString($data, 'course_url'),
            provisioned_at: self::optionalString($data, 'provisioned_at'),
        );
    }

    /**
     * The reference stored at the last successful grant, or null when the
     * enrollment has none (or it cannot be rebuilt).
     *
     * This is the one read of `provisioning_data.providers.lms_eight.data`:
     * callers decide whether a missing reference is "not provisioned yet" or a
     * hard failure.
     */
    public static function fromEnrollment(Enrollment $enrollment): ?self
    {
        $data = data_get($enrollment->provisioning_data, 'providers.lms_eight.data');

        if (! is_array($data) || $data === []) {
            return null;
        }

        try {
            return self::fromArray($data);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    public function toArray(): array
    {
        return [
            'lms_username'   => $this->lms_username,
            'lms_course_id'  => $this->lms_course_id,
            'course_url'     => $this->course_url,
            'provisioned_at' => $this->provisioned_at,
        ];
    }
}
