<?php

declare(strict_types=1);

namespace App\Enums\Product;

use App\Traits\AdvanceEnum;

enum FulfillmentTypeEnum: string
{
    /** @use AdvanceEnum<value-of<self>> */
    use AdvanceEnum;
    case DIGITAL           = 'digital';
    case PHYSICAL          = 'physical';
    case ONLINE_SERVICE    = 'online_service';
    case OFFLINE_SERVICE   = 'offline_service';
    case IN_PERSON_SERVICE = 'in_person_service';
    case COMPOSITE         = 'composite';

    /**
     * @return array<int, DeliveryMethodEnum>
     */
    public static function getDeliveryMethodsFor(string $fulfillmentType): array
    {
        $fulfillmentType = FulfillmentTypeEnum::tryFrom($fulfillmentType);

        return $fulfillmentType ? $fulfillmentType->getDeliveryMethods() : [];
    }

    /**
     * @return array<int, DeliveryMethodEnum>
     */
    public function getDeliveryMethods(): array
    {
        return match ($this) {
            self::DIGITAL => [
                DeliveryMethodEnum::DIRECT_DOWNLOAD,

            ],
            self::PHYSICAL       => [],
            self::ONLINE_SERVICE => [
                DeliveryMethodEnum::LIVE_SESSION_NILIROOM,
                DeliveryMethodEnum::LIVE_SESSION_SKYROOM,
                DeliveryMethodEnum::LMS_MOODLE,
                DeliveryMethodEnum::LMS_EIGHT,
            ],
            self::OFFLINE_SERVICE => [
                DeliveryMethodEnum::VIDEO_PLATFORM_SPOTPLAYER,
                // LMS Eight courses are also sold as offline_service so the same
                // catalog item is reachable from both fulfillment tabs. This list
                // is the single mapping from fulfillment type to delivery method;
                // do not add a reverse mapping on DeliveryMethodEnum — a second
                // hand-maintained table is exactly how SpotPlayer came to be
                // reported as online_service.
                DeliveryMethodEnum::LMS_EIGHT,
            ],
            self::IN_PERSON_SERVICE => [
                DeliveryMethodEnum::IN_PERSON,
            ],
            self::COMPOSITE => [DeliveryMethodEnum::BUNDLE],
        };
    }

    public function hasDeliveryMethod(DeliveryMethodEnum|string $deliveryMethod): bool
    {
        if (is_string($deliveryMethod)) {
            $deliveryMethod = DeliveryMethodEnum::tryFrom($deliveryMethod);
        }
        if (in_array($deliveryMethod, $this->getDeliveryMethods())) {
            return true;
        }

        return false;
    }
}
