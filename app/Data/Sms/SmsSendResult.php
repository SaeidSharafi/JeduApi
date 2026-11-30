<?php

declare(strict_types=1);

namespace App\Data\Sms;

/**
 * The normalized outcome of one provider call.
 *
 * `rawBody` is the provider response, truncated before it is persisted, so a
 * rejected pattern can be diagnosed from `sms_logs` alone. `skipped` marks an
 * attempt the gateway refused before any HTTP call (kill switch, no credential).
 */
final readonly class SmsSendResult
{
    public function __construct(
        public bool $ok,
        public ?string $providerMessageId = null,
        public ?int $httpStatus = null,
        public ?string $rawBody = null,
        public ?string $error = null,
        public bool $skipped = false,
    ) {}

    public static function success(?string $messageId = null, ?int $status = null, ?string $body = null): self
    {
        return new self(true, $messageId, $status, $body);
    }

    public static function failure(string $error, ?int $status = null, ?string $body = null): self
    {
        return new self(false, null, $status, $body, $error);
    }

    public static function skipped(string $reason): self
    {
        return new self(false, error: $reason, skipped: true);
    }
}
