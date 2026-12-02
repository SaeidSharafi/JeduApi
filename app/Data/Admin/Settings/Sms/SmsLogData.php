<?php

declare(strict_types=1);

namespace App\Data\Admin\Settings\Sms;

use App\Models\SmsLog;
use Spatie\LaravelData\Data;

/**
 * One outbound SMS attempt as the admin delivery log shows it.
 *
 * `status` is the provider outcome code: the HTTP status on a failed HTTP
 * call, the provider business status on a 2xx response (which is the HTTP
 * status for every provider except Navaphone), or `0` for a skipped attempt
 * whose reason lives in `data.reason`; `mechanism` tells the admin whether the
 * message left as a pattern, service-line text or bulk text.
 */
final class SmsLogData extends Data
{
    /**
     * @param  array<int, string>|string  $to
     * @param  array<string, mixed>|null  $data
     */
    public function __construct(
        public int $id,
        public int $status,
        public string $type,
        public array|string $to,
        public string $from,
        public ?string $content,
        public ?string $provider,
        public ?string $mechanism,
        public ?string $provider_message_id,
        public ?string $delivery_status,
        public ?array $data,
        public ?string $sent_at,
    ) {}

    public static function fromModel(SmsLog $log): self
    {
        return new self(
            (int) $log->id,
            (int) $log->status,
            (string) $log->type,
            $log->to,
            (string) $log->from,
            $log->content,
            $log->provider,
            $log->mechanism,
            $log->provider_message_id,
            $log->delivery_status,
            $log->data,
            $log->sent_at?->toISOString(),
        );
    }
}
