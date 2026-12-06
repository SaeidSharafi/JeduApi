<?php

declare(strict_types=1);

namespace App\Services\Provisioning\Providers;

use App\Contracts\Integrations\LmsEightClientContract;
use App\Contracts\Provisioning\ProvisioningProvider;
use App\Contracts\Provisioning\ProvisioningReference;
use App\Contracts\Provisioning\ReportsGrantedAccess;
use App\Data\Provisioning\ProviderIdentityData;
use App\Data\Provisioning\References\LmsEightProvisioningReference;
use App\Enums\EnrollmentStatusEnum;
use App\Enums\ProviderKeySourceEnum;
use App\Enums\ProvisioningProviderEnum;
use App\Exceptions\Integrations\RecoverableProvisioningException;
use App\Exceptions\Integrations\ResourceNotProvisionedException;
use App\Exceptions\Integrations\UnrecoverableProvisioningException;
use App\Models\Enrollment;
use App\Models\ProviderIdentity;
use App\Models\User;
use App\Services\Provisioning\AccessWindow;
use App\Services\Provisioning\DerivedProviderIdentity;
use App\Services\Provisioning\ProviderCapabilities;
use App\Services\Provisioning\ProviderGrantSnapshot;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use Throwable;

/**
 * LMS Eight provisioning adapter.
 *
 * The provider identifies a learner by username and names no numeric learner
 * id, so the shop's derived learner key is the identity and the typed reference
 * stores it beside the course id. A grant is idempotent and an update keeps the
 * learner's progress, which is what lets reconciliation re-grant and revocation
 * leave progress intact.
 */
final readonly class LmsEightProvisioningProvider implements ProvisioningProvider, ReportsGrantedAccess
{
    public function __construct(private LmsEightClientContract $lmsEight) {}

    public function provider(): ProvisioningProviderEnum
    {
        return ProvisioningProviderEnum::LMS_EIGHT;
    }

    public function identityProvider(): string
    {
        return 'lms_eight';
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
        return DerivedProviderIdentity::fromLearnerKey($user, $recorded, 'lms_eight');
    }

    public function identityFromReference(Enrollment $enrollment, ProvisioningReference $reference): ProviderIdentityData
    {
        if (! $reference instanceof LmsEightProvisioningReference) {
            throw new InvalidArgumentException('LMS Eight provisioning reference expected.');
        }

        return new ProviderIdentityData(
            key: $reference->lms_username,
            externalId: null,
            source: ProviderKeySourceEnum::DERIVED,
        );
    }

    /**
     * Read-only membership probe for the reconciliation report.
     *
     * The provider's active-course list carries no grant window, so the
     * snapshot can answer "still listed as a student" but never a provider-side
     * window. A `teacher` listing is not student access and is ignored.
     */
    public function inspectGrant(Enrollment $enrollment): ProviderGrantSnapshot
    {
        try {
            $reference = $this->storedReference($enrollment);
            $courses   = $this->lmsEight->listActiveCourses(
                $reference->lms_username,
                $this->requestId($enrollment, 'inspect'),
            );
        } catch (Throwable) {
            return ProviderGrantSnapshot::unreachable();
        }

        $allowsAccess = false;

        foreach ($courses as $course) {
            if (! is_array($course)
                || (string) ($course['id'] ?? '') !== (string) $reference->lms_course_id
            ) {
                continue;
            }

            if (mb_strtolower((string) ($course['role'] ?? '')) === 'teacher') {
                continue;
            }

            $allowsAccess = true;

            break;
        }

        return new ProviderGrantSnapshot(
            reachable: true,
            allowsAccess: $allowsAccess,
        );
    }

    public function provision(
        Enrollment $enrollment,
        AccessWindow $window,
        ?ProviderIdentityData $identity = null,
        ?string $requestId = null,
    ): ProvisioningReference {
        if (! $this->lmsEight->isEnabled()) {
            throw new UnrecoverableProvisioningException('LMS Eight provider is disabled.');
        }

        $this->lmsEight->assertConfigured();
        $courseId = $this->courseId($enrollment);
        $username = $this->username($enrollment, $identity);
        $request  = $requestId ?? $this->requestId($enrollment, 'provision');
        $customer = $enrollment->customer;

        // Never pass email or phone: the provider links an existing platform
        // account when either matches.
        $this->lmsEight->createOrSyncUser(
            $username,
            (string) $customer?->first_name,
            (string) $customer?->last_name,
            $customer?->email,
            $customer?->phone,
            'user-create:'.$enrollment->customer_id.':v1',
            $request,
        );
        $this->lmsEight->grantCourseAccess($username, (string) $courseId, $window, $request);
        $course = $this->resolveCourse($username, $courseId, $request);

        return new LmsEightProvisioningReference(
            lms_username: $username,
            lms_course_id: $course['id'] ?? $courseId,
            course_url: $course['url']   ?? null,
            provisioned_at: Carbon::now()->toISOString(),
        );
    }

    /** @param  array<string, mixed>  $context */
    public function reconcileAccess(Enrollment $enrollment, array $context, AccessWindow $window, ?string $requestId = null): ProvisioningReference
    {
        $this->assertUsable();
        $requested = $context['requested_status'] ?? null;
        $reference = $this->storedReference($enrollment);
        $request   = $requestId ?? $this->requestId($enrollment, 'provision');

        if ($requested === EnrollmentStatusEnum::ACTIVE->value) {
            if ($this->resolveIdentity($enrollment->customer)->key !== $reference->lms_username) {
                throw new UnrecoverableProvisioningException(__('messages.provisioning.provider_identity_drift', ['provider' => 'lms_eight']));
            }

            $this->lmsEight->grantCourseAccess(
                $reference->lms_username,
                (string) $reference->lms_course_id,
                $window,
                $request,
            );

            return new LmsEightProvisioningReference(
                lms_username: $reference->lms_username,
                lms_course_id: $reference->lms_course_id,
                course_url: $reference->course_url,
                provisioned_at: $reference->provisioned_at,
            );
        }

        if (($context['repair_only'] ?? false) !== true && in_array($requested, [
            EnrollmentStatusEnum::SUSPENDED->value,
            EnrollmentStatusEnum::EXPIRED->value,
            EnrollmentStatusEnum::CANCELLED->value,
        ], true)
        ) {
            $this->lmsEight->revokeCourseAccess(
                $reference->lms_username,
                (string) $reference->lms_course_id,
                $request,
            );

            return $reference;
        }

        throw new UnrecoverableProvisioningException(
            __('messages.provisioning.reconciliation_not_supported')
        );
    }

    public function revoke(Enrollment $enrollment, ?string $requestId = null): array
    {
        $this->assertUsable();
        $reference = $this->storedReference($enrollment);
        $request   = $requestId ?? $this->requestId($enrollment, 'revoke');

        $this->lmsEight->revokeCourseAccess(
            $reference->lms_username,
            (string) $reference->lms_course_id,
            $request,
        );

        return [
            'lms_username'  => $reference->lms_username,
            'lms_course_id' => $reference->lms_course_id,
            'revoked_at'    => Carbon::now()->toISOString(),
        ];
    }

    private function assertUsable(): void
    {
        if (! $this->lmsEight->isEnabled()) {
            throw new UnrecoverableProvisioningException('LMS Eight provider is disabled.');
        }

        $this->lmsEight->assertConfigured();
    }

    private function courseId(Enrollment $enrollment): int|string
    {
        $courseId = data_get($enrollment->productDeliveryOption?->details_json, 'lms_course_id');

        if (is_int($courseId) && $courseId > 0) {
            return $courseId;
        }

        if (is_string($courseId) && mb_trim($courseId) !== '') {
            $courseId = mb_trim($courseId);

            return ctype_digit($courseId) && (int) $courseId > 0 ? (int) $courseId : $courseId;
        }

        throw new UnrecoverableProvisioningException(
            __('messages.provisioning.lms_eight_course_id_missing')
        );
    }

    private function username(Enrollment $enrollment, ?ProviderIdentityData $identity): string
    {
        $username = $identity?->key;

        if ($username === null || $username === '') {
            $username = $this->resolveIdentity($enrollment->customer)->key;
        }

        if ($username === null || $username === '') {
            throw new UnrecoverableProvisioningException(__('messages.provisioning.learner_key_missing'));
        }

        return $username;
    }

    /** @return array{id: int|string, url: ?string}|null */
    private function resolveCourse(string $username, int|string $courseId, string $requestId): ?array
    {
        try {
            $courses = $this->lmsEight->listActiveCourses($username, $requestId);
        } catch (RecoverableProvisioningException|UnrecoverableProvisioningException|ResourceNotProvisionedException) {
            // The grant has already been acknowledged. Optional link discovery must not
            // prevent the job from persisting the identifiers needed for revocation.
            return null;
        }

        foreach ($courses as $course) {
            $id   = $course['id']   ?? null;
            $slug = $course['slug'] ?? null;

            if ((string) $id !== (string) $courseId && (string) $slug !== (string) $courseId) {
                continue;
            }

            $resolvedId = is_string($id) && ctype_digit($id) && (int) $id > 0 ? (int) $id : $id;
            $url        = $course['url'] ?? null;

            return [
                'id'  => is_int($resolvedId) || (is_string($resolvedId) && $resolvedId !== '') ? $resolvedId : $courseId,
                'url' => is_string($url) && $url !== '' ? $url : null,
            ];
        }

        return null;
    }

    private function storedReference(Enrollment $enrollment): LmsEightProvisioningReference
    {
        return LmsEightProvisioningReference::fromEnrollment($enrollment)
            ?? throw new UnrecoverableProvisioningException(
                __('messages.provisioning.provider_reference_missing', ['provider' => $this->provider()->value])
            );
    }

    private function requestId(Enrollment $enrollment, string $operation): string
    {
        return 'enrollment:'.$enrollment->uuid.':'.$operation;
    }
}
