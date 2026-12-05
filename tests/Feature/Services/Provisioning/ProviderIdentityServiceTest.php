<?php

declare(strict_types=1);

use App\Data\Provisioning\ProviderIdentityData;
use App\Enums\ProviderKeySourceEnum;
use App\Models\ProviderIdentity;
use App\Models\User;
use App\Services\Provisioning\ProviderIdentityService;

mutates(ProviderIdentityService::class);

it('records the key and external id the shop addresses one learner by', function (): void {
    $user = User::factory()->create();

    $identity = app(ProviderIdentityService::class)->record(
        $user,
        'moodle',
        new ProviderIdentityData(key: 'nc0012345678', externalId: '42', source: ProviderKeySourceEnum::DERIVED),
    );

    expect($identity->key)->toBe('nc0012345678')
        ->and($identity->external_id)->toBe('42')
        ->and($identity->key_source)->toBe(ProviderKeySourceEnum::DERIVED)
        ->and($identity->first_seen_at)->not->toBeNull()
        ->and($identity->last_seen_at->equalTo($identity->first_seen_at))->toBeTrue()
        ->and(ProviderIdentity::query()->where('user_id', $user->id)->count())->toBe(1);
});

it('finds the recorded identity of one learner at one provider', function (): void {
    $user     = User::factory()->create();
    $recorded = ProviderIdentity::factory()->for($user)->create(['provider' => 'ims']);
    ProviderIdentity::factory()->for($user)->create(['provider' => 'moodle']);

    $found = app(ProviderIdentityService::class)->find($user, 'ims');

    expect($found?->id)->toBe($recorded->id);
});

it('returns null when the learner has no identity at the provider yet', function (): void {
    $user = User::factory()->create();

    expect(app(ProviderIdentityService::class)->find($user, 'moodle'))->toBeNull();
});

it('updates the same row and keeps the recorded external id on a repeat write', function (): void {
    $user    = User::factory()->create();
    $service = app(ProviderIdentityService::class);
    $service->record($user, 'moodle', new ProviderIdentityData('nc0012345678', '42', ProviderKeySourceEnum::DERIVED));

    $this->travel(5)->minutes();

    $identity = $service->record(
        $user,
        'moodle',
        new ProviderIdentityData('nc0012345678', null, ProviderKeySourceEnum::DERIVED),
    );

    expect(ProviderIdentity::query()->where('user_id', $user->id)->count())->toBe(1)
        ->and($identity->external_id)->toBe('42')
        ->and($identity->last_seen_at->greaterThan($identity->first_seen_at))->toBeTrue();
});

it('never clears a known key or external id on a status-only write', function (): void {
    $user     = User::factory()->create();
    $recorded = ProviderIdentity::factory()->for($user)->create([
        'provider'    => 'moodle',
        'key'         => 'nc0012345678',
        'external_id' => '42',
        'key_source'  => ProviderKeySourceEnum::DERIVED,
        'status'      => 'pending',
    ]);

    $identity = app(ProviderIdentityService::class)->record($user, 'moodle', null, 'succeeded');

    expect($identity->status)->toBe('succeeded')
        ->and($identity->key)->toBe('nc0012345678')
        ->and($identity->external_id)->toBe('42')
        ->and($identity->key_source)->toBe(ProviderKeySourceEnum::DERIVED)
        ->and($identity->id)->toBe($recorded->id);
});

it('records an independent row for the same learner at each provider', function (): void {
    $user    = User::factory()->create();
    $service = app(ProviderIdentityService::class);

    $service->record($user, 'moodle', new ProviderIdentityData('nc0012345678', '42', ProviderKeySourceEnum::DERIVED));
    $service->record($user, 'niliroom', new ProviderIdentityData('eshop/user-7', 'identity-7', ProviderKeySourceEnum::DERIVED));

    expect(ProviderIdentity::query()->where('user_id', $user->id)->count())->toBe(2);
});
