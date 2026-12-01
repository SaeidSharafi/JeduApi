<?php

declare(strict_types=1);

namespace App\Actions\Shop\Teacher;

use App\Contracts\Cache\CacheStore;
use App\Contracts\Integrations\ImsClientContract;
use App\Enums\System\CacheKey;
use App\Enums\User\CivilIdTypeEnum;
use App\Exceptions\Integrations\ExternalProvisioningException;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Log;

/**
 * Reads the courses a teacher teaches in the IMS.
 *
 * The IMS list is fetched without filters because the teacher course list is a
 * union of IMS and Shop courses and every filter is applied after the merge.
 * The payload is cached per teacher so paging through the merged list reuses
 * one snapshot instead of calling the provider on every page.
 */
final readonly class GetTeacherImsCoursesAction
{
    public function __construct(
        private ImsClientContract $ims,
        private CacheStore $cache,
    ) {}

    /**
     * @return array{available: bool, courses: array<string, array<string, mixed>>}
     */
    public function handle(User $user): array
    {
        $civilId     = $user->civil_id;
        $civilIdType = $user->civil_id_type;

        if (
            ! is_string($civilId)
            || $civilId === ''
            || ! $civilIdType instanceof CivilIdTypeEnum
            || ! $this->ims->isReady()
        ) {
            return ['available' => false, 'courses' => []];
        }

        try {
            $courses = $this->cache->flexible(
                CacheKey::TeacherImsCourses,
                ['userId' => $user->id],
                fn (): array => $this->mapByCode(
                    $this->ims->getTeacherCourses($civilId, $civilIdType, []),
                ),
            );
        } catch (ExternalProvisioningException|ConnectionException $exception) {
            Log::warning('Teacher IMS courses are unavailable; serving Shop courses only.', [
                'user_id'   => $user->id,
                'exception' => $exception::class,
                'message'   => $exception->getMessage(),
            ]);

            return ['available' => false, 'courses' => []];
        }

        return [
            'available' => true,
            'courses'   => is_array($courses) ? $courses : [],
        ];
    }

    /**
     * @param  array<string, mixed>  $response
     * @return array<string, array<string, mixed>>
     */
    private function mapByCode(array $response): array
    {
        $courses = data_get($response, 'data');

        if (! is_array($courses)) {
            return [];
        }

        $mapped = [];

        foreach ($courses as $course) {
            if (! is_array($course)) {
                continue;
            }

            $code = $course['code'] ?? null;

            if (! is_string($code) || $code === '' || isset($mapped[$code])) {
                continue;
            }

            $mapped[$code] = $course;
        }

        return $mapped;
    }
}
