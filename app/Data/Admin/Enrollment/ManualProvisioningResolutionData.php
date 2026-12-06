<?php

declare(strict_types=1);

namespace App\Data\Admin\Enrollment;

use App\Enums\ProvisioningProviderEnum;
use Illuminate\Validation\Rule;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Support\Validation\ValidationContext;

final class ManualProvisioningResolutionData extends Data
{
    /** @param array<string, mixed> $references */
    public function __construct(
        public ProvisioningProviderEnum $provider,
        public array $references,
        public string $reason,
    ) {}

    public static function rules(?ValidationContext $context = null): array
    {
        return [
            'provider'   => ['required', Rule::enum(ProvisioningProviderEnum::class)],
            'references' => ['required', 'array'],
            'reason'     => ['required', 'string', 'max:500'],
        ];
    }

    /**
     * @codeCoverageIgnore
     *
     * @return array<string, array<string, mixed>>
     */
    public function bodyParameters(): array
    {
        return [
            'provider' => [
                'description' => 'The provisioning provider from the enrollment plan.',
                'example'     => ProvisioningProviderEnum::MOODLE->value,
            ],
            'references' => [
                'description' => 'A provider-specific object. Required fields: `moodle` and `moodle_quiz`: integer `moodle_user_id` and `moodle_course_id`, string `moodle_username`; `ims`: string `course_code`, integer `ims_student_id` and `ims_enrollment_id`; `skyroom`: integer `room_id`; `spotplayer`: strings `spot_id` and `license_key`; `lms_eight`: string `lms_username` and string or integer `lms_course_id` (numeric id or slug). Optional fields: `moodle`: strings `course_url` and `login_path`; `skyroom`: integer `skyroom_user_id`; `spotplayer`: string `player_url`; `lms_eight`: string `course_url`. Where supported, `provisioned_at` is set by the server; any submitted value is ignored.',
                'example'     => ['moodle_user_id' => 42, 'moodle_course_id' => 101, 'moodle_username' => 'nc0012345678'],
            ],
            'reason' => [
                'description' => 'The reason for the manual resolution.',
                'example'     => 'Credentials confirmed with vendor.',
            ],
        ];
    }
}
