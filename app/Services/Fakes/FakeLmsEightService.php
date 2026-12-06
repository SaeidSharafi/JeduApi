<?php

declare(strict_types=1);

namespace App\Services\Fakes;

use App\Contracts\Integrations\LmsEightClientContract;
use App\Data\Integrations\LmsEightLoginUrlData;
use App\Services\Cache\E2eLmsEightGrantCache;
use App\Services\Provisioning\AccessWindow;
use Closure;
use Illuminate\Support\Str;

/**
 * The deterministic LMS Eight client used by the E2E environment.
 *
 * The resettable E2E cache shares grants between the app, queue and CLI. Tests
 * outside E2E keep isolated in-memory grants and no provider calls hit the network.
 *
 * @codeCoverageIgnore
 */
final class FakeLmsEightService implements LmsEightClientContract
{
    /**
     * @var array<string, array<string, array<string, mixed>>>
     */
    private array $grants = [];

    private ?E2eLmsEightGrantCache $e2eCache = null;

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
        ?string $email,
        ?string $phone,
        string $idempotencyKey,
        string $requestId,
    ): void {}

    public function grantCourseAccess(
        string $username,
        string $courseId,
        AccessWindow $window,
        string $requestId,
    ): void {
        $this->changeGrants($username, static function (array $grants) use ($courseId): array {
            $grants[$courseId] = [
                'id'    => $courseId,
                'slug'  => 'course-'.$courseId,
                'title' => 'LMS Eight course '.$courseId,
                'role'  => 'student',
                'url'   => 'https://window.eight.ir/learn/'.$courseId,
            ];

            return $grants;
        });
    }

    public function revokeCourseAccess(string $username, string $courseId, string $requestId): void
    {
        $this->changeGrants($username, static function (array $grants) use ($courseId): array {
            unset($grants[$courseId]);

            return $grants;
        });
    }

    public function listActiveCourses(string $username, string $requestId): array
    {
        $grants = app()->environment('e2e')
            ? $this->e2eCache()->get($this->grantKey($username), [])
            : ($this->grants[$username] ?? []);

        return array_values($grants);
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

    /** @param Closure(array<string, array<string, mixed>>): array<string, array<string, mixed>> $change */
    private function changeGrants(string $username, Closure $change): void
    {
        if (! app()->environment('e2e')) {
            $this->grants[$username] = $change($this->grants[$username] ?? []);

            return;
        }

        $this->e2eCache()->change($this->grantKey($username), $change);
    }

    private function e2eCache(): E2eLmsEightGrantCache
    {
        return $this->e2eCache ??= app(E2eLmsEightGrantCache::class);
    }

    private function grantKey(string $username): string
    {
        return 'fake-lms-eight:grants:'.hash('sha256', $username);
    }
}
