<?php

declare(strict_types=1);

namespace App\Enums;

use App\Enums\Product\DeliveryMethodEnum;

/**
 * How the course is delivered, normalized across Shop and IMS vocabularies.
 *
 * Shop has more specific delivery methods than IMS; they collapse into these
 * four values. The raw Shop method stays available on the product card.
 */
enum InstructorCourseDeliveryMethodEnum: string
{
    case IN_PERSON = 'in_person';
    case ONLINE    = 'online';
    case OFFLINE   = 'offline';
    case HYBRID    = 'hybrid';

    public static function fromShopMethod(?DeliveryMethodEnum $method): ?self
    {
        return match ($method) {
            DeliveryMethodEnum::IN_PERSON => self::IN_PERSON,
            DeliveryMethodEnum::LMS_MOODLE,
            DeliveryMethodEnum::LMS_EIGHT,
            DeliveryMethodEnum::LIVE_SESSION_NILIROOM,
            DeliveryMethodEnum::LIVE_SESSION_SKYROOM => self::ONLINE,
            DeliveryMethodEnum::VIDEO_PLATFORM_SPOTPLAYER,
            DeliveryMethodEnum::DIRECT_DOWNLOAD => self::OFFLINE,
            DeliveryMethodEnum::BUNDLE          => null,
            default                             => null,
        };
    }

    public static function fromImsMode(?string $mode): ?self
    {
        return match ($mode) {
            'in_person' => self::IN_PERSON,
            'virtual'   => self::ONLINE,
            'hybrid'    => self::HYBRID,
            default     => null,
        };
    }
}
