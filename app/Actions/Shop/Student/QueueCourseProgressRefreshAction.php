<?php

declare(strict_types=1);

namespace App\Actions\Shop\Student;

use App\Data\Provisioning\References\LmsEightProvisioningReference;
use App\Enums\Product\DeliveryMethodEnum;
use App\Enums\ProvisioningOutcomeStatusEnum;
use App\Jobs\Provisioning\SyncLmsEightProgressJob;
use App\Jobs\Provisioning\SyncMoodleProgressJob;
use App\Models\Enrollment;
use Illuminate\Support\Facades\RateLimiter;

final class QueueCourseProgressRefreshAction
{
    public function handle(Enrollment $enrollment): void
    {
        $this->queueMoodleRefresh($enrollment);
        $this->queueLmsEightRefresh($enrollment);
    }

    /**
     * Refresh LMS Eight progress in the background on a short throttle.
     *
     * Only a provisioned enrollment has a stored reference to read. The job
     * itself treats a lapsed window or an outage as unavailable results.
     */
    private function queueLmsEightRefresh(Enrollment $enrollment): void
    {
        if ($enrollment->productDeliveryOption?->delivery_method !== DeliveryMethodEnum::LMS_EIGHT) {
            return;
        }

        if (data_get($enrollment->provisioning_data, 'providers.lms_eight.status')
            !== ProvisioningOutcomeStatusEnum::SUCCESS->value
            || LmsEightProvisioningReference::fromEnrollment($enrollment) === null
        ) {
            return;
        }

        $throttleKey = SyncLmsEightProgressJob::throttleKey($enrollment->id);

        RateLimiter::attempt(
            $throttleKey,
            maxAttempts: 1,
            callback: fn (): \Illuminate\Foundation\Bus\PendingDispatch => dispatch(
                new SyncLmsEightProgressJob($enrollment->id)
            ),
            decaySeconds: 300
        );
    }

    private function queueMoodleRefresh(Enrollment $enrollment): void
    {
        $deliveryOption = $enrollment->productDeliveryOption;

        if ($deliveryOption?->delivery_method === DeliveryMethodEnum::LMS_MOODLE) {
            $rawCourseId = data_get($deliveryOption->details_json, 'moodle_course_id');
            $rawUserId   = data_get($enrollment->provisioning_data, 'providers.moodle.data.moodle_user_id');

            if (is_numeric($rawCourseId) && is_numeric($rawUserId)) {
                $this->dispatchMoodleSync(
                    $enrollment,
                    (int) $rawCourseId,
                    (int) $rawUserId,
                    'moodle'
                );
            }
        }

        if ($deliveryOption?->delivery_method !== DeliveryMethodEnum::LMS_MOODLE
            && isset($deliveryOption->details_json['moodle_quiz_course_id'])
        ) {
            $rawCourseId = data_get($deliveryOption->details_json, 'moodle_quiz_course_id');
            $rawUserId   = data_get($enrollment->provisioning_data, 'providers.moodle_quiz.data.moodle_user_id');

            if (is_numeric($rawCourseId) && is_numeric($rawUserId)) {
                $this->dispatchMoodleSync(
                    $enrollment,
                    (int) $rawCourseId,
                    (int) $rawUserId,
                    'moodle_quiz'
                );
            }
        }
    }

    private function dispatchMoodleSync(
        Enrollment $enrollment,
        int $moodleCourseId,
        int $moodleUserId,
        string $providerKey
    ): void {
        if ($moodleCourseId <= 0 || $moodleUserId <= 0) {
            return;
        }

        $throttleKey = "throttle:moodle-sync:{$enrollment->id}:{$moodleCourseId}:{$moodleUserId}:{$providerKey}";

        RateLimiter::attempt(
            $throttleKey,
            maxAttempts: 1,
            callback: fn (): \Illuminate\Foundation\Bus\PendingDispatch => dispatch(new SyncMoodleProgressJob(
                $enrollment->id,
                $moodleCourseId,
                $moodleUserId,
                $providerKey
            )),
            decaySeconds: 300
        );
    }
}
