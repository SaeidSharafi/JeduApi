<?php

declare(strict_types=1);

namespace App\Actions\Shop\Student;

use App\Contracts\Integrations\LmsEightClientContract;
use App\Data\Shop\Student\LmsEightSsoUrlData;
use App\Exceptions\Integrations\UnrecoverableProvisioningException;
use App\Models\User;
use App\Services\Provisioning\LearnerKey;
use Carbon\CarbonImmutable;

/**
 * Mint a course-less LMS Eight login URL for the authenticated learner.
 *
 * The provider accepts a username-only SSO request and opens its own panel, so
 * this endpoint does not require an enrollment, a course reference or a grant.
 */
final readonly class CreateLmsEightSsoUrlAction
{
    public function __construct(private LmsEightClientContract $lmsEight) {}

    public function handle(User $user): LmsEightSsoUrlData
    {
        if (! $this->lmsEight->isReady()) {
            throw new UnrecoverableProvisioningException(
                __('messages.enrollments.lms_eight_not_ready')
            );
        }

        $username  = LearnerKey::for($user);
        $requestId = 'user:'.$user->uuid.':sso';

        // SSO auto-creates a missing provider user, but with a username only.
        // Sync the safe profile fields first so the provider panel never opens
        // with blank names; email and phone are deliberately never sent.
        $this->lmsEight->createOrSyncUser(
            $username,
            (string) $user->first_name,
            (string) $user->last_name,
            $user->email,
            $user->phone,
            'user-create:'.$user->id.':v1',
            $requestId,
        );

        $loginUrl = $this->lmsEight->createLoginUrl(
            $username,
            null,
            $requestId,
        );

        return new LmsEightSsoUrlData(
            url: $loginUrl->url,
            expires_at: verta(
                CarbonImmutable::parse($loginUrl->expires_at)
                    ->setTimezone((string) config('app.timezone'))
                    ->toDateTime()
            ),
        );
    }
}
