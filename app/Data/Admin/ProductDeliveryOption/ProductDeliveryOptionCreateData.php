<?php

declare(strict_types=1);

namespace App\Data\Admin\ProductDeliveryOption;

use App\Actions\Admin\ProductDeliveryOption\GetDeliveryDetailsValidationRulesAction;
use App\Enums\Content\PublicationStatusEnum;
use App\Enums\Product\DeliveryMethodEnum;
use App\Enums\Product\FulfillmentTypeEnum;
use App\Enums\Product\ProductableEnum;
use App\Models\Product;
use App\Rules\ProductDeliveryOptionCheckRule;
use App\Rules\ValidNormalizedJalaliDateRule;
use Illuminate\Validation\Rule;
use Spatie\LaravelData\Attributes\MapInputName;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Support\Validation\ValidationContext;

final class ProductDeliveryOptionCreateData extends Data
{
    public function __construct(
        public string $name,
        public ?string $short_label = null,
        public int $sort_order = 0,
        public bool $is_recommended = false,
        public ?string $fulfillment_type = null,
        public ?string $delivery_method = null,
        public int $price = 0,
        public array $teachers = [],
        public string $status = 'draft',
        #[MapInputName('details')]
        public array $details_json = [],
        public bool $is_prepayment_available = false,
        public ?int $capacity = null,
        public ?int $prepayment_amount = null,
        public bool $is_featured = false,
        public ?int $featured_price = null,
        public ?string $featured_price_start_date = null,
        public ?string $featured_price_end_date = null,
        public ?string $registration_start_date = null,
        public ?string $registration_end_date = null,
        public ?string $available_from = null,
        public ?string $available_to = null,
        public ?int $access_days = null,
        public bool $survey_required = true,
        public ?string $survey_url = null,
        public ?string $sku = null,
        public array $components = [],
    ) {}

    public static function prepareForPipeline(array $properties): array
    {
        return ProductDeliveryOptionDateNormalizer::normalize($properties);
    }

    /**
     * Shared bundle rules re-used across Create and Update.
     *
     * @return array<string, array<int, mixed>>
     */
    public static function bundleRules(): array
    {
        return [
            'details'                                 => ['present', 'array', 'size:0'],
            'teachers'                                => ['prohibited'],
            'is_prepayment_available'                 => ['prohibited'],
            'prepayment_amount'                       => ['prohibited'],
            'is_featured'                             => ['prohibited'],
            'featured_price'                          => ['prohibited'],
            'featured_price_start_date'               => ['prohibited'],
            'featured_price_end_date'                 => ['prohibited'],
            'components'                              => ['required', 'array', 'min:1', 'max:'.config('products.bundles.max_components', 30)],
            'components.*.product_delivery_option_id' => ['required', 'integer'],
            'components.*.allocation'                 => ['required', 'integer', 'min:0'],
            'components.*.quantity'                   => ['nullable', 'integer', 'in:1'],
        ];
    }

    /**
     * Bundle composition rules as exposed to the generated API docs.
     *
     * During docs generation there is no route-bound product, so the Bundle
     * branch of rules() is unreachable and the composition fields would
     * otherwise be documented as a bare "prohibited" string field.
     *
     * @return array<string, array<int, mixed>>
     */
    public static function bundleCompositionRules(): array
    {
        $rules = self::bundleRules();

        return [
            'components'                              => ['array', 'max:'.config('products.bundles.max_components', 30)],
            'components.*.product_delivery_option_id' => $rules['components.*.product_delivery_option_id'],
            'components.*.allocation'                 => $rules['components.*.allocation'],
            'components.*.quantity'                   => $rules['components.*.quantity'],
        ];
    }

    /**
     * Define the validation rules for the data.
     *
     * @return array<string, array<int,mixed>>
     */
    public static function rules(?ValidationContext $context = null): array
    {
        $isBundle     = self::isBundleProduct();
        $routeProduct = request()->route('product');
        $surveyRules  = self::surveyConfigurationRules(
            $routeProduct instanceof Product ? $routeProduct->productable_type : null,
        );

        $baseRules = [
            'name'                      => ['required', 'string', 'max:255'],
            'short_label'               => ['sometimes', 'nullable', 'string', 'max:20'],
            'sort_order'                => ['sometimes', 'integer', 'min:0'],
            'is_recommended'            => ['sometimes', 'boolean'],
            'sku'                       => ['nullable', 'alpha_dash', 'max:255'],
            'price'                     => ['required', 'integer', 'min:0'],
            'capacity'                  => ['nullable', 'integer', 'min:0'],
            'status'                    => ['required', 'string', Rule::enum(PublicationStatusEnum::class)],
            'is_featured'               => ['required', 'boolean'],
            'featured_price'            => ['nullable', 'integer', 'min:0'],
            'featured_price_start_date' => ['bail', 'nullable', new ValidNormalizedJalaliDateRule, 'date_format:Y-m-d H:i:s'],
            'featured_price_end_date'   => [
                'bail', 'nullable', new ValidNormalizedJalaliDateRule, 'date_format:Y-m-d H:i:s',
                'after_or_equal:featured_price_start_date',
            ],
            'registration_start_date' => ['bail', 'nullable', new ValidNormalizedJalaliDateRule, 'date_format:Y-m-d'],
            'registration_end_date'   => [
                'bail', 'nullable', new ValidNormalizedJalaliDateRule, 'date_format:Y-m-d',
                'after_or_equal:registration_start_date',
            ],
            'available_from' => ['bail', 'nullable', new ValidNormalizedJalaliDateRule, 'date_format:Y-m-d'],
            'available_to'   => [
                'bail', 'nullable', new ValidNormalizedJalaliDateRule, 'date_format:Y-m-d',
                'after_or_equal:available_from',
            ],
            'access_days' => ['nullable', 'integer', 'min:1'],
        ];

        if ($isBundle) {
            $bundleRules = array_merge(self::bundleRules(), [
                'fulfillment_type' => ['prohibited'],
                'delivery_method'  => ['prohibited'],
            ]);

            return array_merge($baseRules, $surveyRules, $bundleRules, ProductDeliveryOptionDateNormalizer::rules());
        }

        $nonBundleRules = [
            'fulfillment_type' => ['required', 'bail', 'string', Rule::enum(FulfillmentTypeEnum::class)],
            'delivery_method'  => [
                'required', 'bail', 'string', Rule::enum(DeliveryMethodEnum::class),
                new ProductDeliveryOptionCheckRule(),
            ],
            'is_prepayment_available'       => ['required', 'boolean'],
            'prepayment_amount'             => ['required_if:is_prepayment_available,true', 'nullable', 'integer', 'min:0'],
            'teachers'                      => ['required', 'array'],
            'teachers.*'                    => ['required', 'integer', 'exists:teachers,id'],
            'components'                    => ['prohibited'],
            'details'                       => ['present', 'array'],
            'details.ims_course_code'       => ['nullable', 'string'],
            'details.schedule_days'         => ['nullable', 'array'],
            'details.duration'              => ['sometimes', 'integer', 'min:1'],
            'details.moodle_quiz_course_id' => ['nullable', 'integer'],
        ];

        $detailsRules = app(GetDeliveryDetailsValidationRulesAction::class)->handle(
            $context?->payload['fulfillment_type'] ?? null,
            $context?->payload['delivery_method']  ?? null,
            $context?->payload['details']          ?? null
        );

        $rules = array_merge($baseRules, $surveyRules, $nonBundleRules, $detailsRules, ProductDeliveryOptionDateNormalizer::rules());

        if (isGeneratingScribeDocs()) {
            // Scribe extracts the docs without a bound route, so the Bundle
            // branch above is never reached and its composition fields must be
            // documented explicitly.
            $rules = array_merge($rules, self::bundleCompositionRules());
        }

        return $rules;
    }

    public static function withValidator(\Illuminate\Contracts\Validation\Validator $validator): void
    {
        $validator->after(function ($validator): void {});
    }

    public static function isBundleProduct(): bool
    {
        $product = request()->route('product');

        return $product instanceof Product && $product->productable_type === 'bundle';
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function surveyConfigurationRules(?string $productableType): array
    {
        if ($productableType !== null && ! (ProductableEnum::tryFrom($productableType)?->supportsEnrollmentSurvey() ?? false)) {
            return [
                'survey_required' => ['missing'],
                'survey_url'      => ['missing'],
            ];
        }

        return [
            'survey_required' => ['sometimes', 'boolean'],
            'survey_url'      => ['nullable', 'url', 'max:2048'],
        ];
    }

    public static function attributes(...$args): array
    {
        return [
            'name'                      => __('validation.attributes.product_delivery_option.name'),
            'short_label'               => __('validation.attributes.product_delivery_option.short_label'),
            'sort_order'                => __('validation.attributes.product_delivery_option.sort_order'),
            'is_recommended'            => __('validation.attributes.product_delivery_option.is_recommended'),
            'sku'                       => __('validation.attributes.product_delivery_option.sku'),
            'fulfillment_type'          => __('validation.attributes.product_delivery_option.fulfillment_type'),
            'delivery_method'           => __('validation.attributes.product_delivery_option.delivery_method'),
            'price'                     => __('validation.attributes.product_delivery_option.price'),
            'capacity'                  => __('validation.attributes.product_delivery_option.capacity'),
            'status'                    => __('validation.attributes.product_delivery_option.status'),
            'is_prepayment_available'   => __('validation.attributes.product_delivery_option.is_prepayment_available'),
            'prepayment_amount'         => __('validation.attributes.product_delivery_option.prepayment_amount'),
            'details'                   => __('validation.attributes.product_delivery_option.details_json'),
            'details.venue'             => __('validation.attributes.details.venue'),
            'details.includes'          => __('validation.attributes.details.includes'),
            'details.includes.*'        => __('validation.attributes.details.includes'),
            'is_featured'               => __('validation.attributes.product_delivery_option.is_featured'),
            'featured_price'            => __('validation.attributes.product_delivery_option.featured_price'),
            'featured_price_start_date' => __('validation.attributes.product_delivery_option.featured_price_start_date'),
            'featured_price_end_date'   => __('validation.attributes.product_delivery_option.featured_price_end_date'),
            'registration_start_date'   => __('validation.attributes.product_delivery_option.registration_start_date'),
            'registration_end_date'     => __('validation.attributes.product_delivery_option.registration_end_date'),
            'available_from'            => __('validation.attributes.product_delivery_option.available_from'),
            'available_to'              => __('validation.attributes.product_delivery_option.available_to'),
            'access_days'               => __('validation.attributes.product_delivery_option.access_days'),
            'survey_required'           => __('validation.attributes.product_delivery_option.survey_required'),
            'survey_url'                => __('validation.attributes.product_delivery_option.survey_url'),
            'teachers'                  => __('validation.attributes.product_delivery_option.teachers'),
            'teachers.*'                => __('validation.attributes.product_delivery_option.teacher_id'),
        ];
    }

    public static function messages(...$args): array
    {
        return [
            'details.array' => __('validation.custom.product_delivery_option.details_json.array'),
        ];
    }

    /**
     * @codeCoverageIgnore
     *
     * @return array<string, array<string, mixed>>
     */
    public function bodyParameters(): array
    {
        return [
            'name' => [
                'description' => 'Human-readable label for this delivery option, shown to students (e.g. "Online Live - Spring Term").',
                'required'    => true,
                'example'     => 'Online Live Session - Spring 1404',
            ],
            'short_label' => [
                'description' => 'Optional short presentation label, limited to 20 characters.',
                'required'    => false,
                'example'     => 'Early access',
            ],
            'sort_order' => [
                'description' => 'Non-negative ordering position among delivery options.',
                'required'    => false,
                'example'     => 10,
            ],
            'is_recommended' => [
                'description' => 'Whether this delivery option is the product recommendation. Recommending it clears the previous recommendation.',
                'required'    => false,
                'example'     => false,
            ],
            'sku' => [
                'description' => 'Optional unique SKU. Auto-generated from delivery method + term if omitted. Use alpha-dash characters only.',
                'required'    => false,
                'example'     => 'LIVE-SKY-1404-SPRING',
            ],
            'fulfillment_type' => [
                'description' => 'Broad fulfillment category. Must match the delivery_method you choose. Prohibited for bundle products. Allowed values: `digital`, `online_service`, `offline_service`, `in_person_service`.',
                'required'    => true,
                'example'     => 'online_service',
            ],
            'delivery_method' => [
                'description' => 'Specific delivery mechanism. Prohibited for bundle products. Must belong to the chosen `fulfillment_type`:
- `digital` → `direct_download`
- `online_service` → `lms_moodle`, `lms_eight`, `live_session_niliroom`, `live_session_skyroom`
- `offline_service` → `video_platform_spotplayer`, `lms_eight`
- `in_person_service` → `in_person`

Each value determines which `details.*` fields are required.',
                'required' => true,
                'example'  => 'live_session_skyroom',
            ],
            'price' => [
                'description' => 'Full price in Rials (smallest currency unit). Use 0 for free options.',
                'required'    => true,
                'example'     => 5000000,
            ],
            'capacity' => [
                'description' => 'Maximum number of enrollments allowed. Null means unlimited.',
                'required'    => false,
                'example'     => 50,
            ],
            'status' => [
                'description' => 'Publication status controlling visibility in the shop. Allowed: `draft`, `published`, `archived`.',
                'required'    => true,
                'example'     => 'draft',
            ],
            'is_prepayment_available' => [
                'description' => 'Whether students can reserve a seat by paying a partial amount upfront. Requires `prepayment_amount` when true. Prohibited for bundle products.',
                'required'    => true,
                'example'     => false,
            ],
            'prepayment_amount' => [
                'description' => 'Partial payment amount in Rials required to reserve a seat. Only relevant when `is_prepayment_available` is true. Prohibited for bundle products.',
                'required'    => false,
                'example'     => 1000000,
            ],
            'is_featured' => [
                'description' => 'Marks this option as featured, enabling a promotional discounted price display. Requires `featured_price` and optionally date bounds. Prohibited for bundle products.',
                'required'    => true,
                'example'     => false,
            ],
            'featured_price' => [
                'description' => 'Discounted price to display when `is_featured` is true. Must be less than `price`. Prohibited for bundle products.',
                'required'    => false,
                'example'     => 4500000,
            ],
            'featured_price_start_date' => [
                'description' => 'Jalali datetime (Y-m-d H:i:s) when the featured price becomes active. Null means immediately. Prohibited for bundle products.',
                'required'    => false,
                'example'     => '1404-06-15 00:00:00',
            ],
            'featured_price_end_date' => [
                'description' => 'Jalali datetime (Y-m-d H:i:s) when the featured price expires. Must be after `featured_price_start_date`. Prohibited for bundle products.',
                'required'    => false,
                'example'     => '1404-07-15 23:59:59',
            ],
            'registration_start_date' => [
                'description' => 'Jalali date (Y-m-d) when students can start purchasing this option. Null means open immediately.',
                'required'    => false,
                'example'     => '1404-06-01',
            ],
            'registration_end_date' => [
                'description' => 'Jalali date (Y-m-d) after which purchases are no longer accepted. Must be after `registration_start_date`.',
                'required'    => false,
                'example'     => '1404-06-30',
            ],
            'available_from' => [
                'description' => 'Jalali date (Y-m-d) when enrolled students gain access to the content.',
                'required'    => false,
                'example'     => '1404-06-15',
            ],
            'available_to' => [
                'description' => 'Jalali date (Y-m-d) when student access expires. Must be after `available_from`.',
                'required'    => false,
                'example'     => '1404-12-31',
            ],
            'access_days' => [
                'description' => 'Rolling access window in days starting from the enrollment date. Overrides `available_to` for per-student expiry. E.g. 90 means access for 90 days after purchase.',
                'required'    => false,
                'example'     => 90,
            ],
            'survey_required' => [
                'description' => 'Whether Course and Seminar enrollments on this delivery option must complete the enrollment survey before viewing results. Defaults to true for eligible products. Omit both survey fields for Bundle and Digital Asset products; explicitly sending either field is rejected.',
                'required'    => false,
                'example'     => true,
            ],
            'survey_url' => [
                'description' => 'Optional survey URL for this delivery option. A required survey without a URL keeps course results locked while it is being prepared. Omit both survey fields for Bundle and Digital Asset products; explicitly sending either field is rejected.',
                'required'    => false,
                'example'     => 'https://survey.example.com/course-feedback',
            ],
            'teachers' => [
                'description' => 'Array of teacher IDs to associate with this delivery option. Send an empty array if no teachers.',
                'required'    => true,
                'example'     => [1, 2],
            ],
            'teachers.*' => [
                'description' => 'A valid teacher ID (must exist in the teachers table).',
                'required'    => true,
                'example'     => 1,
            ],

            // ── bundle composition (Bundle products only) ─────────────────────
            'components' => [
                'description' => 'Bundle products only. Fixed set of component Product Delivery Options sold by this Bundle option. Prohibited for non-bundle products.',
                'required'    => false,
                'example'     => [
                    ['product_delivery_option_id' => 12, 'allocation' => 900000, 'quantity' => 1],
                ],
            ],
            'components.*.product_delivery_option_id' => [
                'description' => 'Bundle products only. ID of the component Product Delivery Option. Each component may appear only once, and components cannot themselves be Bundles.',
                'required'    => true,
                'example'     => 12,
            ],
            'components.*.allocation' => [
                'description' => 'Bundle products only. Amount of the component base price allocated to it, in Rials. May be 0 but never above the component base price.',
                'required'    => true,
                'example'     => 900000,
            ],
            'components.*.quantity' => [
                'description' => 'Bundle products only. Component quantity. Must be 1.',
                'required'    => false,
                'example'     => 1,
            ],

            // ── details object ────────────────────────────────────────────────
            'details' => [
                'description' => 'Delivery-method-specific configuration object. Must always be sent. `ims_course_code`, `start_date`, `schedule_days` and `duration` are accepted for every delivery method; the remaining fields depend on the `delivery_method`.',
                'required'    => true,
                'example'     => [
                    'ims_course_code'          => 'COURSE-001',
                    'start_date'               => '1404-06-15',
                    'schedule_days'            => ['sat', 'sun'],
                    'duration'                 => 24,
                    'room_id'                  => 42,
                    'planned_duration_minutes' => 90,
                    'admin_notes'              => 'اتاق پشتیبان: room-id 43',
                    'moodle_quiz_course_id'    => 145,
                ],
            ],

            // ── shared details fields (every delivery method) ─────────────────
            'details.ims_course_code' => [
                'description' => 'Accepted for every delivery method. IMS LTI course code used for external integrations. Optional.',
                'required'    => false,
                'example'     => 'COURSE-001',
            ],
            'details.start_date' => [
                'description' => 'Accepted for every delivery method. Informational session start date in Jalali format (Y-m-d). Does not control access — use `available_from` for access control.',
                'required'    => false,
                'example'     => '1404-06-15',
            ],
            'details.venue' => [
                'description' => 'Optional shared venue label for every delivery method. For in-person options, the address is used when this is omitted.',
                'required'    => false,
                'example'     => 'Main auditorium',
            ],
            'details.includes' => [
                'description' => 'Optional list of items included with this delivery option.',
                'required'    => false,
                'example'     => ['Workbook', 'Recording'],
            ],
            'details.includes.*' => [
                'description' => 'One included item label.',
                'required'    => false,
                'example'     => 'Workbook',
            ],
            'details.schedule_days' => [
                'description' => 'Accepted for every delivery method. Days of the week when sessions are held. Informational only.',
                'required'    => false,
                'example'     => ['sat', 'sun'],
            ],
            'details.duration' => [
                'description' => 'Accepted for every delivery method. Total course duration in hours. Informational only.',
                'required'    => false,
                'example'     => 24,
            ],
            'details.moodle_quiz_course_id' => [
                'description' => 'For `live_session_niliroom`, `live_session_skyroom`, `video_platform_spotplayer` and `in_person`; not available for `lms_moodle`, `lms_eight` or `direct_download`. Moodle course ID used exclusively for the quiz section shown in the student\'s course page. When set, the system provisions a separate Moodle enrollment just for quizzes, independent of the primary delivery method.',
                'required'    => false,
                'example'     => 145,
            ],

            // ── lms_moodle ────────────────────────────────────────────────────
            'details.moodle_course_id' => [
                'description' => 'For `lms_moodle` (**required**). The Moodle course ID students will be enrolled into.',
                'required'    => false,
                'example'     => 120,
            ],
            'details.activity_id' => [
                'description' => 'For `lms_moodle`. Moodle activity/module ID to track for completion. Optional.',
                'required'    => false,
                'example'     => 5,
            ],
            'details.enrollment_start_date' => [
                'description' => 'For `lms_moodle`. Jalali date (Y-m-d) when the Moodle enrollment becomes active.',
                'required'    => false,
                'example'     => '1404-06-15',
            ],
            'details.enrollment_end_date' => [
                'description' => 'For `lms_moodle`. Jalali date (Y-m-d) when the Moodle enrollment expires.',
                'required'    => false,
                'example'     => '1404-12-31',
            ],

            // ── lms_eight ─────────────────────────────────────────────────────
            'details.lms_course_id' => [
                'description' => 'For `lms_eight` (**required**). The LMS Eight course ID students are enrolled into. Accepted under both `online_service` and `offline_service`; provisioning stays pending until the provider API is connected.',
                'required'    => false,
                'example'     => 88,
            ],

            // ── direct_download ───────────────────────────────────────────────
            'details.max_downloads' => [
                'description' => 'For `direct_download` (**required**). How many times a student can download the file.',
                'required'    => false,
                'example'     => 5,
            ],

            // ── in_person ─────────────────────────────────────────────────────
            'details.address' => [
                'description' => 'For `in_person` (**required**). Full physical address of the venue.',
                'required'    => false,
                'example'     => 'سالن اصلی، خیابان ولیعصر',
            ],
            'details.map_url' => [
                'description' => 'For `in_person`. Google Maps or similar URL to the venue location.',
                'required'    => false,
                'example'     => 'https://maps.google.com/?q=35.6892,51.3890',
            ],
            'details.additional_info' => [
                'description' => 'For `in_person`. Extra instructions or notes shown to enrolled students.',
                'required'    => false,
                'example'     => 'لطفاً لپ‌تاپ همراه داشته باشید',
            ],

            // ── video_platform_spotplayer ─────────────────────────────────────
            'details.spot_id' => [
                'description' => 'For `video_platform_spotplayer` (**required**). The SpotPlayer content/course ID used to generate student license keys.',
                'required'    => false,
                'example'     => 'SP-COURSE-001',
            ],
            'details.updated_at' => [
                'description' => 'For `video_platform_spotplayer`. Jalali date (Y-m-d) of the last content update. Informational.',
                'required'    => false,
                'example'     => '1405-01-01',
            ],

            // ── live_session_skyroom ──────────────────────────────────────────
            'details.room_id' => [
                'description' => 'For `live_session_skyroom` (**required**). Numeric ID of the Skyroom room, as shown on the Skyroom admin panel. Rooms must be pre-created on the panel — this ID is used to provision student access and generate join URLs.',
                'required'    => false,
                'example'     => 42,
            ],
            'details.planned_duration_minutes' => [
                'description' => 'For `live_session_skyroom`. Expected session length in minutes. Informational;',
                'required'    => false,
                'example'     => 90,
            ],

            // ── live_session_niliroom ──────────────────────────────────────────────
            'details.nili_room_id' => [
                'description' => 'For `live_session_niliroom`. Public ID of the Niliroom room the session runs in. Rooms are created manually in the Niliroom panel — the API never creates them. Required for the teacher and student Niliroom join flows.',
                'required'    => false,
                'example'     => '01J8ZQ4W6M9K3T7YB2C5NDRHXF',
            ],

            // ── shared: live_session_niliroom + live_session_skyroom ───────────────
            'details.admin_notes' => [
                'description' => 'For `live_session_niliroom` or `live_session_skyroom`. Internal admin notes about this session setup. Not visible to students.',
                'required'    => false,
                'example'     => 'Backup room: room-id 43',
            ],
        ];
    }
}
