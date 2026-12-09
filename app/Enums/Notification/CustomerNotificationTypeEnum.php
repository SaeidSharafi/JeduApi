<?php

declare(strict_types=1);

namespace App\Enums\Notification;

use App\Enums\Sms\SmsNotificationOptionEnum;

/**
 * Every customer-facing notification type.
 *
 * This enum is the single place mapping a type key to its translation keys, its
 * resource type and its SMS option, so the feed and the SMS gate cannot drift.
 */
enum CustomerNotificationTypeEnum: string
{
    case PAYMENT_RECEIVED      = 'payment_received';
    case ORDER_COMPLETED       = 'order_completed';
    case PAYMENT_FAILED        = 'payment_failed';
    case ORDER_PLACED          = 'order_placed';
    case ORDER_REGISTERED      = 'order_registered';
    case ORDER_CANCELLED       = 'order_cancelled';
    case ACCESS_READY          = 'access_ready';
    case PROVISIONING_DELAYED  = 'provisioning_delayed';
    case ACCESS_EXPIRING       = 'access_expiring';
    case REFUND_REQUESTED      = 'refund_requested';
    case REFUND_COMPLETED      = 'refund_completed';
    case WALLET_TOPUP          = 'wallet_topup';
    case WALLET_GIFT_ALLOCATED = 'wallet_gift_allocated';

    public function titleKey(): string
    {
        return "messages.notifications.{$this->value}.title";
    }

    public function messageKey(): string
    {
        return "messages.notifications.{$this->value}.message";
    }

    public function resourceType(): string
    {
        return match ($this) {
            self::PAYMENT_RECEIVED, self::PAYMENT_FAILED, self::WALLET_TOPUP      => 'payment',
            self::ACCESS_READY, self::PROVISIONING_DELAYED, self::ACCESS_EXPIRING => 'enrollment',
            self::REFUND_REQUESTED, self::REFUND_COMPLETED                        => 'refund',
            self::WALLET_GIFT_ALLOCATED                                           => 'wallet_transaction',
            default                                                               => 'order',
        };
    }

    public function smsOption(): ?SmsNotificationOptionEnum
    {
        return match ($this) {
            self::PAYMENT_RECEIVED      => SmsNotificationOptionEnum::ORDER_PAID,
            self::ORDER_REGISTERED      => SmsNotificationOptionEnum::ORDER_REGISTERED,
            self::ORDER_COMPLETED       => SmsNotificationOptionEnum::ORDER_COMPLETED,
            self::ACCESS_READY          => SmsNotificationOptionEnum::ENROLLMENT_READY,
            self::PROVISIONING_DELAYED  => SmsNotificationOptionEnum::PROVISIONING_DELAYED,
            self::ACCESS_EXPIRING       => SmsNotificationOptionEnum::ACCESS_EXPIRING,
            self::REFUND_COMPLETED      => SmsNotificationOptionEnum::REFUND_COMPLETED,
            self::WALLET_TOPUP          => SmsNotificationOptionEnum::WALLET_TOPUP,
            self::WALLET_GIFT_ALLOCATED => SmsNotificationOptionEnum::WALLET_CAMPAIGN_CREDITED,
            default                     => null,
        };
    }
}
