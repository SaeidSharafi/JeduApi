<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Database\Eloquent\Relations\MorphTo;

test('to array', function (): void {
    $user = User::factory()->create()->fresh();
    expect($user->toArray())
        ->toEqual([
            'id'                => $user->id,
            'uuid'              => $user->uuid,
            'first_name'        => $user->first_name,
            'last_name'         => $user->last_name,
            'email'             => $user->email,
            'phone'             => $user->phone,
            'phone2'            => $user->phone2,
            'civil_id'          => $user->civil_id,
            'civil_id_type'     => $user->civil_id_type->value,
            'date_of_birth'     => $user->date_of_birth->format('Y-m-d'),
            'father_name'       => $user->father_name,
            'gender'            => $user->gender->value,
            'education_level'   => $user->education_level->value,
            'field_of_study'    => $user->field_of_study,
            'education_status'  => $user->education_status->value,
            'avatar_url'        => $user->avatar_url,
            'is_banned'         => $user->is_banned,
            'banned_at'         => $user->banned_at?->utc()->toJSON(),
            'email_verified_at' => $user->email_verified_at?->utc()->toJSON(),
            'phone_verified_at' => $user->phone_verified_at?->utc()->toJSON(),
            'created_at'        => $user->created_at?->utc()?->toJSON(),
            'updated_at'        => $user->updated_at?->utc()?->toJSON(),
        ]);
});

it('check profile completion', function (): void {
    $user = User::create([
        'phone' => '0912365478',
    ])->fresh();

    expect($user->profileCompleted())->toBeFalse();

    $user = User::factory()->create()->fresh();
    expect($user->profileCompleted())->toBeTrue();
});

it('return teacher_data relationship', function (): void {
    $user    = User::factory()->create();
    $teacher = App\Models\Teacher::factory()->create([
        'user_id' => $user->id,
    ])->fresh();
    $user->load('teacherData');
    expect($user->teacherData->toArray())->toEqual($teacher->toArray());
});

it('return enrollments relationship', function (): void {
    $user       = User::factory()->create();
    $enrollment = App\Models\Enrollment::factory()->create([
        'customer_id' => $user->id,
    ])->fresh();
    $user->load('enrollments');
    expect($user->enrollments->first()->toArray())->toEqual($enrollment->toArray());
});
it('returns the provider identities belonging to the user', function (): void {
    $user     = User::factory()->create();
    $identity = App\Models\ProviderIdentity::factory()->for($user)->create();
    App\Models\ProviderIdentity::factory()->create();

    expect($user->providerIdentities)->toHaveCount(1)
        ->and($user->providerIdentities->sole())->toBeInstanceOf(App\Models\ProviderIdentity::class)
        ->and($user->providerIdentities->sole()->id)->toBe($identity->id);
});

it('return cart relationship', function (): void {
    $user = User::factory()->create();
    $cart = App\Models\Cart::factory()->create([
        'user_id' => $user->id,
    ])->fresh();
    $user->load('cart');
    expect($user->cart->toArray())->toEqual($cart->toArray());
});

it('preserves the Sanctum tokenable relationship while caching the resolved owner', function (): void {
    $user           = User::factory()->create();
    $plainTextToken = $user->createToken('static-analysis-test')->plainTextToken;
    $token          = App\Models\PersonalAccessToken::findToken($plainTextToken);

    expect($token)->not->toBeNull()
        ->and($token->tokenable())->toBeInstanceOf(MorphTo::class)
        ->and($token->tokenable)->toBeInstanceOf(User::class)
        ->and($token->tokenable->is($user))->toBeTrue();
});
