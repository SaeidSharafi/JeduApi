<?php

declare(strict_types=1);

namespace App\Services\Fakes;

use App\Contracts\Integrations\LmsEightClientContract;
use App\Data\Integrations\LmsEightLoginUrlData;
use App\Services\Provisioning\AccessWindow;
use Illuminate\Support\Str;

/**
 * The deterministic LMS Eight client used by the E2E environment.
 *
 * It keeps the granted courses in memory so provisioning, revocation and the
 * panel read paths behave like the real provider within one E2E run, without
 * ever reaching the network.
 *
 * @codeCoverageIgnore
 */
final class FakeLmsEightService implements LmsEightClientContract
{
    /**
     * @var array<string, array<string, array<string, mixed>>>
     */
    private array $grants = [];

    public function isEnabled(): bool
    {
        return true;
    }

    public function assertConfigured(): void {}

    public function isReady(): bool
    {
        return true;
    }

    public function health(): bool
    {
        return true;
    }

    public function createOrSyncUser(
        string $username,
        string $firstName,
        string $lastName,
        string $idempotencyKey,
        string $requestId,
    ): void {}

    public function grantCourseAccess(
        string $username,
        string $courseId,
        AccessWindow $window,
        string $requestId,
    ): void {
        $this->grants[$username][$courseId] = [
            'id'    => (string) $courseId,
            'slug'  => 'course-'.$courseId,
            'title' => 'LMS Eight course '.$courseId,
            'role'  => 'student',
            'url'   => 'https://window.eight.ir/learn/'.$courseId,
        ];
    }

    public function revokeCourseAccess(string $username, string $courseId, string $requestId): void
    {
        unset($this->grants[$username][$courseId]);
    }

    public function listActiveCourses(string $username, string $requestId): array
    {
        return array_values($this->grants[$username] ?? []);
    }

    public function listCourseModules(string $courseId, string $username, ?string $type, string $requestId): array
    {
        $modules = [
            [
                'id'            => 'lesson_1',
                'type'          => 'lesson',
                'title'         => 'Lesson 1',
                'section_id'    => '1',
                'section_title' => 'Introduction',
                'url'           => 'https://window.eight.ir/learn/'.$courseId.'/lesson_1',
            ],
            [
                'id'            => 'quiz_1',
                'type'          => 'quiz',
                'title'         => 'Quiz 1',
                'section_id'    => '1',
                'section_title' => 'Introduction',
                'url'           => 'https://window.eight.ir/learn/'.$courseId.'/quiz_1',
            ],
        ];

        return $type === null
            ? $modules
            : array_values(array_filter($modules, static fn (array $module): bool => $module['type'] === $type));
    }

    public function getCourseProgress(string $username, string $courseId, string $requestId): array
    {
        return [
            'progress_percent' => 42.5,
            'completed'        => false,
            'grade_percent'    => 78.25,
            'modules'          => [
                ['id' => 'lesson_1', 'type' => 'lesson', 'status' => 'completed', 'progress_percent' => 100.0, 'grade_percent' => null],
                ['id' => 'quiz_1', 'type' => 'quiz', 'status' => 'attempted', 'progress_percent' => null, 'grade_percent' => 65.0],
            ],
        ];
    }

    public function createLoginUrl(string $username, ?string $redirectUrl, string $requestId): LmsEightLoginUrlData
    {
        return new LmsEightLoginUrlData(
            url: 'https://apiwindow.eight.ir/api/shop/v1/sso/consume/'.Str::uuid(),
            expires_at: now()->addMinute()->toISOString(),
        );
    }
}
