<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin\Settings;

use App\Contracts\ApiResponseInterface;
use App\Data\Admin\MediaData;
use App\Data\Admin\Settings\Gateway\GatewaySettingCreateData;
use App\Enums\Payment\PaymentMethodEnum;
use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Services\SettingsService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * @group Admin - Settings Management
 *
 * @authenticated
 */
final class PaymentGatewaySettingsController extends Controller
{
    public function __construct(private readonly SettingsService $settingsService) {}

    /**
     * List all payment gateway settings.
     *
     * Returns all payment gateways with their current configuration and the field schema
     * needed for the frontend to render the settings form.
     *
     * Each item in `gateways` contains:
     * - `key` (string): Gateway identifier. One of: `mellat`, `wallet`, `bank_transfer`, `digipay`.
     * - `schema` (object): Grouped field definitions. Groups: `general`, `credentials`, `testing`.
     * - `settings` (object): Current stored values. Sensitive fields are returned as `••••••`.
     *
     * Each field in `schema` has:
     * - `key` (string): Field key matching the request body field name.
     * - `type` (string): One of `text`, `password`, `textarea`, `url`, `boolean`, `media`.
     * - `label` (string): Localized human-readable label.
     * - `required` (boolean): Whether the field is required.
     * - `sensitive` (boolean, optional): Whether the stored value is masked on read-back.
     *
     * @responseFile 200 resources/responses/admin/settings/payment-gateways/index.json
     * @responseFile 403 resources/responses/403.json
     */
    public function index(): ApiResponseInterface
    {
        Gate::authorize('view-payment', Setting::class);

        $gateways = collect(PaymentMethodEnum::cases())
            ->filter(fn (PaymentMethodEnum $gateway): bool => $gateway->settingKey() !== null)
            ->map(function (PaymentMethodEnum $gateway): array {
                $stored = $this->settingsService->get($gateway->settingKey(), config($gateway->settingKey()->value));

                if (isset($stored['icon']) && is_array($stored['icon'])) {
                    $stored['icon'] = MediaData::from($stored['icon']);
                }

                return [
                    'key'      => $gateway->value,
                    'label'    => $gateway->translate(),
                    'schema'   => GatewaySettingCreateData::schemaForGateway($gateway),
                    'settings' => $stored,
                ];
            });

        return apiResponse()->success($gateways->values());
    }

    /**
     * Get gateway setting
     *
     * @urlParam gateway string required The gateway key. Enum: `mellat`, `wallet`, `bank_transfer`, `digipay`. Example: mellat
     *
     * @responseFile 200 resources/responses/admin/settings/payment-gateways/show.json
     * @responseFile 403 resources/responses/403.json
     */
    public function show(PaymentMethodEnum $gateway): ApiResponseInterface
    {
        Gate::authorize('view-payment', Setting::class);

        $gatewayData = $this->settingsService->get($gateway->settingKey(), config($gateway->settingKey()->value));

        return apiResponse()->success($gatewayData);
    }

    /**
     * Update payment gateway settings.
     *
     * Updates configuration for a specific payment gateway. Sensitive fields are encrypted at rest.
     * To keep an existing sensitive value unchanged, omit the field or send `null`.
     *
     * <aside class="warning">The request body varies by gateway. All gateways share the common fields below, with additional fields per gateway.</aside>
     *
     * ### Top-level fields (all gateways):
     * - `enabled` (boolean, required): Whether the gateway is active and available for use.
     * - `shop_enabled` (boolean, required): Whether the gateway is offered to customers at checkout.
     * - `wallet_topup_enabled` (boolean, optional): Whether the gateway may be used for wallet top-up. Defaults to `false`. Independent of `shop_enabled`; `enabled` must be true for the gateway to be eligible.
     * - `label` (string, required): Display name shown to customers.
     * - `description` (string, optional): Description shown at checkout.
     * - `icon` (integer, optional): Media ID of the gateway icon image.
     * - `ims_bank_account_number` (string, optional): IMS settlement account number. **Encrypted at rest.**
     * - `config` (object, required for gateways with provider-specific settings): Provider-specific settings. The fields below are nested inside this object.
     *
     * ### Gateway: `mellat`
     * - `config`:
     *   - `terminal_id` (string, required): Terminal ID provided by Mellat bank.
     *   - `payer_id` (string, optional): Payer identifier sent to Mellat. On a terminal shared by several services it distinguishes this service in the bank's reports. Default: `0`.
     *   - `username` (string, required): Mellat merchant username.
     *   - `password` (string, required on first save / nullable on update): Mellat merchant password. **Encrypted at rest.** Omit or send `null` to keep existing.
     *   - `test_mode` (boolean, optional): Enable test/sandbox mode. Default: `false`.
     *
     * ### Gateway: `digipay`
     * - `config`:
     *   - `client_id` (string, required): Digipay OAuth client ID.
     *   - `client_secret` (string, required on first save / nullable on update): Digipay OAuth client secret. **Encrypted at rest.** Omit or send `null` to keep existing.
     *   - `username` (string, required): Digipay merchant username.
     *   - `password` (string, required on first save / nullable on update): Digipay merchant password. **Encrypted at rest.** Omit or send `null` to keep existing.
     *   - `sandbox_mode` (boolean, optional): Enable Digipay UAT/sandbox mode. Default: `false`.
     *
     * ### Gateway: `wallet`
     * No additional fields beyond common fields.
     *
     * ### Gateway: `bank_transfer`
     * No additional fields beyond common fields.
     *
     * @urlParam gateway string required The gateway key. Enum: `mellat`, `wallet`, `bank_transfer`, `digipay`. Example: mellat
     *
     * @responseFile 200 resources/responses/admin/settings/payment-gateways/show.json
     * @responseFile 403 resources/responses/403.json
     * @responseFile 422 resources/responses/422.json
     */
    public function update(GatewaySettingCreateData $request, PaymentMethodEnum $gateway): ApiResponseInterface
    {
        Gate::authorize('update-payment', Setting::class);

        $this->settingsService->set($gateway->settingKey(), $request->toArray());
        $gatewayData = $this->settingsService->get($gateway->settingKey());

        return apiResponse()->success($gatewayData);
    }
}
