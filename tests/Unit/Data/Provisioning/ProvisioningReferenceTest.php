<?php

declare(strict_types=1);

use App\Data\Provisioning\References\ImsProvisioningReference;
use App\Data\Provisioning\References\LmsEightProvisioningReference;
use App\Data\Provisioning\References\MoodleProvisioningReference;
use App\Data\Provisioning\References\MoodleQuizProvisioningReference;
use App\Data\Provisioning\References\SkyroomProvisioningReference;
use App\Data\Provisioning\References\SpotPlayerProvisioningReference;
use App\Enums\ProvisioningProviderEnum;
use App\Models\Enrollment;
use App\Services\Provisioning\ProvisioningReferenceFactory;

it('stores every reference field it was built with', function (string $referenceClass, array $data): void {
    expect($referenceClass::fromArray($data)->toArray())->toBe($data);
})->with([
    'moodle' => [
        MoodleProvisioningReference::class,
        [
            'moodle_user_id'   => 42,
            'moodle_username'  => 'nc0012345678',
            'moodle_course_id' => 99,
            'course_url'       => 'https://moodle.test/course/99',
            'login_path'       => '/login',
            'provisioned_at'   => '2026-01-01T00:00:00+00:00',
        ],
    ],
    'moodle quiz' => [
        MoodleQuizProvisioningReference::class,
        [
            'moodle_user_id'   => 42,
            'moodle_username'  => 'nc0012345678',
            'moodle_course_id' => 654,
        ],
    ],
    'ims' => [
        ImsProvisioningReference::class,
        [
            'course_code'       => 'IMS-1',
            'ims_student_id'    => 7,
            'ims_enrollment_id' => 9,
            'provisioned_at'    => '2026-01-01T00:00:00+00:00',
        ],
    ],
    'skyroom' => [
        SkyroomProvisioningReference::class,
        ['room_id' => 10, 'skyroom_user_id' => 42],
    ],
    'spotplayer' => [
        SpotPlayerProvisioningReference::class,
        [
            'spot_id'     => 'SPOT-1',
            'license_key' => 'LIC-1',
            'player_url'  => 'https://player.test/1',
        ],
    ],
    'lms eight' => [
        LmsEightProvisioningReference::class,
        [
            'lms_username'   => 'nc0012345678',
            'lms_course_id'  => 99,
            'course_url'     => 'https://window.eight.ir/learn/99',
            'provisioned_at' => '2026-01-01T00:00:00+00:00',
        ],
    ],
]);

it('keeps an optional field in the stored payload instead of dropping it', function (string $referenceClass, array $minimal, array $stored): void {
    expect($referenceClass::fromArray($minimal)->toArray())->toBe($stored);
})->with([
    'moodle' => [
        MoodleProvisioningReference::class,
        ['moodle_user_id' => 42, 'moodle_username' => 'nc0012345678', 'moodle_course_id' => 99],
        [
            'moodle_user_id'   => 42,
            'moodle_username'  => 'nc0012345678',
            'moodle_course_id' => 99,
            'course_url'       => null,
            'login_path'       => null,
            'provisioned_at'   => null,
        ],
    ],
    'ims' => [
        ImsProvisioningReference::class,
        ['course_code' => 'IMS-1', 'ims_student_id' => 7, 'ims_enrollment_id' => 9],
        [
            'course_code'       => 'IMS-1',
            'ims_student_id'    => 7,
            'ims_enrollment_id' => 9,
            'provisioned_at'    => null,
        ],
    ],
    'spotplayer' => [
        SpotPlayerProvisioningReference::class,
        ['spot_id' => 'SPOT-1', 'license_key' => 'LIC-1'],
        ['spot_id' => 'SPOT-1', 'license_key' => 'LIC-1', 'player_url' => null],
    ],
    'lms eight' => [
        LmsEightProvisioningReference::class,
        ['lms_username' => 'nc0012345678', 'lms_course_id' => 99],
        [
            'lms_username'   => 'nc0012345678',
            'lms_course_id'  => 99,
            'course_url'     => null,
            'provisioned_at' => null,
        ],
    ],
]);

it('rejects a stored reference that lost a required identifier', function (string $referenceClass, array $data): void {
    expect(fn (): mixed => $referenceClass::fromArray($data))->toThrow(InvalidArgumentException::class);
})->with([
    'moodle without username'       => [MoodleProvisioningReference::class, ['moodle_user_id' => 42, 'moodle_course_id' => 99]],
    'moodle with non-positive user' => [MoodleProvisioningReference::class, ['moodle_user_id' => 0, 'moodle_username' => 'nc1', 'moodle_course_id' => 99]],
    'moodle quiz without course'    => [MoodleQuizProvisioningReference::class, ['moodle_user_id' => 42, 'moodle_username' => 'nc1']],
    'ims without enrollment'        => [ImsProvisioningReference::class, ['course_code' => 'IMS-1', 'ims_student_id' => 7]],
    'skyroom without room'          => [SkyroomProvisioningReference::class, ['room_id' => 0]],
    'spotplayer without license'    => [SpotPlayerProvisioningReference::class, ['spot_id' => 'SPOT-1', 'license_key' => ' ']],
    'lms eight without course'      => [LmsEightProvisioningReference::class, ['lms_username' => 'nc1']],
    'lms eight without username'    => [LmsEightProvisioningReference::class, ['lms_course_id' => 99]],
]);

it('builds the reference type that belongs to the provider', function (ProvisioningProviderEnum $provider, array $data, string $expectedClass): void {
    expect(ProvisioningReferenceFactory::fromArray($provider, $data))->toBeInstanceOf($expectedClass);
})->with([
    'moodle' => [
        ProvisioningProviderEnum::MOODLE,
        ['moodle_user_id' => 42, 'moodle_username' => 'nc1', 'moodle_course_id' => 99],
        MoodleProvisioningReference::class,
    ],
    'moodle quiz' => [
        ProvisioningProviderEnum::MOODLE_QUIZ,
        ['moodle_user_id' => 42, 'moodle_username' => 'nc1', 'moodle_course_id' => 99],
        MoodleQuizProvisioningReference::class,
    ],
    'ims' => [
        ProvisioningProviderEnum::IMS,
        ['course_code' => 'IMS-1', 'ims_student_id' => 7, 'ims_enrollment_id' => 9],
        ImsProvisioningReference::class,
    ],
    'skyroom' => [
        ProvisioningProviderEnum::SKYROOM,
        ['room_id' => 10, 'skyroom_user_id' => 42],
        SkyroomProvisioningReference::class,
    ],
    'spotplayer' => [
        ProvisioningProviderEnum::SPOTPLAYER,
        ['spot_id' => 'SPOT-1', 'license_key' => 'LIC-1'],
        SpotPlayerProvisioningReference::class,
    ],
    'lms eight' => [
        ProvisioningProviderEnum::LMS_EIGHT,
        ['lms_username' => 'nc1', 'lms_course_id' => 99],
        LmsEightProvisioningReference::class,
    ],
]);

it('reads the stored lms eight reference from an enrollment', function (): void {
    $enrollment = Enrollment::factory()->make([
        'provisioning_data' => ['providers' => ['lms_eight' => ['data' => [
            'lms_username'   => 'nc1',
            'lms_course_id'  => 99,
            'course_url'     => 'https://window.eight.ir/learn/99',
            'provisioned_at' => '2026-01-01T00:00:00+00:00',
        ]]]],
    ]);

    $reference = LmsEightProvisioningReference::fromEnrollment($enrollment);

    expect($reference)->toBeInstanceOf(LmsEightProvisioningReference::class)
        ->and($reference?->lms_username)->toBe('nc1')
        ->and($reference?->lms_course_id)->toBe(99);
});

it('returns null when the enrollment has no usable lms eight reference', function (array $provisioningData): void {
    $enrollment = Enrollment::factory()->make(['provisioning_data' => $provisioningData]);

    expect(LmsEightProvisioningReference::fromEnrollment($enrollment))->toBeNull();
})->with([
    'no provider data' => [[]],
    'no stored data'   => [['providers' => ['lms_eight' => ['status' => 'success']]]],
    'incomplete data'  => [['providers' => ['lms_eight' => ['data' => ['lms_username' => 'nc1']]]]],
]);
