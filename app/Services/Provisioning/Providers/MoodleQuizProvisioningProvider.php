<?php

declare(strict_types=1);

namespace App\Services\Provisioning\Providers;

use App\Contracts\Integrations\MoodleClientContract;
use App\Contracts\Provisioning\ProvisioningProvider;
use App\Contracts\Provisioning\ProvisioningReference;
use App\Data\Provisioning\ProviderIdentityData;
use App\Data\Provisioning\References\MoodleQuizProvisioningReference;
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

final readonly class MoodleQuizProvisioningProvider implements ProvisioningProvider
{
    public function __construct(private MoodleClientContract $moodle) {}

    public function provider(): ProvisioningProviderEnum
    {
        return ProvisioningProviderEnum::MOODLE_QUIZ;
    }

    public function identityProvider(): string
    {
        // A quiz grant is another course enrolment on the same Moodle learner.
        return 'moodle';
    }

    public function capabilities(): ProviderCapabilities
    {
        // Quizzes are granted as a plain Moodle course enrolment with no access
        // window, and the quiz grant is moved only by re-provisioning.
        return new ProviderCapabilities(
            window: false,
            revocation: true,
            reconciliation: false,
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
        if (! $reference instanceof MoodleQuizProvisioningReference) {
            throw new InvalidArgumentException('Moodle quiz provisioning reference expected.');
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
        $enrollment = $enrollment->fresh(['customer', 'productDeliveryOption']);
        if (! $enrollment || ! $this->isApplicable($enrollment)) {
            throw new UnrecoverableProvisioningException('Moodle Quiz provider is not applicable to this enrollment.');
        }
        $courseId = data_get($enrollment->productDeliveryOption?->details_json, 'moodle_quiz_course_id');
        if (! is_numeric($courseId)) {
            throw new UnrecoverableProvisioningException(__('messages.provisioning.moodle_quiz_course_id_missing'));
        }
        $courseId = (int) $courseId;
        $customer = $enrollment->customer;

        $recordedKey        = $identity?->key;
        $recordedExternalId = is_numeric($identity?->externalId) ? (int) $identity->externalId : null;
        $username           = $recordedKey ?? LearnerKey::for($customer);
        $moodleUserId       = $recordedExternalId;
        if ($moodleUserId === null) {
            [$moodleUserId, $username] = $this->moodle->findOrCreateUser($customer);
        }

        try {
            $this->moodle->enrollUser($moodleUserId, $courseId, null, null, $this->moodle->getDefaultRoleId());
        } catch (UnrecoverableProvisioningException $exception) {
            if ($recordedExternalId === null) {
                throw $exception;
            }
            // The provider no longer knows the learner id we recorded, so the
            // account was removed there: re-create it once and use the new id.
            [$moodleUserId, $username] = $this->moodle->findOrCreateUser($customer);
            $this->moodle->enrollUser($moodleUserId, $courseId, null, null, $this->moodle->getDefaultRoleId());
        }

        return new MoodleQuizProvisioningReference(
            moodle_user_id: $moodleUserId,
            moodle_username: $username,
            moodle_course_id: $courseId,
        );
    }

    /** @param  array<string, mixed>  $context */
    public function reconcileAccess(Enrollment $enrollment, array $context, AccessWindow $window): ProvisioningReference
    {
        throw new UnrecoverableProvisioningException(
            __('messages.provisioning.reconciliation_not_supported')
        );
    }

    public function revoke(Enrollment $enrollment): array
    {
        if (! $this->moodle->isEnabled()) {
            throw new UnrecoverableProvisioningException('Moodle provider is disabled.');
        }

        $this->moodle->assertConfigured();
        $references = data_get($enrollment->provisioning_data, 'providers.moodle_quiz.data', []);
        $userId     = data_get($references, 'moodle_user_id');
        $courseId   = data_get($references, 'moodle_course_id');
        if (! is_numeric($userId) || ! is_numeric($courseId)) {
            throw new UnrecoverableProvisioningException('Moodle enrollment references are missing.');
        }

        $this->moodle->unenrollUser((int) $userId, (int) $courseId);

        return [
            'moodle_user_id'   => (int) $userId,
            'moodle_course_id' => (int) $courseId,
            'revoked_at'       => Carbon::now()->toISOString(),
        ];
    }

    private function isApplicable(Enrollment $enrollment): bool
    {
        return collect($enrollment->provisioning_plan['providers'] ?? [])->contains(
            fn (array $provider): bool => ($provider['provider'] ?? null) === $this->provider()->value
                && ($provider['applicable'] ?? false)                     === true,
        );
    }
}
