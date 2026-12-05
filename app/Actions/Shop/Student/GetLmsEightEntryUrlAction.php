<?php

declare(strict_types=1);

namespace App\Actions\Shop\Student;

use App\Contracts\Integrations\LmsEightClientContract;
use App\Data\Provisioning\References\LmsEightProvisioningReference;
use App\Data\Shop\Student\CourseEntryUrlData;
use App\Enums\Product\DeliveryMethodEnum;
use App\Exceptions\Integrations\UnrecoverableProvisioningException;
use App\Models\Enrollment;
use App\Services\Enrollment\EnrollmentAccessState;
use App\Services\Integrations\LmsEightHostPolicy;
use Carbon\CarbonImmutable;

/**
 * Mints the one-time LMS Eight entry URL for a provisioned enrollment.
 *
 * The URL is a bearer credential: it leaves the backend for the browser and is
 * never persisted, cached, logged or fetched here. Every call asks the provider
 * for a new ticket, so a consumed or expired URL is never handed out twice.
 */
final readonly class GetLmsEightEntryUrlAction
{
    public function __construct(
        private LmsEightClientContract $lmsEight,
        private EnrollmentAccessState $accessState,
    ) {}

    public function handle(Enrollment $enrollment): CourseEntryUrlData
    {
        if ($enrollment->productDeliveryOption?->delivery_method !== DeliveryMethodEnum::LMS_EIGHT) {
            throw new UnrecoverableProvisioningException(__('messages.enrollments.not_lms_eight'));
        }

        // The entry ticket is real access: refuse an ended, future or missing
        // window before the provider is asked for one.
        $this->accessState->assertCanEnter($enrollment);

        $reference = $this->storedReference($enrollment);

        $loginUrl = $this->lmsEight->createLoginUrl(
            $reference->lms_username,
            $this->redirectPath($reference->course_url),
            'enrollment:'.$enrollment->uuid.':entry',
        );

        return new CourseEntryUrlData(
            url: $loginUrl->url,
            expires_at: verta(
                CarbonImmutable::parse($loginUrl->expires_at)
                    ->setTimezone((string) config('app.timezone'))
                    ->toDateTime()
            ),
        );
    }

    /**
     * The stored grant reference, or an incomplete-provisioning failure.
     *
     * A reference that cannot be rebuilt has lost the learner username or the
     * course reference, so no entry ticket can be addressed to it.
     */
    private function storedReference(Enrollment $enrollment): LmsEightProvisioningReference
    {
        return LmsEightProvisioningReference::fromEnrollment($enrollment)
            ?? throw new UnrecoverableProvisioningException(__('messages.enrollments.provisioning_incomplete'));
    }

    /**
     * The provider accepts an absolute URL on its learning host or a safe
     * relative path. A stored course URL on any other host — the retired LMS
     * host included — is never forwarded as a redirect target.
     */
    private function redirectPath(?string $courseUrl): ?string
    {
        if ($courseUrl === null || $courseUrl === '') {
            return null;
        }

        $host = parse_url($courseUrl, PHP_URL_HOST);
        if (! LmsEightHostPolicy::isLearningHost(is_string($host) ? $host : null)) {
            return null;
        }

        $path = parse_url($courseUrl, PHP_URL_PATH);
        if (! is_string($path) || ! str_starts_with($path, '/') || str_starts_with($path, '//')) {
            return null;
        }

        return $path;
    }
}
