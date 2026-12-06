<?php

declare(strict_types=1);

namespace App\Services\Fakes;

use App\Contracts\Integrations\MoodleClientContract;
use App\Data\Shop\Student\Blocks\LmsMoodleBlockData;
use App\Data\Shop\Student\Blocks\MoodleActivityData;
use App\Data\Shop\Student\MoodleSsoUrlData;
use App\Enums\MoodleActivityStateEnum;
use App\Models\Enrollment;
use App\Models\User;
use App\Services\Provisioning\LearnerKey;
use App\Services\SettingsService;

/**
 * @codeCoverageIgnore
 */
final class FakeMoodleService implements MoodleClientContract
{
    private const int USER_ID_OFFSET = 1000;

    private string $baseUrl = 'https://moodle.demo.jedushop.ir';

    private int $timeout = 30;

    public function __construct(private readonly SettingsService $settings) {}

    /**
     * @param  array<string, mixed>  $config
     */
    public function setConfig(array $config): void
    {
        $this->baseUrl = (string) ($config['base_url'] ?? $this->baseUrl);
        $this->timeout = (int) ($config['timeout'] ?? 30);
    }

    public function isEnabled(): bool
    {
        return true;
    }

    public function assertConfigured(): void {}

    public function isReady(): bool
    {
        return true;
    }

    /**
     * @return array{0: int, 1: string}
     */
    public function findOrCreateUser(User $user): array
    {
        return [self::USER_ID_OFFSET + $user->id, LearnerKey::for($user)];
    }

    public function findUsernameById(int $moodleUserId): ?string
    {
        $user = User::query()->find($moodleUserId - self::USER_ID_OFFSET);

        return $user === null ? null : LearnerKey::for($user);
    }

    public function isCourseCompleted(int $moodleCourseId, int $moodleUserId): bool
    {
        return false;
    }

    public function isUserEnrolledInCourse(int $moodleUserId, int $moodleCourseId): bool
    {
        // No-op in demo: enrollment is assumed to succeed.
        return true;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getActivityCompletionStatus(int $moodleCourseId, int $moodleUserId): array
    {
        return [];
    }

    /** @return array<int, LmsMoodleBlockData> */
    public function getAllQuizzes(int $moodleUserId): array
    {
        return [];
    }

    /** @return array<int, LmsMoodleBlockData> */
    public function getTeacherQuizzes(int $moodleUserId): array
    {
        return [];
    }

    public function canAccessQuiz(int $moodleUserId, int $courseModuleId, bool $asTeacher): bool
    {
        return false;
    }

    /**
     * @return array{course_grade: string|null, activities: array<int, string>}
     */
    public function getGrades(int $moodleCourseId, int $moodleUserId): array
    {
        return [
            'course_grade' => null,
            'activities'   => [],
        ];
    }

    public function getCourse(int $moodleCourseId): LmsMoodleBlockData
    {
        $baseUrl    = mb_rtrim($this->baseUrl, '/');
        $activities = [
            new MoodleActivityData(
                url: $baseUrl.'/mod/page/view.php?id='.($moodleCourseId * 10 + 1),
                cid: $moodleCourseId * 10 + 1,
                name: 'معرفی دوره',
                type: 'page',
                state: MoodleActivityStateEnum::INCOMPLETE,
            ),
            new MoodleActivityData(
                url: $baseUrl.'/mod/quiz/view.php?id='.($moodleCourseId * 10 + 2),
                cid: $moodleCourseId * 10 + 2,
                name: 'آزمون اول',
                type: 'quiz',
                state: MoodleActivityStateEnum::INCOMPLETE,
            ),
            new MoodleActivityData(
                url: $baseUrl.'/mod/assign/view.php?id='.($moodleCourseId * 10 + 3),
                cid: $moodleCourseId * 10 + 3,
                name: 'تکلیف هفته اول',
                type: 'assign',
                state: MoodleActivityStateEnum::INCOMPLETE,
            ),
        ];

        return new LmsMoodleBlockData(
            visible: true,
            name: 'دوره آموزشی ('.$moodleCourseId.')',
            course_url: $baseUrl.'/course/view.php?id='.$moodleCourseId,
            completed: false,
            activities: $activities,
        );
    }

    public function enrollUser(
        int $moodleUserId,
        int $moodleCourseId,
        ?int $startTime = null,
        ?int $endTime = null,
        int $roleId = 5
    ): void {
        // No-op in demo: enrollment is assumed to succeed.
    }

    public function unenrollUser(int $moodleUserId, int $moodleCourseId): void
    {
        // No-op in demo: access changes are assumed to succeed.
    }

    public function createUserKey(string $username, ?string $token = null): string
    {
        $baseUrl = mb_rtrim($this->baseUrl, '/');

        return $baseUrl.'/login/index.php?username='.urlencode($username).'&demo_sso=1';
    }

    public function generateSsoUrl(string $username, ?string $wantsUrl = null): ?MoodleSsoUrlData
    {
        $url = $this->createUserKey($username);

        if ($wantsUrl !== null) {
            $destination = str_starts_with($wantsUrl, '/')
                ? mb_rtrim($this->baseUrl, '/').$wantsUrl
                : $wantsUrl;
            $url .= '&wantsurl='.rawurlencode($destination);
        }

        return new MoodleSsoUrlData(url: $url, wantsurl: $wantsUrl);
    }

    public function getCourseWantsUrl(Enrollment $enrollment): ?string
    {
        $courseId = data_get($enrollment->productDeliveryOption?->details_json, 'moodle_course_id');

        return $courseId ? "/course/view.php?id={$courseId}" : null;
    }

    public function getDefaultRoleId(): int
    {
        return 5;
    }

    public function getLoginPath(): string
    {
        return '/my/';
    }
}
