<?php

declare(strict_types=1);

namespace App\Services\ImportExport\Providers;

use App\Contracts\ImportExport\UserProvisioningProvider;
use App\Contracts\Integrations\SkyroomClientContract;
use App\Data\Provisioning\ProviderIdentityData;
use App\Enums\ProviderKeySourceEnum;
use App\Exceptions\Integrations\UnrecoverableProvisioningException;
use App\Models\User;

final readonly class SkyroomUserProvider implements UserProvisioningProvider
{
    public function __construct(private SkyroomClientContract $client) {}

    public function ensureUser(User $user, ?ProviderIdentityData $recorded = null): ProviderIdentityData
    {
        if (! $this->client->isEnabled()) {
            throw new UnrecoverableProvisioningException('Provider is disabled.');
        }
        $this->client->assertConfigured();
        $result        = $this->client->findOrCreateUser($user);
        $skyroomUserId = $result['skyroom_user_id'] ?? null;

        return new ProviderIdentityData(
            key: 'user-'.$user->id,
            externalId: is_numeric($skyroomUserId) ? (string) $skyroomUserId : null,
            source: ProviderKeySourceEnum::DERIVED,
        );
    }

    public function expectedKey(User $user): string
    {
        return 'user-'.$user->id;
    }

    public function canReplay(): bool
    {
        return true;
    }
}
