<?php

declare(strict_types=1);

namespace App\Services\Provisioning;

use App\Data\Provisioning\ProviderIdentityData;
use App\Models\ProviderIdentity;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * The one writer of a learner's identity at a provider.
 *
 * A provisioning attempt and an import run both go through this service, so a
 * learner keeps exactly one row per provider no matter which path touched them
 * first. `first_seen_at` marks the first write and `last_seen_at` moves on every
 * write; a status-only write (import progress) never erases a known key or the
 * provider's recorded learner id.
 */
final class ProviderIdentityService
{
    private const string DEFAULT_STATUS = 'pending';

    public function find(User $user, string $provider): ?ProviderIdentity
    {
        return ProviderIdentity::query()
            ->where('user_id', $user->id)
            ->where('provider', $provider)
            ->first();
    }

    public function record(
        User $user,
        string $provider,
        ?ProviderIdentityData $identity,
        ?string $status = null,
        ?string $idempotencyKey = null,
    ): ProviderIdentity {
        try {
            return $this->write($user, $provider, $identity, $status, $idempotencyKey);
        } catch (UniqueConstraintViolationException) {
            // Another writer won the unique (user, provider) race between our
            // read and insert; one retry now updates the row it created.
            return $this->write($user, $provider, $identity, $status, $idempotencyKey);
        }
    }

    private function write(
        User $user,
        string $provider,
        ?ProviderIdentityData $identity,
        ?string $status,
        ?string $idempotencyKey,
    ): ProviderIdentity {
        $recorded = $this->find($user, $provider);
        $now      = now();

        if ($recorded === null) {
            return ProviderIdentity::query()->create([
                'user_id'         => $user->id,
                'provider'        => $provider,
                'idempotency_key' => $idempotencyKey ?? 'provision-user:'.$user->id.':'.$provider,
                'status'          => $status         ?? self::DEFAULT_STATUS,
                'key'             => $identity?->key,
                'external_id'     => $identity?->externalId,
                'key_source'      => $identity?->source,
                'first_seen_at'   => $now,
                'last_seen_at'    => $now,
            ]);
        }

        $attributes = ['last_seen_at' => $now];

        if ($status !== null) {
            $attributes['status'] = $status;
        }

        if ($identity !== null) {
            $attributes['key_source'] = $identity->source;
            if ($identity->key !== null) {
                $attributes['key'] = $identity->key;
            }
            if ($identity->externalId !== null) {
                $attributes['external_id'] = $identity->externalId;
            }
        }

        $recorded->forceFill($attributes)->save();

        return $recorded;
    }
}
