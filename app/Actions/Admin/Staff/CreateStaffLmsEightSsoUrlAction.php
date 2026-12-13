<?php

declare(strict_types=1);

namespace App\Actions\Admin\Staff;

use App\Contracts\Integrations\LmsEightClientContract;
use App\Data\Shop\Student\LmsEightSsoUrlData;
use App\Exceptions\Integrations\UnrecoverableProvisioningException;
use App\Models\Staff;
use Carbon\CarbonImmutable;

/**
 * Mint a course-less LMS Eight login URL for the authenticated staff member.
 *
 * LMS Eight addresses accounts by username only. Staff have no civil ID, so the
 * learner key cannot be derived; the staff email is used instead, mirroring the
 * admin Moodle SSO. The provider account is never created or updated here: an
 * Eight administrator account must already exist upstream with that username.
 */
final readonly class CreateStaffLmsEightSsoUrlAction
{
    public function __construct(private LmsEightClientContract $lmsEight) {}

    public function handle(Staff $staff): LmsEightSsoUrlData
    {
        if (! $this->lmsEight->isReady()) {
            throw new UnrecoverableProvisioningException(
                __('messages.enrollments.lms_eight_not_ready')
            );
        }

        $username = (string) $staff->email;

        if ($username === '') {
            throw new UnrecoverableProvisioningException(
                __('messages.enrollments.lms_eight_staff_email_missing')
            );
        }

        $requestId = 'staff:'.$staff->id.':sso';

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
