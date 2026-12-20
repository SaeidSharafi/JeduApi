<?php

declare(strict_types=1);

namespace App\Actions\Shop\Student;

use App\Actions\Shop\GenerateMoodleSsoUrlAction;
use App\Data\Provisioning\References\MoodleProvisioningReference;
use App\Data\Shop\Student\MoodleSsoUrlData;
use App\Enums\Product\DeliveryMethodEnum;
use App\Enums\ProvisioningOutcomeStatusEnum;
use App\Enums\ProvisioningProviderEnum;
use App\Exceptions\Integrations\UnrecoverableProvisioningException;
use App\Models\Enrollment;
use App\Services\Enrollment\EnrollmentAccessState;
use InvalidArgumentException;

final readonly class GetMoodleCourseEntryUrlAction
{
    public function __construct(
        private GenerateMoodleSsoUrlAction $generateSsoUrl,
        private EnrollmentAccessState $accessState,
        private GetConfirmedCourseAccessAction $confirmedAccess,
    ) {}

    public function handle(Enrollment $enrollment): MoodleSsoUrlData
    {
        $deliveryMethod = $enrollment->isHistorical()
            ? data_get($enrollment->historicalCourse(), 'delivery_method')
            : $enrollment->productDeliveryOption?->delivery_method?->value;
        if ($deliveryMethod !== DeliveryMethodEnum::LMS_MOODLE->value) {
            throw new UnrecoverableProvisioningException(__('messages.enrollments.not_moodle'));
        }

        $this->accessState->assertCanEnter($enrollment);

        $provider  = ProvisioningProviderEnum::MOODLE;
        $reference = $this->reference($enrollment);
        if ($reference === null
            || ! $this->confirmedAccess->allowsEntry($enrollment, $provider, $this->confirmedAccess->handle($enrollment, $provider))
        ) {
            throw new UnrecoverableProvisioningException(__('messages.enrollments.moodle_provisioning_incomplete'));
        }

        return $this->generateSsoUrl->handle($reference->moodle_username, '/course/view.php?id='.$reference->moodle_course_id)
            ?? throw new UnrecoverableProvisioningException(__('messages.enrollments.moodle_service_error'));
    }

    private function reference(Enrollment $enrollment): ?MoodleProvisioningReference
    {
        $outcome = data_get($enrollment->provisioning_data, 'providers.moodle');
        $data    = data_get($outcome, 'data');
        if (data_get($outcome, 'status') !== ProvisioningOutcomeStatusEnum::SUCCESS->value || ! is_array($data)) {
            return null;
        }

        try {
            return MoodleProvisioningReference::fromArray($data);
        } catch (InvalidArgumentException) {
            return null;
        }
    }
}
