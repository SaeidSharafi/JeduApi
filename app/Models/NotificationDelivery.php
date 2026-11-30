<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One claimed delivery of one customer notification on one channel.
 *
 * A row is a claim, not a receipt: `pending` may be re-claimed after two
 * minutes, `sent` and `skipped` are terminal, and `failed` may be retried.
 */
final class NotificationDelivery extends Model
{
    public const string STATUS_PENDING = 'pending';

    public const string STATUS_SENT = 'sent';

    public const string STATUS_SKIPPED = 'skipped';

    public const string STATUS_FAILED = 'failed';

    public const int STALE_AFTER_SECONDS = 120;

    protected $guarded = [];

    public function isTerminal(): bool
    {
        return $this->status === self::STATUS_SENT || $this->status === self::STATUS_SKIPPED;
    }

    protected function casts(): array
    {
        return [
            'attempts'     => 'integer',
            'claimed_at'   => 'datetime',
            'completed_at' => 'datetime',
        ];
    }
}
