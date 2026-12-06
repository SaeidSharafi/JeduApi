<?php

declare(strict_types=1);

namespace App\Data\Provisioning\References;

use App\Contracts\Provisioning\ProvisioningReference;
use App\Data\Provisioning\References\Concerns\ReadsReferenceFields;

final readonly class ImsProvisioningReference implements ProvisioningReference
{
    use ReadsReferenceFields;

    public function __construct(
        public string $course_code,
        public int $ims_student_id,
        public int $ims_enrollment_id,
        public ?string $provisioned_at = null,
    ) {}

    public static function fromArray(array $data): static
    {
        return new self(
            course_code: self::requiredString($data, 'course_code'),
            ims_student_id: self::requiredInt($data, 'ims_student_id'),
            ims_enrollment_id: self::requiredInt($data, 'ims_enrollment_id'),
            provisioned_at: self::optionalString($data, 'provisioned_at'),
        );
    }

    public function toArray(): array
    {
        return [
            'course_code'       => $this->course_code,
            'ims_student_id'    => $this->ims_student_id,
            'ims_enrollment_id' => $this->ims_enrollment_id,
            'provisioned_at'    => $this->provisioned_at,
        ];
    }
}
