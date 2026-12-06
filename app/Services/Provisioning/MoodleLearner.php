<?php

declare(strict_types=1);

namespace App\Services\Provisioning;

use App\Contracts\Integrations\MoodleClientContract;
use App\Data\Provisioning\ProviderIdentityData;
use App\Exceptions\Integrations\UnrecoverableProvisioningException;
use App\Models\User;

final readonly class MoodleLearner
{
    public function __construct(private MoodleClientContract $moodle) {}

    /** @return array{0: int, 1: string} */
    public function resolveForGrant(User $user, ?ProviderIdentityData $recorded, bool $allowCreate = true): array
    {
        $expectedUsername = LearnerKey::for($user);
        if ($recorded?->key !== null && $recorded->key !== $expectedUsername) {
            $this->failForDrift();
        }

        if ($recorded?->externalId !== null) {
            $recordedId = filter_var($recorded->externalId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($recordedId === false) {
                throw new UnrecoverableProvisioningException('The recorded Moodle learner ID is invalid.');
            }

            $username = $this->moodle->findUsernameById($recordedId);
            if ($username !== null) {
                if ($username !== $expectedUsername) {
                    $this->failForDrift();
                }

                return [$recordedId, $username];
            }
        }

        if (! $allowCreate) {
            throw new UnrecoverableProvisioningException(__('messages.provisioning.reconciliation_not_supported'));
        }

        // Only an explicit empty ID lookup can lead to re-establishing a recorded learner.
        return $this->moodle->findOrCreateUser($user);
    }

    private function failForDrift(): never
    {
        throw new UnrecoverableProvisioningException(
            __('messages.provisioning.provider_identity_drift', ['provider' => 'moodle']),
            metaData: ['identity_drift' => true],
        );
    }
}
