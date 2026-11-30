<?php

declare(strict_types=1);

namespace App\Data\Admin\Settings\Gateway;

use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Regex;
use Spatie\LaravelData\Data;

final class AcecrGatewaySettingData extends Data
{
    public function __construct(
        #[Max(1024)] public ?string $api_key = null,
        #[Max(1024)] public ?string $api_secret = null,
        #[Max(1024)] public ?string $webhook_secret = null,
        #[Max(64), Regex('/\A[A-Za-z0-9_-]+\z/')] public ?string $gateway = null,
    ) {}

    public static function schema(): array
    {
        return [
            'credentials' => [
                ['key' => 'api_key', 'type' => 'password', 'label' => __('payment_gateways.acecr.api_key'), 'required' => false, 'sensitive' => true],
                ['key' => 'api_secret', 'type' => 'password', 'label' => __('payment_gateways.acecr.api_secret'), 'required' => false, 'sensitive' => true],
                ['key' => 'webhook_secret', 'type' => 'password', 'label' => __('payment_gateways.acecr.webhook_secret'), 'required' => false, 'sensitive' => true],
                ['key' => 'gateway', 'type' => 'text', 'label' => __('payment_gateways.acecr.gateway'), 'required' => false],
            ],
        ];
    }
}
