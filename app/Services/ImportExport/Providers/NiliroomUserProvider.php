<?php

declare(strict_types=1);

namespace App\Services\ImportExport\Providers;

use App\Contracts\ImportExport\UserProvisioningProvider;
use App\Contracts\Integrations\NiliroomClientContract;
use App\Data\Provisioning\ProviderIdentityData;
use App\Enums\ProviderKeySourceEnum;
use App\Exceptions\Integrations\UnrecoverableProvisioningException;
use App\Models\User;

final readonly class NiliroomUserProvider implements UserProvisioningProvider
{
    public function __construct(private NiliroomClientContract $client) {}

    public function ensureUser(User $user, ?ProviderIdentityData $recorded = null): ProviderIdentityData
    {
        if (! $this->client->isEnabled()) {
            throw new UnrecoverableProvisioningException('Provider is disabled.');
        }
        $this->client->assertConfigured();

        return new ProviderIdentityData(
            key: 'eshop/user-'.$user->id,
            externalId: $this->client->ensureUser($user),
            source: ProviderKeySourceEnum::DERIVED,
        );
    }

    public function expectedKey(User $user): string
    {
        return 'eshop/user-'.$user->id;
    }

    public function canReplay(): bool
    {
        return true;
    }
}
