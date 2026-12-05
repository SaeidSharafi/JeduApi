<?php

declare(strict_types=1);

namespace App\Jobs\Provisioning;

use App\Actions\Shop\Student\ForgetStudentQuizCacheAction;
use App\Contracts\Integrations\LmsEightClientContract;
use App\Data\Provisioning\References\LmsEightProvisioningReference;
use App\Exceptions\Integrations\ResourceNotProvisionedException;
use App\Models\Enrollment;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use InvalidArgumentException;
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

    public function handle(LmsEightClientContract $client): void
    {
        $enrollment = Enrollment::find($this->enrollmentId);
        if (! $enrollment) {
            return;
        }

        if (! $client->isReady()) {
            return;
        }

        $reference = $this->storedReference($enrollment);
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
            'course_grade'     => $this->nullableFloat($progress['grade_percent'] ?? null),
            'modules'          => $this->buildModules($progress, $modules),
        ];

        $enrollment->forceFill([
            'provisioning_data->providers->lms_eight->sync' => $syncData,
        ])->saveQuietly();

        // A synced quiz attempt changes the student's quiz list.
        app(ForgetStudentQuizCacheAction::class)->handle($enrollment->customer_id);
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

        // Must match the key CourseController uses when it dispatches this job.
        RateLimiter::clear("throttle:lms-eight-sync:{$this->enrollmentId}");
    }

    private function storedReference(Enrollment $enrollment): ?LmsEightProvisioningReference
    {
        $data = data_get($enrollment->provisioning_data, 'providers.lms_eight.data');
        if (! is_array($data) || $data === []) {
            return null;
        }

        try {
            return LmsEightProvisioningReference::fromArray($data);
        } catch (InvalidArgumentException) {
            return null;
        }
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
            if (! is_array($module) || ! isset($module['id'])) {
                continue;
            }

            $states[(string) $module['id']] = $module;
        }

        $rows = [];
        $seen = [];
        foreach ($courseModules as $module) {
            if (! is_array($module)) {
                continue;
            }

            $id = (string) ($module['id'] ?? '');
            if ($id === '' || isset($seen[$id])) {
                continue;
            }

            $seen[$id] = true;
            $rows[]    = $this->moduleRow($id, $module, $states[$id] ?? []);
        }

        foreach ($states as $id => $state) {
            if (isset($seen[$id])) {
                continue;
            }

            $rows[] = $this->moduleRow($id, [], $state);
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
            'progress_percent' => $this->nullableFloat($state['progress_percent'] ?? null),
            'grade_percent'    => $this->nullableFloat($state['grade_percent'] ?? null),
            'url'              => is_string($url) && $url !== '' ? $url : null,
        ];
    }

    private function nullableFloat(mixed $value): ?float
    {
        return is_numeric($value) ? (float) $value : null;
    }
}
