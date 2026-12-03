<?php

declare(strict_types=1);

namespace App\Data\Admin\Seminar;

use App\Data\Casts\NormalizeOutcomes;
use App\Data\Casts\SanitizeRichText;
use App\Data\Casts\SanitizeRichTextArray;
use App\Enums\Content\PublicationStatusEnum;
use App\Enums\Content\RichTextLevelEnum;
use App\Enums\CourseDifficultyLevelEnum;
use App\Rules\DigitalAssetIsAttachableRule;
use App\Traits\ValidatesMetaTags;
use Illuminate\Database\Query\Builder;
use Illuminate\Validation\Rule;
use Spatie\LaravelData\Attributes\WithCast;
use Spatie\LaravelData\Casts\EnumCast;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Optional;

final class CreateSeminarData extends Data
{
    use ValidatesMetaTags;

    public function __construct(
        public string $full_name,
        public string $short_name,
        public ?string $subtitle,
        public ?string $slug,
        #[WithCast(EnumCast::class)]
        public PublicationStatusEnum $status,
        #[WithCast(EnumCast::class)]
        public CourseDifficultyLevelEnum $difficulty_level,
        public bool $provides_certificate,
        #[WithCast(SanitizeRichText::class, RichTextLevelEnum::COMPACT)]
        public string $description,
        #[WithCast(SanitizeRichText::class, RichTextLevelEnum::COMPACT)]
        public ?string $curriculum_summary_text,
        public ?array $outcomes_json,
        #[WithCast(SanitizeRichText::class, RichTextLevelEnum::COMPACT)]
        public ?string $target_audience,
        #[WithCast(SanitizeRichText::class, RichTextLevelEnum::COMPACT)]
        public ?string $prerequisites,
        public ?string $promo_video_external_url,
        public ?string $estimated_duration_desc,
        #[WithCast(SanitizeRichTextArray::class, 'answer', RichTextLevelEnum::COMPACT)]
        public ?array $faq,
        public ?string $keywords,
        public ?string $meta_title,
        public ?string $meta_description,
        public ?string $meta_keywords,
        public array $categories,
        public array $digital_assets,
        public ?array $curriculum = null,
        public array $media = [],
        #[WithCast(NormalizeOutcomes::class)]
        public array|null|Optional $outcomes = new Optional(),
    ) {}

    public static function rules(): array
    {
        return array_merge([
            'full_name'  => ['required', 'string', 'max:255'],
            'short_name' => ['required', 'string', 'max:255'],
            'subtitle'   => ['nullable', 'string', 'max:255'],
            'slug'       => [
                'required',
                'string',
                'alpha_dash',
                'max:191',
                Rule::unique('seminars', 'slug')->where(function (Builder $query) {
                    $seminar = request()->route()->parameter('seminar');
                    if ($seminar && $seminar->id) {
                        $query->whereNot('id', $seminar->id);
                    }

                    return $query;
                }),
            ],
            'status'                                  => ['required', Rule::enum(PublicationStatusEnum::class)],
            'difficulty_level'                        => ['required', Rule::enum(CourseDifficultyLevelEnum::class)],
            'provides_certificate'                    => ['required', 'boolean'],
            'description'                             => ['required', 'string'],
            'curriculum_summary_text'                 => ['nullable', 'string'],
            'curriculum'                              => ['nullable', 'array', 'max:30'],
            'curriculum.*'                            => ['required', 'array:title,lessons'],
            'curriculum.*.title'                      => ['required', 'string', 'max:150'],
            'curriculum.*.lessons'                    => ['required', 'array', 'max:60'],
            'curriculum.*.lessons.*'                  => ['required', 'array:title,duration_minutes,is_preview'],
            'curriculum.*.lessons.*.title'            => ['required', 'string', 'max:150'],
            'curriculum.*.lessons.*.duration_minutes' => ['sometimes', 'nullable', 'integer', 'between:1,1440'],
            'curriculum.*.lessons.*.is_preview'       => ['sometimes', 'boolean'],

            'outcomes_json'            => ['required', 'array'],
            'outcomes'                 => ['sometimes', 'nullable', 'array'],
            'target_audience'          => ['nullable', 'string'],
            'prerequisites'            => ['nullable', 'string'],
            'promo_video_external_url' => ['nullable', 'url'],
            'estimated_duration_desc'  => ['nullable', 'string'],
            'faq'                      => ['nullable', 'array'],
            'faq.*.question'           => ['required', 'string', 'max:255'],
            'faq.*.answer'             => ['required', 'string', 'max:1000'],
            'keywords'                 => ['nullable', 'string'],
            'categories'               => ['required', 'array'],
            'categories.*'             => ['required', 'integer', 'exists:categories,id'],
            'digital_assets'           => ['present', 'array', new DigitalAssetIsAttachableRule()],
            'media'                    => ['required', 'array'],
            'media.gallery'            => ['nullable', 'array'],
            'media.cover'              => ['required', 'array'],
            'media.video'              => ['nullable', 'array'],
            'media.cover.*'            => ['required', 'integer', 'exists:media,id'],
            'media.gallery.*'          => ['nullable', 'integer', 'exists:media,id'],
            'media.video.*'            => ['nullable', 'integer', 'exists:media,id'],
        ],
            self::metaTagValidationRules()
        );
    }

    /**
     * @codeCoverageIgnore
     *
     * @return array<string, string>
     */
    public static function attributes(...$args): array
    {
        return [
            'difficulty_level'         => __('validation.attributes.seminar.difficulty_level'),
            'provides_certificate'     => __('validation.attributes.seminar.provides_certificate'),
            'outcomes_json'            => __('validation.attributes.seminar.outcomes_json'),
            'curriculum'               => __('validation.attributes.seminar.curriculum'),
            'target_audience'          => __('validation.attributes.seminar.target_audience'),
            'prerequisites'            => __('validation.attributes.seminar.prerequisites'),
            'promo_video_external_url' => __('validation.attributes.seminar.promo_video_external_url'),
            'estimated_duration_desc'  => __('validation.attributes.seminar.estimated_duration_desc'),
            'faq'                      => __('validation.attributes.seminar.faq'),
            'keywords'                 => __('validation.attributes.seminar.keywords'),
        ];
    }

    /**
     * @codeCoverageIgnore
     *
     * @return array<string, string>
     */
    public static function messages(): array
    {
        return [
            'faq.*.question.required' => __('validation.custom.seminar.faq.question.required'),
            'faq.*.answer.required'   => __('validation.custom.seminar.faq.answer.required'),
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
            'slug' => [
                'description' => 'Slug of the course',
                'example'     => 'course-slug',
            ],
            'full_name' => [
                'description' => 'Full name of the course',
                'example'     => 'Full Course Name',
            ],
            'short_name' => [
                'description' => 'Short name of the course',
                'example'     => 'Short Course Name',
            ],
            'subtitle' => [
                'description' => 'Subtitle of the course',
                'example'     => 'This is a subtitle for the course',
            ],
            'status' => [
                'description' => 'Publication status of the course',
                'example'     => 'published',
            ],
            'difficulty_level' => [
                'description' => 'Difficulty level of the course',
                'example'     => CourseDifficultyLevelEnum::BEGINNER->value,
            ],
            'provides_certificate' => [
                'description' => 'Indicates if the course provides a certificate upon completion',
                'example'     => true,
            ],
            'description' => [
                'description' => 'Detailed description of the course. HTML; sanitized on save.',
                'example'     => 'This is a detailed description of the course.',
            ],
            'curriculum_summary_text' => [
                'description' => 'Summary of the course curriculum. HTML; sanitized on save.',
                'example'     => 'This course covers the following topics...',
            ],
            'curriculum'                              => ['description' => 'Ordered chapters and lessons.', 'example' => [['title' => 'Chapter', 'lessons' => [['title' => 'Lesson']]]]],
            'curriculum.*.title'                      => ['description' => 'Chapter title, up to 150 characters.'],
            'curriculum.*.lessons'                    => ['description' => 'Up to 60 lessons in order.'],
            'curriculum.*.lessons.*.title'            => ['description' => 'Lesson title, up to 150 characters.'],
            'curriculum.*.lessons.*.duration_minutes' => ['description' => 'Optional lesson duration from 1 to 1440 minutes.'],
            'curriculum.*.lessons.*.is_preview'       => ['description' => 'Optional preview flag.'],
            'outcomes_json'                           => [
                'description' => 'Learning objectives of the course',
                'example'     => 'By the end of this course, you will be able to...',
            ],
            'outcomes' => [
                'description' => 'Learning outcomes. Accepts a string list or supported legacy outcomes object; stored as a canonical list.',
                'example'     => ['Learn a concept', 'Apply it'],
            ],
            'target_audience' => [
                'description' => 'Target audience for the course. HTML; sanitized on save.',
                'example'     => 'This course is designed for...',
            ],
            'prerequisites' => [
                'description' => 'Prerequisites for the course. HTML; sanitized on save.',
                'example'     => 'Before taking this course, you should have...',
            ],
            'promo_video_external_url' => [
                'description' => 'External URL for the promotional video of the course',
                'example'     => 'https://example.com/promo-video',
            ],
            'estimated_duration_desc' => [
                'description' => 'Estimated duration of the course in a human-readable format',
                'example'     => 'Approximately 3 hours',
            ],
            'faq' => [
                'description' => 'Frequently Asked Questions for the course',
                'example'     => [
                    ['question' => 'What is the course about?', 'answer' => 'This course covers...'],
                    ['question' => 'Who is the instructor?', 'answer' => 'The instructor is...'],
                ],
            ],
            'faq.*.question' => [
                'description' => 'Question in the FAQ',
                'example'     => 'What is the course about?',
            ],
            'faq.*.answer' => [
                'description' => 'Answer to the FAQ question. HTML; sanitized on save.',
                'example'     => 'This course covers...',
            ],
            'keywords' => [
                'description' => 'Keywords for the course, used for SEO.',
                'example'     => 'keyword1, keyword2',
            ],
            'meta_title' => [
                'description' => 'The meta title for the digital asset, used for SEO.',
                'example'     => 'Digital Asset Meta Title',
            ],
            'meta_description' => [
                'description' => 'The meta description for the digital asset, used for SEO.',
                'example'     => 'This is a meta description for the digital asset.',
            ],
            'meta_keywords' => [
                'description' => 'Meta keywords for the digital asset, used for SEO.',
                'example'     => 'meta keyword1, meta keyword2',
            ],
            'categories' => [
                'description' => 'Array of category ids for the course',
                'example'     => [1, 2, 3],
            ],
            'categories.*' => [
                'description' => 'Array of category ids for the course',
                'example'     => 1,
            ],
            'digital_assets' => [
                'description' => 'Array of digital asset ids for the course',
                'example'     => [1, 2, 3],
            ],
            'digital_assets.*' => [
                'description' => 'Array of digital asset ids for the course',
                'example'     => 1,
            ],
            'media' => [
                'description' => 'Media of the course',
            ],
            'media.gallery' => [
                'description' => 'media ids for gallery',
                'example'     => [1, 2, 3],
            ],
            'media.cover' => [
                'description' => 'media ids for cover',
                'example'     => [1],
            ],
            'media.video' => [
                'description' => 'media ids for video',
                'example'     => [1],
            ],
            'media.cover.*' => [
                'description' => 'Array of media ids for cover',
                'example'     => 1,
            ],
            'media.gallery.*' => [
                'description' => 'Array of media ids for gallery',
                'example'     => 1,
            ],
            'media.video.*' => [
                'description' => 'Array of media ids for video',
                'example'     => 1,
            ],
        ];
    }
}
