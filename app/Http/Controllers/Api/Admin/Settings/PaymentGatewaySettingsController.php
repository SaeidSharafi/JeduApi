<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin\Settings;

use App\Actions\Admin\Settings\BuildPaymentGatewaySettingAction;
use App\Actions\Admin\Settings\UpdateAcecrGatewaySettingsAction;
use App\Contracts\ApiResponseInterface;
use App\Data\Admin\Settings\Gateway\GatewaySettingCreateData;
use App\Enums\Payment\PaymentMethodEnum;
use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Services\SettingsService;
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
     * - `key` (string): Gateway identifier. One of: `mellat_gateway`, `acecr_legacy_gateway`, `acecr_gateway`, `wallet`, `bank_transfer`, `digipay`.
     * - `schema` (object): Grouped field definitions. Groups: `general`, `credentials`, `testing`.
     * - `settings` (object): Current stored values. Registered credentials are returned as `***REDACTED***`, including values inherited from the configuration fallback.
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
    public function index(BuildPaymentGatewaySettingAction $buildGatewaySetting): ApiResponseInterface
    {
        Gate::authorize('view-payment', Setting::class);

        return apiResponse()->success($buildGatewaySetting->all());
    }

    /**
     * Get gateway setting
     *
     * @urlParam gateway string required The gateway key. Enum: `mellat_gateway`, `acecr_legacy_gateway`, `acecr_gateway`, `wallet`, `bank_transfer`, `digipay`. Example: mellat_gateway
     *
     * @responseFile 200 resources/responses/admin/settings/payment-gateways/show.json
     * @responseFile 403 resources/responses/403.json
     */
    public function show(PaymentMethodEnum $gateway, BuildPaymentGatewaySettingAction $buildGatewaySetting): ApiResponseInterface
    {
        Gate::authorize('view-payment', Setting::class);

        return apiResponse()->success($buildGatewaySetting->settings($gateway));
    }

    /**
     * Update payment gateway settings.
     *
     * Updates configuration for a specific payment gateway. Registered credentials are encrypted at rest
     * and masked in every response. To keep an existing credential unchanged, omit the field or send
     * `null`; sending `***REDACTED***` back also keeps it.
     *
     * <aside class="warning">The request body varies by gateway. All gateways share the common fields below, with additional fields per gateway.</aside>
     *
     * ### Top-level fields (all gateways):
     * - `enabled` (boolean, required): Whether the gateway is active and available for use.
     * - `shop_enabled` (boolean, required): Whether the gateway is offered to customers at checkout.
     * - `wallet_topup_enabled` (boolean, optional): Whether an otherwise supported gateway may be used for wallet top-up. Defaults to `false`. Independent of `shop_enabled`; `enabled` must be true. Wallet and bank transfer do not support the top-up purpose, so setting this flag does not make them eligible.
     * - `label` (string, required): Display name shown to customers.
     * - `description` (string, optional): Description shown at checkout.
     * - `icon` (integer, optional): Media ID of the gateway icon image.
     * - `ims_bank_account_number` (string, optional): IMS settlement account number. **Encrypted at rest.**
     * - `config` (object, required for gateways with provider-specific settings): Provider-specific settings. The fields below are nested inside this object.
     *
     * ### Gateway: `mellat_gateway`
     * - `config`:
     *   - `terminal_id` (string, required): Terminal ID provided by Mellat bank.
     *   - `payer_id` (string, optional): Payer identifier sent to Mellat. On a terminal shared by several services it distinguishes this service in the bank's reports. Default: `0`.
     *   - `username` (string, required): Mellat merchant username.
     *   - `password` (string, required on first save / nullable on update): Mellat merchant password. **Encrypted at rest.** Omit or send `null` to keep existing.
     *   - `test_mode` (boolean, optional): Enable test/sandbox mode. Default: `false`.
     *
     * ### Gateway: `acecr_legacy_gateway`
     * - `config.terminal_id` (string, required): ACECR integrated merchant identifier, without the `Integrated:` prefix. This is not the direct Mellat terminal ID.
     * - `config.additional_data` (string, optional): Free-form `additionaldata` sent to the provider. Blank sends `ResNumber : <reference>`.
     *
     * ### Gateway: `acecr_gateway` (ACECR REST)
     * - `config.api_key`, `config.api_secret`, `config.webhook_secret`: Write-only center credentials. Omit, send `null`, or echo the mask to keep saved values. Server environment values remain fallbacks.
     * - `config.gateway` (optional): Provider gateway override; blank uses the center default.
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
     * @urlParam gateway string required The gateway key. Enum: `mellat_gateway`, `acecr_legacy_gateway`, `acecr_gateway`, `wallet`, `bank_transfer`, `digipay`. Example: mellat_gateway
     *
     * @responseFile 200 resources/responses/admin/settings/payment-gateways/show.json
     * @responseFile 403 resources/responses/403.json
     * @responseFile 422 resources/responses/422.json
     */
    public function update(
        GatewaySettingCreateData $request,
        PaymentMethodEnum $gateway,
        UpdateAcecrGatewaySettingsAction $updateAcecr,
        BuildPaymentGatewaySettingAction $buildGatewaySetting,
    ): ApiResponseInterface {
        Gate::authorize('update-payment', Setting::class);

        if ($gateway === PaymentMethodEnum::ACECR_GATEWAY) {
            $updateAcecr->handle($request);
        } else {
            $this->settingsService->set($gateway->settingKey(), $request->toArray());
        }

        return apiResponse()->success($buildGatewaySetting->settings($gateway));
    }
}
