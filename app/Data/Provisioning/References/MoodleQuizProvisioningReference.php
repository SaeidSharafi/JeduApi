<?php

declare(strict_types=1);

namespace App\Data\Provisioning\References;

use App\Contracts\Provisioning\ProvisioningReference;
use App\Data\Provisioning\References\Concerns\ReadsReferenceFields;

final readonly class MoodleQuizProvisioningReference implements ProvisioningReference
{
    use ReadsReferenceFields;

    public function __construct(
        public int $moodle_user_id,
        public string $moodle_username,
        public int $moodle_course_id,
    ) {}

    public static function fromArray(array $data): static
    {
        return new self(
            moodle_user_id: self::requiredInt($data, 'moodle_user_id'),
            moodle_username: self::requiredString($data, 'moodle_username'),
            moodle_course_id: self::requiredInt($data, 'moodle_course_id'),
        );
    }

    public function toArray(): array
    {
        return [
            'moodle_user_id'   => $this->moodle_user_id,
            'moodle_username'  => $this->moodle_username,
            'moodle_course_id' => $this->moodle_course_id,
        ];
    }
}
