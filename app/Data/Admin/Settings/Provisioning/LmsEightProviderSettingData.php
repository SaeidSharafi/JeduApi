<?php

declare(strict_types=1);

namespace App\Data\Admin\Settings\Provisioning;

/**
 * The flat LMS Eight provider settings the panel edits.
 *
 * Required fields follow the adapter's own readiness check: an enabled LMS
 * Eight provider needs a base URL, an API key and the request Origin the
 * provider uses to authorize the shop's source.
 */
final class LmsEightProviderSettingData extends ProvisioningProviderSettingData
{
    public function __construct(
        public bool $enabled,
        public ?string $base_url = null,
        public ?string $api_key = null,
        public ?string $origin = null,
        public ?int $timeout = null,
    ) {}

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    public static function schema(): array
    {
        return [
            'general' => [
                self::enabledField(),
                [
                    'key'      => 'timeout',
                    'type'     => 'number',
                    'label'    => __('provisioning.fields.timeout'),
                    'required' => false,
                    'default'  => 15,
                ],
            ],
            'connection' => [
                [
                    'key'      => 'base_url',
                    'type'     => 'url',
                    'label'    => __('provisioning.fields.base_url'),
                    'required' => true,
                ],
                [
                    'key'       => 'api_key',
                    'type'      => 'password',
                    'label'     => __('provisioning.fields.api_key'),
                    'required'  => true,
                    'sensitive' => true,
                ],
                [
                    'key'      => 'origin',
                    'type'     => 'url',
                    'label'    => __('provisioning.fields.origin'),
                    'required' => true,
                ],
            ],
        ];
    }

    /**
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return [
            'enabled'  => self::enabledRule(),
            'base_url' => ['nullable', 'url'],
            'api_key'  => ['nullable', 'string'],
            'origin'   => ['nullable', 'url'],
            'timeout'  => ['nullable', 'integer', 'min:1'],
        ];
    }
}
