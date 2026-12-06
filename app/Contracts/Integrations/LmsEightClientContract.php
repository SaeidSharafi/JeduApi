<?php

declare(strict_types=1);

namespace App\Contracts\Integrations;

use App\Data\Integrations\LmsEightLoginUrlData;
use App\Services\Provisioning\AccessWindow;

/**
 * The LMS Eight shop API boundary.
 *
 * The provider identifies a learner by `username` only, enforces a per-key rate
 * limit and requires the configured request `Origin` on every call. The service
 * behind this contract owns those transport rules; callers pass the stable
 * request id they want recorded upstream.
 */
interface LmsEightClientContract
{
    public function isEnabled(): bool;

    public function assertConfigured(): void;

    public function isReady(): bool;

    public function health(): bool;

    /**
     * Create the learner or sync the optional name fields of an existing one.
     *
     * Only the username and the two name fields are ever sent: passing an email
     * or a phone lets the provider link the shop learner to an unrelated
     * platform account.
     */
    public function createOrSyncUser(
        string $username,
        string $firstName,
        string $lastName,
        ?string $email,
        ?string $phone,
        string $idempotencyKey,
        string $requestId,
    ): void;

    /**
     * Grant (or re-grant) the resolved window for one course.
     */
    public function grantCourseAccess(
        string $username,
        string $courseId,
        AccessWindow $window,
        string $requestId,
    ): void;

    /**
     * Revoke course access while the provider keeps the learner's progress.
     */
    public function revokeCourseAccess(string $username, string $courseId, string $requestId): void;

    /**
     * The courses the learner can currently enter.
     *
     * @return list<array{id: string, slug: ?string, title: ?string, role: ?string, url: ?string}>
     */
    public function listActiveCourses(string $username, string $requestId): array;

    /**
     * The modules of one course for a learner inside an active window.
     *
     * @return list<array{id: string, type: string, title: string, section_id: ?string, section_title: ?string, url: ?string}>
     */
    public function listCourseModules(string $courseId, string $username, ?string $type, string $requestId): array;

    /**
     * The learner's progress and per-module state for one course.
     *
     * @return array{progress_percent: float, completed: bool, grade_percent: ?float, modules: list<array{id: string, type: string, status: string, progress_percent: ?float, grade_percent: ?float}>}
     */
    public function getCourseProgress(string $username, string $courseId, string $requestId): array;

    /**
     * Mint a single-use, short-lived SSO entry URL.
     *
     * The URL is a bearer credential: it is returned to the caller once and is
     * never logged or persisted.
     */
    public function createLoginUrl(string $username, ?string $redirectUrl, string $requestId): LmsEightLoginUrlData;
}
