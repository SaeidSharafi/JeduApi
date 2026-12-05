<?php

declare(strict_types=1);

namespace App\Services\Enrollment;

use App\Enums\EnrollmentStatusEnum;
use App\Exceptions\Integrations\UnrecoverableProvisioningException;
use App\Models\Enrollment;
use App\Services\Provisioning\AccessWindow;

/**
 * The single read-only derivation of an enrollment's effective access.
 *
 * Status and readiness are never stored side by side with the window: the
 * panel, the entry guards and the expiry sweep all ask this service, so they
 * cannot disagree about whether an enrollment is enterable. A stored status is
 * still authoritative for the states that are not time-based (awaiting payment,
 * suspended, cancelled) and for terminal revocations.
 */
final readonly class EnrollmentAccessState
{
    public function __construct(private AccessWindowResolver $windows) {}

    public function status(Enrollment $enrollment): EnrollmentStatusEnum
    {
        return $this->deriveStatus($enrollment, $this->resolveWindow($enrollment));
    }

    /**
     * Whether the enrollment can hand out access right now.
     */
    public function hasEffectiveAccess(Enrollment $enrollment): bool
    {
        $window = $this->resolveWindow($enrollment);

        if ($window === null
            || $this->deriveStatus($enrollment, $window) !== EnrollmentStatusEnum::ACTIVE
        ) {
            return false;
        }

        return $window->start !== null
            && ! $window->start->isFuture()
            && ($window->end === null || ! $window->end->isPast());
    }

    /**
     * Refuse access before an entry surface hands it out.
     *
     * The reason is always expressed with the enrollment access window messages
     * the API already returns, so callers translate one exception shape.
     */
    public function assertCanEnter(Enrollment $enrollment): void
    {
        if ($this->hasEffectiveAccess($enrollment)) {
            return;
        }

        $window = $this->windows->for($enrollment);

        if ($window->start === null) {
            throw new UnrecoverableProvisioningException(__('messages.enrollments.access_window_missing'));
        }

        if ($window->start->isFuture()) {
            throw new UnrecoverableProvisioningException(__('messages.enrollments.access_not_started'));
        }

        throw new UnrecoverableProvisioningException(__('messages.enrollments.access_expired'));
    }

    /**
     * A staff-set window that ends before it starts is not enterable, but it
     * must not break the panel or the sweep: readers see no effective access
     * and the entry guard still surfaces the invalid-window failure.
     */
    private function resolveWindow(Enrollment $enrollment): ?AccessWindow
    {
        try {
            return $this->windows->for($enrollment);
        } catch (UnrecoverableProvisioningException) {
            return null;
        }
    }

    private function deriveStatus(Enrollment $enrollment, ?AccessWindow $window): EnrollmentStatusEnum
    {
        $stored = $enrollment->enrollment_status;

        if (in_array($stored, [
            EnrollmentStatusEnum::AWAITING_PAYMENT,
            EnrollmentStatusEnum::CANCELLED,
            EnrollmentStatusEnum::SUSPENDED,
        ], true)) {
            return $stored;
        }

        // A window without a start, or one whose end has passed, is never
        // enterable. An unlimited window (a start, no end) never expires.
        if ($window           === null
            || $window->start === null
            || ($window->end !== null && $window->end->isPast())
        ) {
            return EnrollmentStatusEnum::EXPIRED;
        }

        // A revoked enrollment keeps its terminal status even if a window was
        // left behind; it must not be re-opened by a date edit.
        if ($enrollment->revocation_status !== null) {
            return EnrollmentStatusEnum::EXPIRED;
        }

        // Stored expired with a window that now covers the future is an
        // extension: the derived read re-opens it before the sweep runs.
        return EnrollmentStatusEnum::ACTIVE;
    }
}
