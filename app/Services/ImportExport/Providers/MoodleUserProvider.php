<?php

declare(strict_types=1);

namespace App\Services\ImportExport\Providers;

use App\Contracts\ImportExport\UserProvisioningProvider;
use App\Contracts\Integrations\MoodleClientContract;
use App\Data\Provisioning\ProviderIdentityData;
use App\Enums\ProviderKeySourceEnum;
use App\Exceptions\Integrations\UnrecoverableProvisioningException;
use App\Models\User;

final readonly class MoodleUserProvider implements UserProvisioningProvider
{
    public function __construct(private MoodleClientContract $client) {}

    public function ensureUser(User $user): ProviderIdentityData
    {
        if (! $this->client->isEnabled()) {
            throw new UnrecoverableProvisioningException('Provider is disabled.');
        }
        $this->client->assertConfigured();
        [$userId, $username] = $this->client->findOrCreateUser($user);

        return new ProviderIdentityData(
            key: $username,
            externalId: (string) $userId,
            source: ProviderKeySourceEnum::DERIVED,
        );
    }

    public function canReplay(): bool
    {
        return true;
    }
}
