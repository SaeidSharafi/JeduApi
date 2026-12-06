<?php

declare(strict_types=1);

namespace App\Enums;

use App\Traits\AdvanceEnum;

/**
 * The direction of a mismatch between the access window the shop intends to
 * grant and the access a provider actually holds.
 *
 * A mismatch is never reported for a provider that could not be read; those
 * rows stay in the `unknown` bucket instead of being named as drift.
 */
enum AccessDriftDirectionEnum: string
{
    /** @use AdvanceEnum<value-of<self>> */
    use AdvanceEnum;

    /** The intended window has ended, yet the provider still lists the learner. */
    case PROVIDER_STILL_ALLOWS_AFTER_EXPIRY = 'provider_still_allows_after_expiry';

    /** The recorded grant ends earlier than intended, or the provider no longer lists an active learner. */
    case PROVIDER_ENDS_EARLIER = 'provider_ends_earlier';

    /** One side is unlimited and the other is bounded. */
    case UNLIMITED_MISMATCH = 'unlimited_mismatch';
}
