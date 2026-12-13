<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin;

use App\Actions\Admin\Settings\Provisioning\BuildProvisioningProviderSettingAction;
use App\Contracts\ApiResponseInterface;
use App\Enums\Provisioning\ProvisioningProviderSettingsEnum;
use App\Http\Controllers\Controller;

/**
 * @group Admin - SSO
 *
 * @authenticated user
 */
final class SsoProvidersController extends Controller
{
    /**
     * List the SSO providers the admin panel can offer.
     *
     * Reports whether each SSO-capable provisioning provider is enabled and
     * configured, so the panel header can render a launch button only for a
     * provider that can actually mint a login URL. The state is computed by the
     * same action that feeds the provisioning settings screen, which the
     * adapter-agreement test keeps in sync with the integration services.
     *
     * Any authenticated staff member may read this: it exposes only booleans,
     * never a stored credential, and the header renders for every staff role.
     *
     * @responseFile resources/responses/admin/sso/providers.json
     *
     * @response 401 {"message": "Unauthenticated."}
     */
    public function __invoke(BuildProvisioningProviderSettingAction $buildProviderSetting): ApiResponseInterface
    {
        $providers = collect([
            ProvisioningProviderSettingsEnum::MOODLE,
            ProvisioningProviderSettingsEnum::LMS_EIGHT,
        ])->map(fn (ProvisioningProviderSettingsEnum $provider): array => [
            'key'   => $provider->value,
            'state' => $buildProviderSetting->handle($provider)['state'],
        ])->values();

        return apiResponse()->success($providers);
    }
}
