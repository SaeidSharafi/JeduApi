<?php

declare(strict_types=1);

namespace App\Actions\Shop\Student;

use App\Enums\ProvisioningProviderEnum;
use App\Models\Enrollment;
use App\Services\Enrollment\EnrollmentAccessState;
use App\Services\Enrollment\ResolvedEnrollmentCourse;
use App\Services\Integrations\LmsEightHostPolicy;

final readonly class RedactStudentEnrollmentResultsAction
{
    public function __construct(
        private EnrollmentSurveyPolicyAction $surveyPolicy,
        private EnrollmentAccessState $accessState,
        private GetConfirmedCourseAccessAction $confirmedAccess,
    ) {}

    public function handle(Enrollment $enrollment, ResolvedEnrollmentCourse $course): Enrollment
    {
        $provisioningData = $enrollment->provisioning_data;
        if ($provisioningData === null) {
            return $enrollment;
        }

        $canEnter = $this->accessState->hasEffectiveAccess($enrollment);
        if (! $course->isCatalogBacked()) {
            unset(
                $provisioningData['providers']['spotplayer']['data']['license_id'],
                $provisioningData['providers']['spotplayer']['data']['license_key'],
                $provisioningData['providers']['spotplayer']['data']['player_url'],
            );
        } elseif (! $canEnter) {
            unset(
                $provisioningData['providers']['spotplayer']['data']['license_key'],
                $provisioningData['providers']['spotplayer']['data']['player_url'],
            );
        }

        foreach ([ProvisioningProviderEnum::MOODLE, ProvisioningProviderEnum::LMS_EIGHT] as $provider) {
            $window           = $this->confirmedAccess->handle($enrollment, $provider);
            $grantAllowsEntry = $canEnter && $this->confirmedAccess->allowsEntry($enrollment, $provider, $window);
            $courseUrl        = data_get($provisioningData, "providers.{$provider->value}.data.course_url");
            if (! $grantAllowsEntry || ($provider === ProvisioningProviderEnum::LMS_EIGHT
                && is_string($courseUrl) && ! LmsEightHostPolicy::allowsLearningLink($courseUrl))) {
                unset($provisioningData['providers'][$provider->value]['data']['course_url']);
            }

            if ($provider === ProvisioningProviderEnum::LMS_EIGHT) {
                foreach ($provisioningData['providers']['lms_eight']['sync']['modules'] ?? [] as $index => $module) {
                    $url = data_get($module, 'url');
                    if (! $grantAllowsEntry || (is_string($url) && ! LmsEightHostPolicy::allowsLearningLink($url))) {
                        unset($provisioningData['providers']['lms_eight']['sync']['modules'][$index]['url']);
                    }
                }
            }
        }

        if ($this->surveyPolicy->requiresCompletion($enrollment)) {
            unset($provisioningData['providers']['lms_eight']['sync']);
            $this->redactMoodleResults($provisioningData);
        }

        $enrollment->setAttribute('provisioning_data', $provisioningData);

        return $enrollment;
    }

    /** @param array<string, mixed> $provisioningData */
    private function redactMoodleResults(array &$provisioningData): void
    {
        foreach (['moodle', 'moodle_quiz'] as $provider) {
            if (! isset($provisioningData['providers'][$provider]['sync'])) {
                continue;
            }

            $provisioningData['providers'][$provider]['sync']['course_grade'] = null;
            foreach ($provisioningData['providers'][$provider]['sync']['activities'] ?? [] as $index => $activity) {
                if (array_key_exists('score', $activity)) {
                    $provisioningData['providers'][$provider]['sync']['activities'][$index]['score'] = null;
                }
                if (array_key_exists('grade', $activity)) {
                    $provisioningData['providers'][$provider]['sync']['activities'][$index]['grade'] = null;
                }
            }
        }

    }
}
