<?php

declare(strict_types=1);

namespace App\Jobs\Provisioning;

use App\Contracts\Integrations\LmsEightClientContract;
use App\Data\Provisioning\References\LmsEightProvisioningReference;
use App\Exceptions\Integrations\RecoverableProvisioningException;
use App\Exceptions\Integrations\ResourceNotProvisionedException;
use App\Helpers\NumberHelper;
use App\Models\Enrollment;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * Syncs LMS Eight course progress back into the local enrollment record.
 *
 * This is a background sync task, not a provisioning task. It only refreshes
 * provisioning_data.providers.lms_eight.sync; it never writes the provisioning
 * status, so a lapsed window or a provider outage can only make results
 * unavailable, never fail provisioning.
 */
final class SyncLmsEightProgressJob implements ShouldQueue
{
    use \Illuminate\Foundation\Queue\Queueable;

    public int $tries = 3;

    public function __construct(private readonly int $enrollmentId) {}

    /**
     * The single throttle key shared by the panel dispatcher and the failure
     * cleanup. Keeping it here makes the coupling code instead of a comment.
     */
    public static function throttleKey(int $enrollmentId): string
    {
        return "throttle:lms-eight-sync:{$enrollmentId}";
    }

    public function handle(LmsEightClientContract $client): void
    {
        $enrollment = Enrollment::find($this->enrollmentId);
        if (! $enrollment) {
            return;
        }

        if (! $client->isReady()) {
            return;
        }

        $reference = LmsEightProvisioningReference::fromEnrollment($enrollment);
        if ($reference === null) {
            return;
        }

        $requestId = 'enrollment:'.$enrollment->uuid.':progress';
        $courseId  = (string) $reference->lms_course_id;

        try {
            $progress = $client->getCourseProgress($reference->lms_username, $courseId, $requestId);
            $modules  = $client->listCourseModules($courseId, $reference->lms_username, null, $requestId);
        } catch (ResourceNotProvisionedException) {
            // The provider's ordinary "no live access" answer while reading
            // modules or progress. Results are unavailable; provisioning is not.
            return;
        } catch (RecoverableProvisioningException $exception) {
            $retryAfter = $exception->metaData['retry_after'] ?? null;
            if (! is_int($retryAfter) || $retryAfter < 1 || $this->attempts() >= $this->tries) {
                throw $exception;
            }

            $this->release($retryAfter);

            return;
        }

        // An empty body is not progress data; keeping the last good sync is
        // better than recording a false zero.
        if ($progress === []) {
            return;
        }

        $syncData = [
            'synced_at'        => now()->toIso8601String(),
            'progress_percent' => (float) ($progress['progress_percent'] ?? 0),
            'completed'        => (bool) ($progress['completed'] ?? false),
            'course_grade'     => NumberHelper::nullableFloat($progress['grade_percent'] ?? null),
            'modules'          => $this->buildModules($progress, $modules),
        ];

        $enrollment->forceFill([
            'provisioning_data->providers->lms_eight->sync' => $syncData,
        ])->saveQuietly();
    }

    /**
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [60, 180];
    }

    public function failed(Throwable $exception): void
    {
        Log::error('Failed to sync LMS Eight progress after 3 attempts.', [
            'enrollment_id' => $this->enrollmentId,
            'provider_key'  => 'lms_eight',
            'error'         => $exception->getMessage(),
        ]);

        RateLimiter::clear(self::throttleKey($this->enrollmentId));
    }

    private static function moduleId(mixed $value): ?string
    {
        return is_int($value) || (is_string($value) && $value !== '') ? (string) $value : null;
    }

    /**
     * Join the provider's module list onto its per-module progress.
     *
     * The progress payload carries no title, url or section, and the module
     * list carries no status, so neither alone is the panel's module row.
     *
     * @param  array<string, mixed>  $progress
     * @param  array<int, array<string, mixed>>  $courseModules
     * @return list<array{id: string, type: string, title: string, status: string, progress_percent: ?float, grade_percent: ?float, url: ?string}>
     */
    private function buildModules(array $progress, array $courseModules): array
    {
        $states = [];
        foreach ((array) ($progress['modules'] ?? []) as $module) {
            $id = is_array($module) ? self::moduleId($module['id'] ?? null) : null;
            if ($id === null) {
                continue;
            }

            $states[$id] = $module;
        }

        $rows = [];
        $seen = [];
        foreach ($courseModules as $module) {
            if (! is_array($module)) {
                continue;
            }

            $id = self::moduleId($module['id'] ?? null);
            if ($id === null || isset($seen[$id])) {
                continue;
            }

            $seen[$id] = true;
            $rows[]    = $this->moduleRow($id, $module, $states[$id] ?? []);
        }

        foreach ($states as $id => $state) {
            if (isset($seen[$id])) {
                continue;
            }

            $rows[] = $this->moduleRow((string) $id, [], $state);
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $module
     * @param  array<string, mixed>  $state
     * @return array{id: string, type: string, title: string, status: string, progress_percent: ?float, grade_percent: ?float, url: ?string}
     */
    private function moduleRow(string $id, array $module, array $state): array
    {
        $url = $module['url'] ?? null;

        return [
            'id'               => $id,
            'type'             => (string) ($module['type'] ?? $state['type'] ?? ''),
            'title'            => (string) ($module['title'] ?? ''),
            'status'           => (string) ($state['status'] ?? 'not_started'),
            'progress_percent' => NumberHelper::nullableFloat($state['progress_percent'] ?? null),
            'grade_percent'    => NumberHelper::nullableFloat($state['grade_percent'] ?? null),
            'url'              => is_string($url) && $url !== '' ? $url : null,
        ];
    }
}
