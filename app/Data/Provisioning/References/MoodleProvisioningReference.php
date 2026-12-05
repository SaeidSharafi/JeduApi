<?php

declare(strict_types=1);

namespace App\Data\Provisioning\References;

use App\Contracts\Provisioning\ProvisioningReference;
use App\Data\Provisioning\References\Concerns\ReadsReferenceFields;

final readonly class MoodleProvisioningReference implements ProvisioningReference
{
    use ReadsReferenceFields;

    public function __construct(
        public int $moodle_user_id,
        public string $moodle_username,
        public int $moodle_course_id,
        public ?string $course_url = null,
        public ?string $login_path = null,
        public ?string $provisioned_at = null,
    ) {}

    public static function fromArray(array $data): static
    {
        return new self(
            moodle_user_id: self::requiredInt($data, 'moodle_user_id'),
            moodle_username: self::requiredString($data, 'moodle_username'),
            moodle_course_id: self::requiredInt($data, 'moodle_course_id'),
            course_url: self::optionalString($data, 'course_url'),
            login_path: self::optionalString($data, 'login_path'),
            provisioned_at: self::optionalString($data, 'provisioned_at'),
        );
    }

    public function toArray(): array
    {
        return [
            'moodle_user_id'   => $this->moodle_user_id,
            'moodle_username'  => $this->moodle_username,
            'moodle_course_id' => $this->moodle_course_id,
            'course_url'       => $this->course_url,
            'login_path'       => $this->login_path,
            'provisioned_at'   => $this->provisioned_at,
        ];
    }
}
