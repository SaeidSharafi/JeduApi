<?php

declare(strict_types=1);

namespace App\Data\Admin\Settings\Gateway;

use Spatie\LaravelData\Data;

final class AcecrLegacyGatewaySettingData extends Data
{
    public function __construct(
        public string $terminal_id,
        public string $additional_data = 'qazvin.jdereg.ir',
    ) {}

    public static function rules(): array
    {
        return [
            'terminal_id'     => ['required', 'string'],
            'additional_data' => [
                'sometimes',
                'string',
                'regex:/\\A(?=.{1,253}\\z)(?:[a-zA-Z0-9](?:[a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?)(?:\\.[a-zA-Z0-9](?:[a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?)*\\z/',
            ],
        ];
    }

    public static function schema(): array
    {
        return [
            'credentials' => [
                [
                    'key'      => 'terminal_id',
                    'type'     => 'text',
                    'label'    => __('payment_gateways.acecr_legacy.merchant_id'),
                    'required' => true,
                ],
                [
                    'key'      => 'additional_data',
                    'type'     => 'text',
                    'label'    => __('payment_gateways.acecr_legacy.additional_data'),
                    'required' => false,
                ],
            ],
        ];
    }
}
