<?php

declare(strict_types=1);

use App\Enums\User\CivilIdTypeEnum;
use App\Exceptions\Integrations\UnrecoverableProvisioningException;
use App\Models\User;
use App\Services\Provisioning\LearnerKey;

mutates(LearnerKey::class);

it('prefixes the civil id with the lowercase provider code for each id type', function (string $type, string $expected): void {
    $user = User::factory()->create([
        'civil_id'      => '1234567890',
        'civil_id_type' => $type,
    ]);

    expect(LearnerKey::for($user))->toBe($expected);
})->with([
    'national code'  => [CivilIdTypeEnum::NATIONAL_CODE->value, 'nc1234567890'],
    'immigrant code' => [CivilIdTypeEnum::IMMIGRANT_CODE->value, 'fc1234567890'],
    'passport'       => [CivilIdTypeEnum::PASSPORT->value, 'pp1234567890'],
]);

it('normalizes one civil id into the same key however it is written', function (string $civilId, string $expected): void {
    $user = User::factory()->create([
        'civil_id'      => $civilId,
        'civil_id_type' => CivilIdTypeEnum::NATIONAL_CODE->value,
    ]);

    expect(LearnerKey::for($user))->toBe($expected);
})->with([
    'latin with leading zeros'      => ['0001234567', 'nc0001234567'],
    'persian digits'                => ['۱۲۳۴۵۶۷۸۹۰', 'nc1234567890'],
    'arabic-indic digits'           => ['١٢٣٤٥٦٧٨٩٠', 'nc1234567890'],
    'surrounding whitespace'        => ['  0012345678  ', 'nc0012345678'],
    'dashes'                        => ['001-234-5678', 'nc0012345678'],
    'persian digits, dashes, space' => [" ۰۰۱-۲۳۴-۵۶۷۸\t", 'nc0012345678'],
    'dashes with inner spaces'      => ['- 123 -', 'nc123'],
]);

it('lowercases alphanumeric passport numbers so the username and idnumber agree', function (): void {
    $user = User::factory()->create([
        'civil_id'      => 'AB-123456',
        'civil_id_type' => CivilIdTypeEnum::PASSPORT->value,
    ]);

    expect(LearnerKey::for($user))->toBe('ppab123456');
});

it('refuses to derive a key without a usable civil id and type', function (array $attributes): void {
    $user = User::factory()->create($attributes);

    expect(fn () => LearnerKey::for($user))
        ->toThrow(
            UnrecoverableProvisioningException::class,
            __('messages.provisioning.learner_key_missing'),
        );
})->with([
    'missing civil id'      => [['civil_id' => null]],
    'missing civil id type' => [['civil_id_type' => null]],
    'blank civil id'        => [['civil_id' => ' - ']],
]);

it('refuses to derive a key for an unknown stored civil id type', function (): void {
    $user = User::factory()->create();
    // Raw attributes model a legacy row the enum cast never let in.
    $user->setRawAttributes([...$user->getAttributes(), 'civil_id_type' => 'unknown_type']);

    expect(fn () => LearnerKey::for($user))
        ->toThrow(
            UnrecoverableProvisioningException::class,
            __('messages.provisioning.learner_key_missing'),
        );
});
