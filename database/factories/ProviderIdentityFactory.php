<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\ProviderIdentity;
use App\Models\User;
use BackedEnum;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ProviderIdentity> */
final class ProviderIdentityFactory extends Factory
{
    protected $model = ProviderIdentity::class;

    public function definition(): array
    {
        return [
            'user_id'         => User::factory(),
            'provider'        => 'moodle',
            'idempotency_key' => static fn (array $attributes): string => 'provision-user:'.$attributes['user_id'].':'.($attributes['provider'] instanceof BackedEnum ? $attributes['provider']->value : $attributes['provider']),
            'status'          => 'pending',
            'key'             => null,
            'external_id'     => null,
            'key_source'      => null,
            'first_seen_at'   => now(),
            'last_seen_at'    => now(),
        ];
    }
}
