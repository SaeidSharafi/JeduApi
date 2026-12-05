<?php

declare(strict_types=1);

namespace App\Services\Provisioning\Providers;

use App\Contracts\Integrations\MoodleClientContract;
use App\Contracts\Provisioning\ProvisioningProvider;
use App\Contracts\Provisioning\ProvisioningReference;
use App\Data\Provisioning\ProviderIdentityData;
use App\Data\Provisioning\References\MoodleProvisioningReference;
use App\Enums\EnrollmentStatusEnum;
use App\Enums\ProviderKeySourceEnum;
use App\Enums\ProvisioningProviderEnum;
use App\Exceptions\Integrations\UnrecoverableProvisioningException;
use App\Models\Enrollment;
use App\Models\ProviderIdentity;
use App\Models\User;
use App\Services\Provisioning\AccessWindow;
use App\Services\Provisioning\DerivedProviderIdentity;
use App\Services\Provisioning\LearnerKey;
use App\Services\Provisioning\ProviderCapabilities;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

final readonly class MoodleProvisioningProvider implements ProvisioningProvider
{
    public function __construct(private MoodleClientContract $moodle) {}

    public function provider(): ProvisioningProviderEnum
    {
        return ProvisioningProviderEnum::MOODLE;
    }

    public function identityProvider(): string
    {
        return 'moodle';
    }

    public function capabilities(): ProviderCapabilities
    {
        return new ProviderCapabilities(
            window: true,
            revocation: true,
            reconciliation: true,
            idempotentGrant: true,
        );
    }

    public function profileRequirements(): array
    {
        return ['civil_id', 'civil_id_type'];
    }

    public function resolveIdentity(User $user, ?ProviderIdentity $recorded = null): ProviderIdentityData
    {
        return DerivedProviderIdentity::fromLearnerKey($user, $recorded, 'moodle');
    }

    public function identityFromReference(Enrollment $enrollment, ProvisioningReference $reference): ProviderIdentityData
    {
        if (! $reference instanceof MoodleProvisioningReference) {
            throw new InvalidArgumentException('Moodle provisioning reference expected.');
        }

        return new ProviderIdentityData(
            key: $reference->moodle_username,
            externalId: (string) $reference->moodle_user_id,
            source: ProviderKeySourceEnum::DERIVED,
        );
    }

    public function provision(
        Enrollment $enrollment,
        AccessWindow $window,
        ?ProviderIdentityData $identity = null,
    ): ProvisioningReference {
        if (! $this->moodle->isEnabled()) {
            throw new UnrecoverableProvisioningException('Moodle provider is disabled.');
        }

        $this->moodle->assertConfigured();
        $details  = $enrollment->productDeliveryOption?->details_json ?? [];
        $courseId = data_get($details, 'moodle_course_id');
        if (! is_numeric($courseId)) {
            throw new UnrecoverableProvisioningException(
                __('messages.provisioning.moodle_course_id_missing')
            );
        }
        $courseId = (int) $courseId;
        $customer = $enrollment->customer;

        $recordedKey        = $identity?->key;
        $recordedExternalId = is_numeric($identity?->externalId) ? (int) $identity->externalId : null;
        $username           = $recordedKey ?? LearnerKey::for($customer);
        $userId             = $recordedExternalId;
        if ($userId === null) {
            [$userId, $username] = $this->moodle->findOrCreateUser($customer);
        }

        $courseInfo = $this->moodle->getCourse($courseId);

        try {
            $this->enroll($userId, $courseId, $window);
        } catch (UnrecoverableProvisioningException $exception) {
            if ($recordedExternalId === null) {
                throw $exception;
            }
            // The provider no longer knows the learner id we recorded, so the
            // account was removed there: re-create it once and use the new id.
            [$userId, $username] = $this->moodle->findOrCreateUser($customer);
            $this->enroll($userId, $courseId, $window);
        }

        return new MoodleProvisioningReference(
            moodle_user_id: $userId,
            moodle_username: $username,
            moodle_course_id: $courseId,
            course_url: $courseInfo->course_url,
            login_path: $this->moodle->getLoginPath(),
            provisioned_at: Carbon::now()->toISOString(),
        );
    }

    /** @param  array<string, mixed>  $context */
    public function reconcileAccess(Enrollment $enrollment, array $context, AccessWindow $window): ProvisioningReference
    {
        $requestedStatus = $context['requested_status'] ?? null;

        if ($requestedStatus === EnrollmentStatusEnum::ACTIVE->value) {
            $reference = $this->storedReference($enrollment);
            $this->moodle->enrollUser(
                $reference->moodle_user_id,
                $reference->moodle_course_id,
                $window->startTimestamp(),
                $window->endTimestamp(),
                $this->moodle->getDefaultRoleId(),
            );

            return $reference;
        }

        if (! in_array($requestedStatus, [
            EnrollmentStatusEnum::SUSPENDED->value,
            EnrollmentStatusEnum::EXPIRED->value,
            EnrollmentStatusEnum::CANCELLED->value,
        ], true)
        ) {
            throw new UnrecoverableProvisioningException('Moodle access reconciliation requires manual action.');
        }

        $ids = $this->storedIds($enrollment);
        $this->moodle->unenrollUser($ids['user_id'], $ids['course_id']);

        return $this->storedReference($enrollment);
    }

    public function revoke(Enrollment $enrollment): array
    {
        if (! $this->moodle->isEnabled()) {
            throw new UnrecoverableProvisioningException('Moodle provider is disabled.');
        }

        $this->moodle->assertConfigured();
        $ids = $this->storedIds($enrollment);
        $this->moodle->unenrollUser($ids['user_id'], $ids['course_id']);

        return [
            'moodle_user_id'   => $ids['user_id'],
            'moodle_course_id' => $ids['course_id'],
            'revoked_at'       => Carbon::now()->toISOString(),
        ];
    }

    private function enroll(int $userId, int $courseId, AccessWindow $window): void
    {
        $this->moodle->enrollUser(
            $userId,
            $courseId,
            $window->startTimestamp(),
            $window->endTimestamp(),
            $this->moodle->getDefaultRoleId(),
        );
    }

    private function storedReference(Enrollment $enrollment): MoodleProvisioningReference
    {
        $references = data_get($enrollment->provisioning_data, 'providers.moodle.data', []);

        try {
            return MoodleProvisioningReference::fromArray(is_array($references) ? $references : []);
        } catch (InvalidArgumentException) {
            throw new UnrecoverableProvisioningException('Moodle enrollment references are missing.');
        }
    }

    /**
     * Revocation only needs the two remote identifiers, and its result is a
     * revocation reference array rather than a provisioning reference.
     *
     * @return array{user_id: int, course_id: int}
     */
    private function storedIds(Enrollment $enrollment): array
    {
        $references = data_get($enrollment->provisioning_data, 'providers.moodle.data', []);
        $userId     = data_get($references, 'moodle_user_id');
        $courseId   = data_get($references, 'moodle_course_id');
        if (! is_numeric($userId) || ! is_numeric($courseId)) {
            throw new UnrecoverableProvisioningException('Moodle enrollment references are missing.');
        }

        return ['user_id' => (int) $userId, 'course_id' => (int) $courseId];
    }
}
