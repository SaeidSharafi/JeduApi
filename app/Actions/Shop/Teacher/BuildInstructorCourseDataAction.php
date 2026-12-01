<?php

declare(strict_types=1);

namespace App\Actions\Shop\Teacher;

use App\Data\Shop\Teacher\InstructorCourseData;
use App\Data\Shop\Teacher\InstructorNameData;
use App\Enums\InstructorCourseDeliveryMethodEnum;
use App\Enums\InstructorCourseSourceEnum;
use App\Enums\InstructorCourseStatusEnum;
use App\Enums\MediaTagEnum;
use App\Enums\Product\ProductableEnum;
use App\Models\ProductDeliveryOption;
use Carbon\CarbonImmutable;
use Spatie\LaravelData\DataCollection;
use Throwable;

/**
 * Builds the shared instructor course header from the two possible sources.
 *
 * The same header is returned by the list, the course detail, and the
 * grades/attendance pages. IMS is authoritative for a linked course; Shop data
 * supplies the product page, image, term and delivery option.
 */
final readonly class BuildInstructorCourseDataAction
{
    public function __construct(
        private BuildInstructorCourseCapabilitiesAction $buildCapabilities,
    ) {}

    /**
     * @param  array<string, mixed>|null  $imsCourse
     */
    public function handle(
        ?ProductDeliveryOption $productDeliveryOption,
        ?array $imsCourse,
        bool $imsAvailable,
    ): InstructorCourseData {
        $source = match (true) {
            $productDeliveryOption !== null && $imsCourse !== null => InstructorCourseSourceEnum::SHOP_IMS,
            $productDeliveryOption !== null                        => InstructorCourseSourceEnum::SHOP,
            default                                                => InstructorCourseSourceEnum::IMS,
        };

        $code   = $this->code($productDeliveryOption, $imsCourse);
        $status = $this->status($productDeliveryOption, $imsCourse);

        return new InstructorCourseData(
            id: $code ?? (string) $productDeliveryOption?->uuid,
            title: $this->title($productDeliveryOption, $imsCourse),
            status: $status->value,
            code: $code,
            term: $this->term($productDeliveryOption, $imsCourse),
            start_date: $this->startDate($productDeliveryOption, $imsCourse),
            end_date: $this->endDate($imsCourse),
            delivery_method: $this->deliveryMethod($productDeliveryOption, $imsCourse),
            thumbnail_url: $this->thumbnailUrl($productDeliveryOption),
            source: $source->value,
            public_url: $this->publicUrl($productDeliveryOption),
            students_count: $this->studentsCount($productDeliveryOption, $imsCourse),
            instructors: $this->instructors($productDeliveryOption, $imsCourse),
            capacity: $this->capacity($productDeliveryOption, $imsCourse),
            capabilities: $this->buildCapabilities->handle(
                $productDeliveryOption,
                $imsCourse,
                $imsAvailable,
                $code,
                $status,
            ),
            product_delivery_option_uuid: $productDeliveryOption?->uuid,
        );
    }

    /**
     * Whether the course belongs in the `current` period filter.
     *
     * @param  array<string, mixed>|null  $imsCourse
     */
    public function isCurrent(?ProductDeliveryOption $productDeliveryOption, ?array $imsCourse): bool
    {
        if ($imsCourse !== null) {
            return (bool) ($imsCourse['is_current'] ?? false);
        }

        if ($productDeliveryOption === null) {
            return false;
        }

        $availableTo = $productDeliveryOption->available_to;

        if ($availableTo !== null && $availableTo->copy()->startOfDay()->lessThan(now()->startOfDay())) {
            return false;
        }

        $startDate = $this->stringOrNull(data_get($productDeliveryOption->details_json, 'start_date'));

        if ($startDate === null) {
            return true;
        }

        try {
            return CarbonImmutable::parse($startDate)->startOfDay()
                ->lessThanOrEqualTo(now()->startOfDay());
        } catch (Throwable) {
            return true;
        }
    }

    /**
     * Sortable Gregorian start date; the public header stays Jalali.
     *
     * @param  array<string, mixed>|null  $imsCourse
     */
    public function startSort(?ProductDeliveryOption $productDeliveryOption, ?array $imsCourse): ?string
    {
        $raw = $imsCourse['start_date'] ?? null;

        if (! is_string($raw) || $raw === '') {
            $raw = data_get($productDeliveryOption?->details_json, 'start_date');
        }

        if (! is_string($raw) || $raw === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($raw)->toDateString();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  array<string, mixed>|null  $imsCourse
     */
    private function code(?ProductDeliveryOption $productDeliveryOption, ?array $imsCourse): ?string
    {
        return $this->stringOrNull($imsCourse['code'] ?? null)
            ?? $this->stringOrNull($productDeliveryOption?->ims_course_code);
    }

    /**
     * @param  array<string, mixed>|null  $imsCourse
     */
    private function title(?ProductDeliveryOption $productDeliveryOption, ?array $imsCourse): string
    {
        return $this->stringOrNull($imsCourse['name'] ?? null)
            ?? (string) $productDeliveryOption?->product?->name;
    }

    /**
     * @param  array<string, mixed>|null  $imsCourse
     */
    private function term(?ProductDeliveryOption $productDeliveryOption, ?array $imsCourse): ?string
    {
        return $this->stringOrNull($imsCourse['term'] ?? null)
            ?? $this->stringOrNull($productDeliveryOption?->product?->term?->name);
    }

    /**
     * @param  array<string, mixed>|null  $imsCourse
     */
    private function startDate(?ProductDeliveryOption $productDeliveryOption, ?array $imsCourse): ?string
    {
        $raw = $this->stringOrNull($imsCourse['start_date'] ?? null)
            ?? $this->stringOrNull(data_get($productDeliveryOption?->details_json, 'start_date'));

        return $this->toJalaliDate($raw);
    }

    /**
     * @param  array<string, mixed>|null  $imsCourse
     */
    private function endDate(?array $imsCourse): ?string
    {
        return $this->toJalaliDate($this->stringOrNull($imsCourse['end_date'] ?? null));
    }

    /**
     * @param  array<string, mixed>|null  $imsCourse
     */
    private function deliveryMethod(?ProductDeliveryOption $productDeliveryOption, ?array $imsCourse): ?string
    {
        if ($productDeliveryOption !== null) {
            return InstructorCourseDeliveryMethodEnum::fromShopMethod($productDeliveryOption->delivery_method)?->value;
        }

        return InstructorCourseDeliveryMethodEnum::fromImsMode(
            $this->stringOrNull($imsCourse['delivery_mode'] ?? null),
        )?->value;
    }

    private function thumbnailUrl(?ProductDeliveryOption $productDeliveryOption): ?string
    {
        $media = $productDeliveryOption?->product?->productable?->getAllMedia() ?? [];
        $cover = $media[MediaTagEnum::COVER->value][0]                          ?? null;

        if (! is_array($cover)) {
            return null;
        }

        return $this->stringOrNull($cover['url'] ?? null)
            ?? $this->stringOrNull($cover['thumbnail'] ?? null);
    }

    private function publicUrl(?ProductDeliveryOption $productDeliveryOption): ?string
    {
        $product = $productDeliveryOption?->product;

        if ($product === null || $product->slug === null) {
            return null;
        }

        if ($product->productable_type !== ProductableEnum::COURSE->value) {
            return null;
        }

        $base = mb_rtrim((string) config('storefront.public_url', ''), '/');

        return $base !== '' ? $base.'/courses/'.$product->slug : null;
    }

    /**
     * @param  array<string, mixed>|null  $imsCourse
     */
    private function studentsCount(
        ?ProductDeliveryOption $productDeliveryOption,
        ?array $imsCourse,
    ): ?int {
        if ($imsCourse !== null && array_key_exists('students_count', $imsCourse) && $imsCourse['students_count'] !== null) {
            return (int) $imsCourse['students_count'];
        }

        if ($productDeliveryOption !== null) {
            return (int) $productDeliveryOption->enrolled_count;
        }

        return null;
    }

    /**
     * @param  array<string, mixed>|null  $imsCourse
     * @return DataCollection<int, InstructorNameData>
     */
    private function instructors(
        ?ProductDeliveryOption $productDeliveryOption,
        ?array $imsCourse,
    ): DataCollection {
        $names = [];

        if ($productDeliveryOption !== null) {
            foreach ($productDeliveryOption->teachers as $teacher) {
                $name = mb_trim($teacher->first_name.' '.$teacher->last_name);

                if ($name !== '') {
                    $names[] = $name;
                }
            }
        }

        if ($names === [] && is_array($imsCourse['instructors'] ?? null)) {
            foreach ($imsCourse['instructors'] as $instructor) {
                $name = $this->stringOrNull(data_get($instructor, 'name'));

                if ($name !== null) {
                    $names[] = $name;
                }
            }
        }

        return new DataCollection(
            InstructorNameData::class,
            array_map(static fn (string $name): InstructorNameData => new InstructorNameData($name), $names),
        );
    }

    /**
     * @param  array<string, mixed>|null  $imsCourse
     */
    private function capacity(?ProductDeliveryOption $productDeliveryOption, ?array $imsCourse): ?int
    {
        if ($imsCourse !== null && null !== ($imsCourse['capacity'] ?? null)) {
            return (int) $imsCourse['capacity'];
        }

        return $productDeliveryOption?->capacity !== null
            ? (int) $productDeliveryOption->capacity
            : null;
    }

    /**
     * @param  array<string, mixed>|null  $imsCourse
     */
    private function status(
        ?ProductDeliveryOption $productDeliveryOption,
        ?array $imsCourse,
    ): InstructorCourseStatusEnum {
        if ($imsCourse !== null) {
            return match ($this->stringOrNull($imsCourse['lifecycle'] ?? null)) {
                'in_progress'      => InstructorCourseStatusEnum::ACTIVE,
                'completed'        => InstructorCourseStatusEnum::COMPLETED,
                'archived'         => InstructorCourseStatusEnum::ARCHIVED,
                'pre_registration' => InstructorCourseStatusEnum::SCHEDULED,
                default            => $this->shopStatus($productDeliveryOption),
            };
        }

        return $this->shopStatus($productDeliveryOption);
    }

    private function shopStatus(?ProductDeliveryOption $productDeliveryOption): InstructorCourseStatusEnum
    {
        return match ($productDeliveryOption?->product?->status?->value) {
            'draft'     => InstructorCourseStatusEnum::DRAFT,
            'scheduled' => InstructorCourseStatusEnum::SCHEDULED,
            'archived'  => InstructorCourseStatusEnum::ARCHIVED,
            default     => $this->publishedShopStatus($productDeliveryOption),
        };
    }

    private function publishedShopStatus(?ProductDeliveryOption $productDeliveryOption): InstructorCourseStatusEnum
    {
        if ($productDeliveryOption === null) {
            return InstructorCourseStatusEnum::SCHEDULED;
        }

        $startDate = $this->stringOrNull(data_get($productDeliveryOption->details_json, 'start_date'));

        if ($startDate !== null) {
            try {
                if (CarbonImmutable::parse($startDate)->startOfDay()->greaterThan(now()->startOfDay())) {
                    return InstructorCourseStatusEnum::SCHEDULED;
                }
            } catch (Throwable) {
                // Fall through to the availability window.
            }
        }

        $availableTo = $productDeliveryOption->available_to;

        if ($availableTo !== null && $availableTo->copy()->startOfDay()->lessThan(now()->startOfDay())) {
            return InstructorCourseStatusEnum::COMPLETED;
        }

        return InstructorCourseStatusEnum::ACTIVE;
    }

    private function toJalaliDate(?string $date): ?string
    {
        if ($date === null) {
            return null;
        }

        try {
            return verta($date)->formatDate();
        } catch (Throwable) {
            return null;
        }
    }

    private function stringOrNull(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
