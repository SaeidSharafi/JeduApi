<?php

declare(strict_types=1);

use App\Models\ProviderIdentity;
use App\Models\User;

it('to array', function (): void {
    $identity = ProviderIdentity::factory()->create();

    $array = $identity->toArray();

    expect($array)->toBeArray()
        ->and($array)->toHaveKeys([
            'id',
            'user_id',
            'provider',
            'idempotency_key',
            'status',
            'key',
            'external_id',
            'key_source',
            'first_seen_at',
            'last_seen_at',
            'created_at',
            'updated_at',
        ]);
});

it('belongs to its local user', function (): void {
    $user     = User::factory()->create();
    $identity = ProviderIdentity::factory()->for($user)->create();

    expect($identity->user)->toBeInstanceOf(User::class)
        ->and($identity->user->id)->toBe($user->id);
});
