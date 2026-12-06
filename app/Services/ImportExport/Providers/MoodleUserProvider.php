<?php

declare(strict_types=1);

namespace App\Services\ImportExport\Providers;

use App\Contracts\ImportExport\UserProvisioningProvider;
use App\Contracts\Integrations\MoodleClientContract;
use App\Data\Provisioning\ProviderIdentityData;
use App\Enums\ProviderKeySourceEnum;
use App\Exceptions\Integrations\UnrecoverableProvisioningException;
use App\Models\User;
use App\Services\Provisioning\LearnerKey;
use App\Services\Provisioning\MoodleLearner;

final readonly class MoodleUserProvider implements UserProvisioningProvider
{
    public function __construct(
        private MoodleClientContract $client,
        private MoodleLearner $learners,
    ) {}

    public function ensureUser(User $user, ?ProviderIdentityData $recorded = null): ProviderIdentityData
    {
        if (! $this->client->isEnabled()) {
            throw new UnrecoverableProvisioningException('Provider is disabled.');
        }
        $this->client->assertConfigured();
        [$userId, $username] = $this->learners->resolveForGrant($user, $recorded);

        return new ProviderIdentityData(
            key: $username,
            externalId: (string) $userId,
            source: ProviderKeySourceEnum::DERIVED,
        );
    }

    public function expectedKey(User $user): string
    {
        return LearnerKey::for($user);
    }

    public function canReplay(): bool
    {
        return true;
    }
}
