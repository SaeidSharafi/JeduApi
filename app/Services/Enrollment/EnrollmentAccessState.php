<?php

declare(strict_types=1);

namespace App\Services\Enrollment;

use App\Enums\EnrollmentStatusEnum;
use App\Exceptions\EnrollmentAccessDeniedException;
use App\Exceptions\Integrations\UnrecoverableProvisioningException;
use App\Models\Enrollment;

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
        return $this->decision($enrollment)->status;
    }

    /**
     * Whether the enrollment can hand out access right now.
     */
    public function hasEffectiveAccess(Enrollment $enrollment): bool
    {
        return $this->decision($enrollment)->enterable;
    }

    /**
     * Refuse access before an entry surface hands it out.
     *
     * The reason is carried by a small domain exception so controllers can map
     * stored states (suspended/cancelled/awaiting payment) to their own message
     * instead of reporting every refusal as an expiry. An impossible window
     * stays a provider-level validation failure, as adapters already report it.
     */
    public function assertCanEnter(Enrollment $enrollment): void
    {
        $decision = $this->decision($enrollment);

        if ($decision->enterable) {
            return;
        }

        if ($decision->invalidWindow) {
            throw new UnrecoverableProvisioningException(__('messages.provisioning.invalid_access_window'));
        }

        throw new EnrollmentAccessDeniedException(
            __($decision->denialMessageKey ?? 'messages.enrollments.access_expired')
        );
    }

    /**
     * One predicate for every reader: resolve the window once, derive the
     * status, and decide enterability from the same facts.
     *
     * An impossible window never breaks a reader (panel/sweep stay alive); it is
     * flagged so entry surfaces can still surface the provider-level failure.
     */
    public function decision(Enrollment $enrollment): EnrollmentAccessDecision
    {
        $stored = $enrollment->enrollment_status;

        if (in_array($stored, [
            EnrollmentStatusEnum::AWAITING_PAYMENT,
            EnrollmentStatusEnum::CANCELLED,
            EnrollmentStatusEnum::SUSPENDED,
        ], true)) {
            return new EnrollmentAccessDecision(
                status: $stored,
                enterable: false,
                denialMessageKey: match ($stored) {
                    EnrollmentStatusEnum::AWAITING_PAYMENT => 'messages.enrollments.access_payment_pending',
                    EnrollmentStatusEnum::CANCELLED        => 'messages.enrollments.access_cancelled',
                    EnrollmentStatusEnum::SUSPENDED        => 'messages.enrollments.access_suspended',
                },
            );
        }

        try {
            $window = $this->windows->for($enrollment);
        } catch (UnrecoverableProvisioningException) {
            return new EnrollmentAccessDecision(
                status: EnrollmentStatusEnum::EXPIRED,
                enterable: false,
                invalidWindow: true,
            );
        }

        if ($window->start === null) {
            return new EnrollmentAccessDecision(
                status: EnrollmentStatusEnum::EXPIRED,
                enterable: false,
                denialMessageKey: 'messages.enrollments.access_window_missing',
            );
        }

        // A revoked enrollment keeps its terminal state even if a window was
        // left behind; it must not be re-opened by a date edit.
        if ($enrollment->revocation_status !== null) {
            return new EnrollmentAccessDecision(
                status: EnrollmentStatusEnum::EXPIRED,
                enterable: false,
                denialMessageKey: 'messages.enrollments.access_expired',
            );
        }

        // A window whose end has passed is never enterable. An unlimited window
        // (a start, no end) never expires.
        if ($window->end !== null && $window->end->isPast()) {
            return new EnrollmentAccessDecision(
                status: EnrollmentStatusEnum::EXPIRED,
                enterable: false,
                denialMessageKey: 'messages.enrollments.access_expired',
            );
        }

        // Stored expired with a window that now covers the future is an
        // extension: the derived read re-opens it before the sweep runs.
        if ($window->start->isFuture()) {
            return new EnrollmentAccessDecision(
                status: EnrollmentStatusEnum::ACTIVE,
                enterable: false,
                denialMessageKey: 'messages.enrollments.access_not_started',
            );
        }

        return new EnrollmentAccessDecision(
            status: EnrollmentStatusEnum::ACTIVE,
            enterable: true,
        );
    }
}
