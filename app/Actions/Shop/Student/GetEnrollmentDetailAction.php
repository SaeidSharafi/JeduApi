<?php

declare(strict_types=1);

namespace App\Actions\Shop\Student;

use App\Contracts\Integrations\ImsClientContract;
use App\Contracts\Provisioning\ProvisioningReference;
use App\Data\Provisioning\References\LmsEightProvisioningReference;
use App\Data\Provisioning\References\MoodleProvisioningReference;
use App\Data\Provisioning\References\SpotPlayerProvisioningReference;
use App\Data\Shop\Product\ProductDeliveryOptionCardData;
use App\Data\Shop\Student\Blocks\DigitalAssetFileData;
use App\Data\Shop\Student\Enrollment\AccessWindowData;
use App\Data\Shop\Student\Enrollment\DeliveryAccessData;
use App\Data\Shop\Student\Enrollment\EnrollmentCertificateInfoData;
use App\Data\Shop\Student\Enrollment\EnrollmentDetailData;
use App\Data\Shop\Student\Enrollment\EnrollmentGradeInfoData;
use App\Data\Shop\Student\Enrollment\EnrollmentGradeReportData;
use App\Data\Shop\Student\Enrollment\EnrollmentGradeReportItemData;
use App\Data\Shop\Student\Enrollment\EnrollmentModuleProgressData;
use App\Data\Shop\Student\Enrollment\EnrollmentQuizData;
use App\Data\Shop\Student\Enrollment\EnrollmentReviewInfoData;
use App\Data\Shop\Student\Enrollment\EnrollmentSurveyBlockData;
use App\Data\Shop\Student\Review\ReviewData;
use App\Data\Shop\Teacher\TeacherDetailData;
use App\Enums\Content\ReviewStatusEnum;
use App\Enums\EnrollmentGradeStateEnum;
use App\Enums\EnrollmentSurveyStateEnum;
use App\Enums\Product\DeliveryMethodEnum;
use App\Enums\Product\ProductableEnum;
use App\Enums\ProvisioningOutcomeStatusEnum;
use App\Enums\ProvisioningProviderEnum;
use App\Enums\User\CivilIdTypeEnum;
use App\Enums\User\GenderEnum;
use App\Exceptions\BundleStructuralInvariantException;
use App\Exceptions\Integrations\ExternalProvisioningException;
use App\Exceptions\Integrations\UnrecoverableProvisioningException;
use App\Helpers\NumberHelper;
use App\Models\DigitalAsset;
use App\Models\Enrollment;
use App\Models\Review;
use App\Services\Enrollment\AccessWindowResolver;
use App\Services\Enrollment\EnrollmentAccessState;
use App\Services\Integrations\LmsEightHostPolicy;
use App\Services\Provisioning\AccessWindow;
use App\Services\Provisioning\ProvisioningReferenceFactory;
use Illuminate\Http\Client\ConnectionException;
use InvalidArgumentException;
use Spatie\LaravelData\DataCollection;

final readonly class GetEnrollmentDetailAction
{
    public function __construct(
        private GenerateEnrollmentSurveyUrlAction $surveyUrl,
        private EnrollmentSurveyPolicyAction $surveyPolicy,
        private ImsClientContract $ims,
        private AccessWindowResolver $accessWindows,
        private EnrollmentAccessState $accessState,
        private GetConfirmedCourseAccessAction $confirmedAccess,
    ) {}

    public function handle(Enrollment $enrollment): EnrollmentDetailData
    {
        $enrollment->loadMissing([
            'productDeliveryOption.product.productableWithAllRelations',
            'productDeliveryOption.teachers.media',
            'orderItem',
            'customer',
        ]);

        $historicalCourse = $enrollment->historicalCourse();
        $deliveryOption   = $enrollment->productDeliveryOption;

        if ($historicalCourse                               === null
            && $deliveryOption?->product?->productable_type === ProductableEnum::BUNDLE->value
        ) {
            throw new BundleStructuralInvariantException();
        }

        $surveyBlock   = $this->buildSurveyBlock($enrollment);
        $resultsLocked = $surveyBlock->results_locked;
        $product       = $historicalCourse !== null
            ? ProductDeliveryOptionCardData::fromHistorical($historicalCourse)
            : ProductDeliveryOptionCardData::fromModel($deliveryOption);
        $teachers   = $this->buildTeachers($enrollment);
        $reviewInfo = $this->buildReviewInfo($enrollment);
        $certInfo   = $this->buildCertificateInfo($enrollment, $resultsLocked);
        // One derivation for the whole response: the root status, the entry
        // readiness of every delivery method and the downloadable files all
        // read the same decision, so they cannot disagree.
        $accessDecision = $this->accessState->decision($enrollment);
        $files          = $this->buildFiles($enrollment, $accessDecision->enterable);
        $quizzes        = $this->buildQuizzes($enrollment, $resultsLocked);
        $accessWindow   = $this->buildAccessWindow($enrollment);
        $deliveryAccess = $this->buildDeliveryAccess(
            $enrollment,
            $resultsLocked,
            $accessWindow,
            $accessDecision->enterable,
        );
        $gradeInfo = $this->buildGradeInfo($enrollment, $resultsLocked, $historicalCourse);

        return new EnrollmentDetailData(
            uuid: $enrollment->uuid,
            enrollment_status: $accessDecision->status,
            // The root dates are the same window the nested block shows, so the
            // panel can never present two different access periods.
            access_start_date: $accessWindow->starts_at,
            access_end_date: $accessWindow->ends_at,
            notes: $enrollment->notes,
            product: $product,
            teachers: $teachers,
            files: $files,
            quizzes: $quizzes,
            delivery_access: $deliveryAccess,
            review_info: $reviewInfo,
            certificate_info: $certInfo,
            survey_block: $surveyBlock,
            grade_info: $gradeInfo,
        );
    }

    /**
     * The panel shows the same window the adapter is given. An impossible window
     * rejects provisioning, but it must not break the response: fall back to the
     * staff-set dates so support can see and correct them.
     */
    private function resolveAccessWindow(Enrollment $enrollment): ?AccessWindow
    {
        try {
            return $this->accessWindows->for($enrollment);
        } catch (UnrecoverableProvisioningException) {
            return null;
        }
    }

    /** @param array<string, mixed>|null $historicalCourse */
    private function buildGradeInfo(Enrollment $enrollment, bool $resultsLocked, ?array $historicalCourse = null): EnrollmentGradeInfoData
    {
        $details = is_array($historicalCourse['details_json'] ?? null)
            ? $historicalCourse['details_json']
            : ($enrollment->productDeliveryOption->details_json ?? []);
        $courseCode       = data_get($details, 'ims_course_code');
        $provisioning     = data_get($enrollment->provisioning_data, 'providers.ims.data', []);
        $imsEnrollmentId  = data_get($provisioning, 'ims_enrollment_id');
        $hasImsCourse     = is_string($courseCode)   && $courseCode !== '';
        $hasImsEnrollment = is_int($imsEnrollmentId) && $imsEnrollmentId > 0;

        if (! $hasImsCourse && ! $hasImsEnrollment) {
            return new EnrollmentGradeInfoData(EnrollmentGradeStateEnum::NOT_SUPPORTED, null);
        }

        if ($resultsLocked || ! $this->surveyPolicy->allowsSurveyCompletion($enrollment)) {
            return new EnrollmentGradeInfoData(EnrollmentGradeStateEnum::LOCKED, null);
        }

        $customer = $enrollment->customer;

        if (! $hasImsEnrollment || ! filled($customer?->civil_id)
                                || ! ($customer?->civil_id_type instanceof CivilIdTypeEnum)
                                || ! $this->ims->isReady()
        ) {
            return new EnrollmentGradeInfoData(EnrollmentGradeStateEnum::UNAVAILABLE, null);
        }

        try {
            $response = $this->ims->getEnrollmentGradeReport(
                $imsEnrollmentId,
                $customer->civil_id,
                $customer->civil_id_type,
            );
        } catch (ExternalProvisioningException|ConnectionException) {
            return new EnrollmentGradeInfoData(EnrollmentGradeStateEnum::UNAVAILABLE, null);
        }

        $report = $this->parseGradeReport($response);

        if ($report === null) {
            return new EnrollmentGradeInfoData(EnrollmentGradeStateEnum::UNAVAILABLE, null);
        }

        if ($report->status === 'none') {
            return new EnrollmentGradeInfoData(EnrollmentGradeStateEnum::PENDING, null);
        }

        return new EnrollmentGradeInfoData(EnrollmentGradeStateEnum::AVAILABLE, $report);
    }

    /** @param array<string, mixed> $response */
    private function parseGradeReport(array $response): ?EnrollmentGradeReportData
    {
        $payload          = data_get($response, 'data');
        $status           = data_get($payload, 'status');
        $translatedStatus = data_get($payload, 'status_translated');
        $items            = data_get($payload, 'items');

        if (! is_array($payload)
            || ! in_array($status, ['passed', 'rejected', 'none', 'incomplete'], true)
            || ! is_string($translatedStatus)
            || ! is_array($items)
            || ! array_is_list($items)
        ) {
            return null;
        }

        $reportItems = [];

        foreach ($items as $item) {
            if (! is_array($item)
                || ! is_string($item['name'] ?? null)
                || ! is_string($item['label'] ?? null)
                || ! array_key_exists('value', $item)
                || ! array_key_exists('pass_grade', $item)
                || ! array_key_exists('is_passed', $item)
            ) {
                return null;
            }

            $value     = $item['value'];
            $passGrade = $item['pass_grade'];
            $isPassed  = $item['is_passed'];

            if (($value !== null && ! is_int($value) && ! is_float($value))
                || ($passGrade !== null && ! is_int($passGrade) && ! is_float($passGrade))
                || ($isPassed !== null && ! is_bool($isPassed))
            ) {
                return null;
            }

            $reportItems[] = new EnrollmentGradeReportItemData(
                name: $item['name'],
                label: $item['label'],
                value: $value          === null ? null : (float) $value,
                pass_grade: $passGrade === null ? null : (float) $passGrade,
                is_passed: $isPassed,
            );
        }

        return new EnrollmentGradeReportData(
            status: $status,
            status_translated: $translatedStatus,
            items: new DataCollection(EnrollmentGradeReportItemData::class, $reportItems),
        );
    }

    /**
     * @return DataCollection<int, TeacherDetailData>
     */
    private function buildTeachers(Enrollment $enrollment): DataCollection
    {
        $teachers = $enrollment->productDeliveryOption->teachers ?? collect([]);

        $items = $teachers->map(fn ($teacher): TeacherDetailData => new TeacherDetailData(
            uuid: $teacher->uuid,
            first_name: $teacher->first_name,
            last_name: $teacher->last_name,
            bio: $teacher->bio               ?? '',
            avatar_url: $teacher->avatar_url ?? '',
            rate: (float) ($teacher->rate ?? 0),
            gender: $teacher->gender ?? GenderEnum::MALE,
            social_links: $teacher->social_links,
        ))->values()->all();

        return new DataCollection(TeacherDetailData::class, $items);
    }

    private function buildReviewInfo(Enrollment $enrollment): EnrollmentReviewInfoData
    {
        if ($enrollment->isHistorical()) {
            return new EnrollmentReviewInfoData(has_reviewed: false, review: null);
        }

        $productable = $enrollment->productDeliveryOption->product->productable;

        // Pending reviews already count as "reviewed": the student must not be offered
        // the form again while moderation is in flight. A rejected review frees them
        // to resubmit, matching SubmitReviewAction.
        $review = Review::query()
            ->where('user_id', $enrollment->customer_id)
            ->where('reviewable_type', $productable->getMorphClass())
            ->where('reviewable_id', $productable->id)
            ->whereIn('status', [ReviewStatusEnum::PENDING, ReviewStatusEnum::APPROVED])
            ->first();

        return new EnrollmentReviewInfoData(
            has_reviewed: $review !== null,
            review: $review ? ReviewData::fromModel($review) : null,
        );
    }

    private function buildCertificateInfo(Enrollment $enrollment, bool $resultsLocked): EnrollmentCertificateInfoData
    {
        if ($enrollment->isHistorical()) {
            return new EnrollmentCertificateInfoData(provides_certificate: false, is_available: false, certificate_url: null);
        }

        $productable = $enrollment->productDeliveryOption->product->productable;

        $providesCertificate = (bool) ($productable->provides_certificate ?? false);

        if (! $providesCertificate) {
            return new EnrollmentCertificateInfoData(
                provides_certificate: false,
                is_available: false,
                certificate_url: null, // TODO: generate certificate URL when certificate generation is implemented
            );
        }

        $isEligible  = $this->surveyPolicy->allowsSurveyCompletion($enrollment);
        $isAvailable = $isEligible && ! $resultsLocked;

        return new EnrollmentCertificateInfoData(
            provides_certificate: true,
            is_available: $isAvailable,
            certificate_url: null, // TODO: generate certificate URL when certificate generation is implemented
        );
    }

    private function buildSurveyBlock(Enrollment $enrollment): EnrollmentSurveyBlockData
    {
        $state = $this->surveyPolicy->surveyState($enrollment);

        return new EnrollmentSurveyBlockData(
            state: $state,
            results_locked: $state->locksResults(),
            url: $this->surveyUrl->handle($enrollment),
            message: $state === EnrollmentSurveyStateEnum::AWAITING_SURVEY
                ? __('messages.enrollments.survey_awaiting')
                : null,
        );
    }

    /**
     * @return DataCollection<int, DigitalAssetFileData>
     */
    private function buildFiles(Enrollment $enrollment, bool $hasEffectiveAccess): DataCollection
    {
        if ($enrollment->isHistorical()) {
            return new DataCollection(DigitalAssetFileData::class, []);
        }
        if (! $hasEffectiveAccess) {
            return new DataCollection(DigitalAssetFileData::class, []);
        }

        $productable = $enrollment->productDeliveryOption->product->productable;

        if ($productable instanceof DigitalAsset) {
            $files = collect([$productable]);
        } elseif (method_exists($productable, 'digitalAssets')) {
            $productable->loadMissing('digitalAssets');
            $files = $productable->digitalAssets ?? collect([]);
        } else {
            $files = collect();
        }

        $items = $files->map(fn ($asset): DigitalAssetFileData => new DigitalAssetFileData(
            id: $asset->id,
            short_name: $asset->short_name,
            full_name: $asset->full_name,
            thumbnail_url: $asset->thumbnail_url,
            download_url: route(
                'api.v1.shop.student.digital-assets.download',
                ['enrollment' => $enrollment->uuid, 'digitalAsset' => $asset->uuid],
                absolute: true
            ),
        ))->values()->all();

        return new DataCollection(DigitalAssetFileData::class, $items);
    }

    /**
     * @return DataCollection<int, EnrollmentQuizData>
     */
    private function buildQuizzes(Enrollment $enrollment, bool $resultsLocked): DataCollection
    {
        $provisioning = $enrollment->provisioning_data['providers'] ?? [];

        $activities = data_get($provisioning, 'moodle.sync.activities')
            ?? data_get($provisioning, 'moodle_quiz.sync.activities')
            ?? [];

        if (! is_array($activities)) {
            $activities = [];
        }

        $items = collect($activities)
            ->map(fn (array|object $activity): EnrollmentQuizData => new EnrollmentQuizData(
                cmid: (int) data_get($activity, 'cmid', 0),
                name: (string) data_get($activity, 'name', ''),
                type: (string) data_get($activity, 'type', ''),
                url: (string) data_get($activity, 'url', ''),
                state: (int) data_get($activity, 'state', 0),
                score: $resultsLocked ? null : (data_get($activity, 'score') ?? data_get($activity, 'grade')),
                timecompleted: data_get($activity, 'timecompleted') !== null
                    ? (int) data_get($activity, 'timecompleted')
                    : null,
            ))
            ->values()->all();

        return new DataCollection(EnrollmentQuizData::class, $items);
    }

    private function buildDeliveryAccess(
        Enrollment $enrollment,
        bool $resultsLocked,
        AccessWindowData $access,
        bool $hasEffectiveAccess,
    ): DeliveryAccessData {
        $deliveryOption   = $enrollment->productDeliveryOption;
        $historicalCourse = $deliveryOption === null ? ($enrollment->historicalCourse() ?? []) : null;
        $isHistorical     = $deliveryOption === null;
        $historicalMethod = $isHistorical
            ? DeliveryMethodEnum::tryFrom((string) ($historicalCourse['delivery_method'] ?? ''))
            : null;
        $deliveryMethod = $deliveryOption !== null ? $deliveryOption->delivery_method : $historicalMethod;

        if ($isHistorical && ! in_array($deliveryMethod, [DeliveryMethodEnum::LMS_MOODLE, DeliveryMethodEnum::VIDEO_PLATFORM_SPOTPLAYER], true)) {
            return new DeliveryAccessData(
                type: $deliveryMethod instanceof DeliveryMethodEnum
                    ? $deliveryMethod->value
                    : (string) ($historicalCourse['delivery_method'] ?? ''),
                access: $access,
                is_ready: false,
            );
        }

        $details = $deliveryOption !== null
            ? ($deliveryOption->details_json ?? [])
            : (is_array($historicalCourse['details_json'] ?? null) ? $historicalCourse['details_json'] : []);
        $provisioning = $enrollment->provisioning_data['providers'] ?? [];

        $moodle                   = $this->storedReference($enrollment, ProvisioningProviderEnum::MOODLE);
        $spotPlayer               = $isHistorical ? null : $this->storedReference($enrollment, ProvisioningProviderEnum::SPOTPLAYER);
        $historicalSpotPlayerData = $isHistorical ? data_get($provisioning, 'spotplayer.data', []) : [];
        $spotPlayerUrl            = $isHistorical
            ? data_get($historicalSpotPlayerData, 'player_url')
            : ($spotPlayer instanceof SpotPlayerProvisioningReference ? $spotPlayer->player_url : null);
        $spotPlayerUrl           = is_string($spotPlayerUrl) ? $spotPlayerUrl : null;
        $spotPlayerLicenseKey    = $spotPlayer instanceof SpotPlayerProvisioningReference ? $spotPlayer->license_key : null;
        $hasHistoricalSpotPlayer = is_string(data_get($historicalSpotPlayerData, 'license_id'))
            && data_get($historicalSpotPlayerData, 'license_id') !== ''
            && is_string($spotPlayerUrl)
            && $spotPlayerUrl !== '';
        $moodleWindow = $deliveryMethod === DeliveryMethodEnum::LMS_MOODLE
            ? $this->confirmedAccess->handle($enrollment, ProvisioningProviderEnum::MOODLE)
            : null;
        $moodleReady = $hasEffectiveAccess     && $moodle instanceof MoodleProvisioningReference
                                               && data_get($provisioning, 'moodle.status') === ProvisioningOutcomeStatusEnum::SUCCESS->value
                                               && $this->confirmedAccess->allowsEntry($enrollment, ProvisioningProviderEnum::MOODLE, $moodleWindow);
        $spotPlayerReady = $hasEffectiveAccess
            && data_get($provisioning, 'spotplayer.status') === ProvisioningOutcomeStatusEnum::SUCCESS->value
            && ($isHistorical ? $hasHistoricalSpotPlayer : $spotPlayer instanceof SpotPlayerProvisioningReference);

        return match ($deliveryMethod) {
            DeliveryMethodEnum::LIVE_SESSION_NILIROOM => new DeliveryAccessData(
                type: $deliveryMethod->value,
                access: $access,
                session_label: 'کلاس آنلاین',
                join_url_path: $this->joinUrlPath($enrollment),
                is_ready: filled(data_get($details, 'nili_room_id')) && $hasEffectiveAccess,
            ),
            DeliveryMethodEnum::LIVE_SESSION_SKYROOM => new DeliveryAccessData(
                type: $deliveryMethod->value,
                access: $access,
                session_label: 'کلاس آنلاین',
                join_url_path: $this->joinUrlPath($enrollment),
                is_ready: data_get($provisioning, 'skyroom.status') === ProvisioningOutcomeStatusEnum::SUCCESS->value
                    && $hasEffectiveAccess,
            ),
            DeliveryMethodEnum::LMS_MOODLE => new DeliveryAccessData(
                type: $deliveryMethod->value,
                access: $access,
                confirmed_access: $this->confirmedWindowData($moodleWindow),
                course_url: $moodleReady ? $moodle->course_url : null,
                completed: (bool) data_get($provisioning, 'moodle.sync.completed', false),
                course_grade: $resultsLocked ? null : data_get($provisioning, 'moodle.sync.course_grade'),
                is_ready: $moodleReady,
            ),
            // LMS Eight readiness and its course URL are read from the canonical
            // provider outcome and the typed reference the adapter stores. The
            // results block comes from the throttled progress sync, so a missing
            // sync or an outage only nulls that block.
            DeliveryMethodEnum::LMS_EIGHT => $this->buildLmsEightAccess(
                $enrollment,
                $resultsLocked,
                $access,
                $hasEffectiveAccess,
            ),
            DeliveryMethodEnum::VIDEO_PLATFORM_SPOTPLAYER => new DeliveryAccessData(
                type: $deliveryMethod->value,
                access: $access,
                license_key: $spotPlayerReady ? $spotPlayerLicenseKey : null,
                player_url: $spotPlayerReady ? $spotPlayerUrl : null,
                is_ready: $spotPlayerReady,
            ),
            DeliveryMethodEnum::IN_PERSON => new DeliveryAccessData(
                type: $deliveryMethod->value,
                access: $access,
                address: data_get($details, 'address'),
                map_url: data_get($details, 'map_url'),
                is_ready: filled(data_get($details, 'address')) && $hasEffectiveAccess,
            ),
            DeliveryMethodEnum::DIRECT_DOWNLOAD => new DeliveryAccessData(
                type: $deliveryMethod->value,
                access: $access,
                is_ready: $hasEffectiveAccess,
            ),
            default => new DeliveryAccessData(type: $deliveryMethod->value, access: $access, is_ready: false),
        };
    }

    /**
     * The LMS Eight results block. The sync job writes it on a throttle, so it
     * can be absent while the rest of the enrollment is perfectly readable.
     */
    private function buildLmsEightAccess(
        Enrollment $enrollment,
        bool $resultsLocked,
        AccessWindowData $access,
        bool $hasEffectiveAccess,
    ): DeliveryAccessData {
        $provisioning = $enrollment->provisioning_data['providers'] ?? [];
        $sync         = data_get($provisioning, 'lms_eight.sync');
        // Course Results redaction applies to the whole results block, not only
        // the grade: completion, progress and modules are results too.
        $sync      = $resultsLocked ? null : (is_array($sync) ? $sync : null);
        $reference = LmsEightProvisioningReference::fromEnrollment($enrollment);
        $confirmed = $this->confirmedAccess->handle($enrollment, ProvisioningProviderEnum::LMS_EIGHT);
        $hasGrant  = data_get($provisioning, 'lms_eight.status') === ProvisioningOutcomeStatusEnum::SUCCESS->value;
        $ready     = $hasEffectiveAccess
                            && $reference !== null
                            && $hasGrant
                            && $this->confirmedAccess->allowsEntry($enrollment, ProvisioningProviderEnum::LMS_EIGHT, $confirmed);
        $courseUrl = $ready && $reference->course_url !== null
                            && LmsEightHostPolicy::allowsLearningLink($reference->course_url)
            ? $reference->course_url
            : null;
        $completed = $sync !== null && array_key_exists('completed', $sync)
            ? (bool) $sync['completed']
            : null;

        return new DeliveryAccessData(
            type: DeliveryMethodEnum::LMS_EIGHT->value,
            access: $access,
            confirmed_access: $this->confirmedWindowData($confirmed),
            course_url: $courseUrl,
            completed: $completed,
            course_grade: $this->formatLmsEightGrade($sync),
            modules: $this->buildLmsEightModules($sync, $ready),
            progress_percent: $sync !== null
                ? NumberHelper::nullableFloat($sync['progress_percent'] ?? null)
                : null,
            is_ready: $ready,
        );
    }

    /**
     * The provider returns a float percentage, while the panel contract keeps
     * `course_grade` as a string. Format it deliberately: a null grade must
     * stay null instead of being cast to "0".
     */
    private function formatLmsEightGrade(?array $sync): ?string
    {
        $grade = $sync !== null ? NumberHelper::nullableFloat($sync['course_grade'] ?? null) : null;
        if ($grade === null) {
            return null;
        }

        $formatted = mb_rtrim(mb_rtrim(number_format($grade, 2, '.', ''), '0'), '.');

        return $formatted === '' ? '0' : $formatted;
    }

    /**
     * @return DataCollection<int, EnrollmentModuleProgressData>|null
     */
    private function buildLmsEightModules(?array $sync, bool $canEnter): ?DataCollection
    {
        $modules = $sync !== null ? ($sync['modules'] ?? null) : null;
        if (! is_array($modules)) {
            return null;
        }

        $items = collect($modules)
            ->filter(fn (mixed $module): bool => is_array($module))
            ->map(fn (array $module): EnrollmentModuleProgressData => new EnrollmentModuleProgressData(
                id: (string) ($module['id'] ?? ''),
                type: (string) ($module['type'] ?? ''),
                title: (string) ($module['title'] ?? ''),
                status: (string) ($module['status'] ?? ''),
                progress_percent: NumberHelper::nullableFloat($module['progress_percent'] ?? null),
                grade_percent: NumberHelper::nullableFloat($module['grade_percent'] ?? null),
                url: $canEnter && is_string($module['url'] ?? null) && LmsEightHostPolicy::allowsLearningLink($module['url'])
                    ? $module['url']
                    : null,
            ))
            ->values()->all();

        return new DataCollection(EnrollmentModuleProgressData::class, $items);
    }

    private function buildAccessWindow(Enrollment $enrollment): AccessWindowData
    {
        $window = $this->resolveAccessWindow($enrollment);
        if ($window !== null) {
            return AccessWindowData::forBoundaries($window->start, $window->end);
        }

        // An impossible window must not break the panel: fall back to the
        // staff-set dates so support can see and correct them.
        return AccessWindowData::forBoundaries(
            $enrollment->access_start_date?->toImmutable(),
            $enrollment->access_end_date?->toImmutable(),
        );
    }

    private function confirmedWindowData(?AccessWindow $window): ?AccessWindowData
    {
        return $window === null ? null : AccessWindowData::forBoundaries(
            $window->start?->setTimezone(AccessWindowResolver::TIMEZONE),
            $window->end?->setTimezone(AccessWindowResolver::TIMEZONE),
        );
    }

    /**
     * The stored reference rebuilt as its provider type, or null when the
     * provider has not stored a complete reference yet. Callers check the type
     * before reading provider-specific fields.
     */
    private function storedReference(
        Enrollment $enrollment,
        ProvisioningProviderEnum $provider
    ): ?ProvisioningReference {
        $data = data_get($enrollment->provisioning_data, "providers.{$provider->value}.data");
        if (! is_array($data) || $data === []) {
            return null;
        }

        try {
            return ProvisioningReferenceFactory::fromArray($provider, $data);
        } catch (InvalidArgumentException) {
            // A reference that cannot be rebuilt is not a granted access record;
            // the provider-specific fields stay empty instead of guessing.
            return null;
        }
    }

    /**
     * Path of the student join endpoint for a live-session enrollment.
     */
    private function joinUrlPath(Enrollment $enrollment): string
    {
        return route('api.v1.shop.student.seminars.join', ['enrollment' => $enrollment->uuid], absolute: false);
    }
}
