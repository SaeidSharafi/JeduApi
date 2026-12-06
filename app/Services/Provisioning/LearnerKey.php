<?php

declare(strict_types=1);

namespace App\Services\Provisioning;

use App\Enums\User\CivilIdTypeEnum;
use App\Exceptions\Integrations\UnrecoverableProvisioningException;
use App\Helpers\CanonicalCivilId;
use App\Models\User;

/**
 * Derives the shared username for providers that address learners by civil ID.
 *
 * The key is a lowercase civil-ID-type prefix plus the normalized civil ID, so a
 * national code, a foreigner code and a passport number can never collide into
 * one provider account. Moodle also stores the same string as its idnumber.
 */
final class LearnerKey
{
    /** @var array<string, string> */
    private const array PREFIXES = [
        CivilIdTypeEnum::NATIONAL_CODE->value  => 'nc',
        CivilIdTypeEnum::IMMIGRANT_CODE->value => 'fc',
        CivilIdTypeEnum::PASSPORT->value       => 'pp',
    ];

    public static function for(User $user): string
    {
        $type    = self::typeOf($user);
        $civilId = CanonicalCivilId::normalize($user->civil_id);

        if ($type === null || $civilId === '') {
            throw new UnrecoverableProvisioningException(__('messages.provisioning.learner_key_missing'));
        }

        return self::PREFIXES[$type->value].$civilId;
    }

    /**
     * Read the stored value instead of the cast property: an unknown stored type
     * must surface as a provisioning failure, not as a ValueError from the enum cast.
     */
    private static function typeOf(User $user): ?CivilIdTypeEnum
    {
        $rawType = $user->getAttributes()['civil_id_type'] ?? null;

        return is_string($rawType) ? CivilIdTypeEnum::tryFrom($rawType) : null;
    }
}
