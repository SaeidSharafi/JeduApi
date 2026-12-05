<?php

declare(strict_types=1);

namespace App\Data\Provisioning\References;

use App\Contracts\Provisioning\ProvisioningReference;
use App\Data\Provisioning\References\Concerns\ReadsReferenceFields;

final readonly class LmsEightProvisioningReference implements ProvisioningReference
{
    use ReadsReferenceFields;

    public function __construct(
        public int $lms_user_id,
        public int $lms_course_id,
        public ?string $course_url = null,
    ) {}

    public static function fromArray(array $data): static
    {
        return new self(
            lms_user_id: self::requiredInt($data, 'lms_user_id'),
            lms_course_id: self::requiredInt($data, 'lms_course_id'),
            course_url: self::optionalString($data, 'course_url'),
        );
    }

    public function toArray(): array
    {
        return [
            'lms_user_id'   => $this->lms_user_id,
            'lms_course_id' => $this->lms_course_id,
            'course_url'    => $this->course_url,
        ];
    }
}
