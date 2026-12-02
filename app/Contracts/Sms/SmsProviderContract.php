<?php

declare(strict_types=1);

namespace App\Contracts\Sms;

use App\Data\Sms\PatternRef;
use App\Data\Sms\SmsSendResult;
use App\Enums\Sms\SmsGatewayEnum;
use App\Enums\Sms\SmsMechanismEnum;
use App\Enums\Sms\SmsSkipReasonEnum;

/**
 * One SMS provider adapter.
 *
 * Capabilities are per account and line, not per vendor: an IPPanel account
 * with a service line can send service text, one without cannot.
 */
interface SmsProviderContract
{
    public function key(): SmsGatewayEnum;

    /**
     * @return list<SmsMechanismEnum>
     */
    public function mechanisms(): array;

    /**
     * @param  array<string, int|string>  $values  semantic name => value
     */
    public function sendPatternMessage(PatternRef $pattern, array $values, string $to, string $optionKey): SmsSendResult;

    public function sendServiceText(string $to, string $text, string $optionKey): SmsSendResult;

    public function sendBulkText(string $to, string $text, string $optionKey): SmsSendResult;

    /**
     * Record an attempt the notification-option gate blocked before the
     * gateway was consulted.
     *
     * The adapter owns the shape of `sms_logs`, including the sender the
     * attempt would have used, so both gates write the same row.
     *
     * @param  array<int, string>|string  $to
     */
    public function recordSkipped(array|string $to, string $content, string $type, SmsSkipReasonEnum $reason): void;

    public function isConfigured(): bool;
}
