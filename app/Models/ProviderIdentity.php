<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ProviderKeySourceEnum;
use Database\Factories\ProviderIdentityFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The durable record of who a learner is at one provider.
 *
 * A learner has one row per provider: a provisioning attempt and an import run
 * both write the same row, so the shop never addresses the same person twice.
 * `provider` stays a string because it unites the provisioning vocabulary with
 * the import-only providers.
 */
final class ProviderIdentity extends Model
{
    /** @use HasFactory<ProviderIdentityFactory> */
    use HasFactory;

    protected $fillable = [
        'user_id',
        'provider',
        'idempotency_key',
        'status',
        'key',
        'external_id',
        'key_source',
        'first_seen_at',
        'last_seen_at',
    ];

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    protected function casts(): array
    {
        return [
            'key_source'    => ProviderKeySourceEnum::class,
            'first_seen_at' => 'datetime',
            'last_seen_at'  => 'datetime',
        ];
    }
}
