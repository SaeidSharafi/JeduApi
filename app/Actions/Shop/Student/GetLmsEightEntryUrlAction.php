<?php

declare(strict_types=1);

namespace App\Actions\Shop\Student;

use App\Contracts\Integrations\LmsEightClientContract;
use App\Data\Provisioning\References\LmsEightProvisioningReference;
use App\Data\Shop\Student\CourseEntryUrlData;
use App\Enums\Product\DeliveryMethodEnum;
use App\Enums\ProvisioningOutcomeStatusEnum;
use App\Enums\ProvisioningProviderEnum;
use App\Exceptions\Integrations\UnrecoverableProvisioningException;
use App\Models\Enrollment;
use App\Services\Enrollment\EnrollmentAccessState;
use App\Services\Integrations\LmsEightHostPolicy;
use Carbon\CarbonImmutable;
use Throwable;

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
        private GetConfirmedCourseAccessAction $confirmedAccess,
    ) {}

    public function handle(Enrollment $enrollment): CourseEntryUrlData
    {
        if ($enrollment->productDeliveryOption?->delivery_method !== DeliveryMethodEnum::LMS_EIGHT) {
            throw new UnrecoverableProvisioningException(__('messages.enrollments.not_lms_eight'));
        }

        // The entry ticket is real access: refuse an ended, future or missing
        // window before the provider is asked for one.
        $this->accessState->assertCanEnter($enrollment);

        $provider  = ProvisioningProviderEnum::LMS_EIGHT;
        $reference = LmsEightProvisioningReference::fromEnrollment($enrollment);
        if ($reference === null
            || data_get($enrollment->provisioning_data, 'providers.lms_eight.status') !== ProvisioningOutcomeStatusEnum::SUCCESS->value
            || ! $this->confirmedAccess->allowsEntry($enrollment, $provider, $this->confirmedAccess->handle($enrollment, $provider))
        ) {
            throw new UnrecoverableProvisioningException(__('messages.enrollments.provisioning_incomplete'));
        }

        $requestId = 'enrollment:'.$enrollment->uuid.':entry';
        $redirect  = $this->redirectPath($reference->course_url);

        // A destination is optional: the provider accepts a bare ticket and
        // falls back to its own panel. Never let a missing (or rate-limited)
        // course lookup turn a real grant into a dead end.
        if ($redirect === null) {
            try {
                foreach ($this->lmsEight->listActiveCourses($reference->lms_username, $requestId) as $course) {
                    if (
                        ((string) ($course['id'] ?? '')         === (string) $reference->lms_course_id
                            || (string) ($course['slug'] ?? '') === (string) $reference->lms_course_id)
                        && ($course['role'] ?? null) !== 'teacher'
                        && is_string($course['url'] ?? null)
                    ) {
                        $redirect = $this->redirectPath($course['url']);
                        if ($redirect !== null) {
                            break;
                        }
                    }
                }
            } catch (Throwable) {
                // The destination is best-effort; a ticket without one is still entry.
            }
        }

        $loginUrl = $this->lmsEight->createLoginUrl(
            $reference->lms_username,
            $redirect,
            $requestId,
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
     * The provider accepts an absolute URL on its learning host or a safe
     * relative path. A stored course URL on any other host — the retired LMS
     * host included — is never forwarded as a redirect target.
     */
    private function redirectPath(?string $courseUrl): ?string
    {
        if ($courseUrl === null || ! LmsEightHostPolicy::allowsLearningLink($courseUrl)) {
            return null;
        }

        $path = parse_url($courseUrl, PHP_URL_PATH);
        if (! is_string($path) || ! str_starts_with($path, '/') || str_starts_with($path, '//')) {
            return null;
        }

        $query = parse_url($courseUrl, PHP_URL_QUERY);

        return is_string($query) && $query !== '' ? $path.'?'.$query : $path;
    }
}
