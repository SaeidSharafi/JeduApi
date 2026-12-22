<?php

declare(strict_types=1);

namespace App\Services\Enrollment;

use App\Data\Provisioning\References\SpotPlayerProvisioningReference;
use App\Enums\MediaTagEnum;
use App\Enums\Product\DeliveryMethodEnum;
use App\Enums\Product\FulfillmentTypeEnum;
use App\Enums\Product\ProductableEnum;
use App\Enums\ProvisioningOutcomeStatusEnum;
use App\Models\DigitalAsset;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductDeliveryOption;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * Uniform course facts for an enrollment. The source can be a live catalog
 * delivery option or the immutable purchase snapshot; consumers never need to
 * know which one produced the value.
 *
 * @phpstan-type SavedCourse array{
 *     name: string,
 *     short_name: ?string,
 *     uuid: string,
 *     price: int,
 *     delivery_method: DeliveryMethodEnum,
 *     fulfillment_type: FulfillmentTypeEnum,
 *     details_json: array<string, mixed>
 * }
 */
final readonly class ResolvedEnrollmentCourse
{
    /** @param SavedCourse|null $saved */
    private function __construct(
        private ?ProductDeliveryOption $deliveryOption,
        private ?OrderItem $purchase,
        private ?array $saved,
    ) {}

    public static function fromDeliveryOption(ProductDeliveryOption $deliveryOption, ?OrderItem $purchase = null): self
    {
        return new self($deliveryOption, $purchase, null);
    }

    /** @param SavedCourse $saved */
    public static function fromSavedPurchase(array $saved, ?OrderItem $purchase = null): self
    {
        return new self(null, $purchase, $saved);
    }

    public function isCatalogBacked(): bool
    {
        return $this->deliveryOption instanceof ProductDeliveryOption;
    }

    public function productId(): ?int
    {
        return $this->deliveryOption?->product?->id;
    }

    public function productName(): ?string
    {
        return $this->deliveryOption?->product->name ?? $this->saved['name'] ?? null;
    }

    /** @return array{name: string, slug: string}|null */
    public function category(): ?array
    {
        $product = $this->deliveryOption?->product;
        if (! $product instanceof Product || ! $product->relationLoaded('categories')) {
            return null;
        }

        $category = $product->categories->first(static fn ($category): bool => $category->parent_id === null);

        if ($category === null) {
            return null;
        }

        return [
            'name' => $category->name,
            'slug' => $category->slug,
        ];
    }

    public function productableType(): ?ProductableEnum
    {
        if (! $this->deliveryOption instanceof ProductDeliveryOption) {
            return ProductableEnum::COURSE;
        }

        return ProductableEnum::tryFrom((string) $this->deliveryOption->product?->productable_type);
    }

    public function productableName(): ?string
    {
        if (! $this->deliveryOption instanceof ProductDeliveryOption) {
            return $this->saved['name'] ?? null;
        }

        return $this->deliveryOption->product?->productable?->full_name;
    }

    public function productableId(): ?int
    {
        return $this->deliveryOption?->product?->productable_id;
    }

    public function deliveryOptionId(): ?int
    {
        return $this->deliveryOption?->id;
    }

    public function deliveryOptionName(): ?string
    {
        if ($this->deliveryOption instanceof ProductDeliveryOption) {
            return $this->deliveryOption->name;
        }

        return $this->savedDisplayName();
    }

    public function deliveryOptionSku(): ?string
    {
        return $this->deliveryOption?->sku;
    }

    public function purchaseName(): string
    {
        return $this->purchase->name ?? $this->productName() ?? '';
    }

    public function purchaseSku(): string
    {
        $sku = $this->purchase?->sku;

        return is_string($sku) && $sku !== '' ? $sku : ($this->deliveryOptionSku() ?? '');
    }

    public function purchaseDeliveryOptionName(): ?string
    {
        $snapshot = $this->purchase?->product_data_snapshot_json;
        if (is_array($snapshot)) {
            foreach (['pdo_name', 'name'] as $key) {
                $name = $snapshot[$key] ?? null;
                if (is_string($name) && $name !== '') {
                    return $name;
                }
            }
        }

        return $this->deliveryOptionName();
    }

    public function courseUuid(): ?string
    {
        return $this->deliveryOption->uuid ?? $this->saved['uuid'] ?? null;
    }

    public function productSlug(): ?string
    {
        if ($this->deliveryOption instanceof ProductDeliveryOption) {
            return $this->deliveryOption->product?->slug;
        }

        return $this->saved['uuid'] ?? null;
    }

    public function shortName(): ?string
    {
        return $this->deliveryOption?->product->short_name ?? $this->saved['short_name'] ?? null;
    }

    public function shortDescription(): ?string
    {
        return $this->deliveryOption?->product?->short_description;
    }

    public function vendorName(): ?string
    {
        return $this->deliveryOption?->product?->vendor?->name;
    }

    public function termName(): ?string
    {
        return $this->deliveryOption?->product?->term?->name;
    }

    public function price(): int
    {
        return $this->deliveryOption->price ?? $this->saved['price'] ?? 0;
    }

    public function prepaymentAmount(): ?int
    {
        if (! $this->deliveryOption instanceof ProductDeliveryOption
            || ! $this->deliveryOption->is_prepayment_available
        ) {
            return null;
        }

        return $this->deliveryOption->prepayment_amount;
    }

    public function isPrepaymentAvailable(): bool
    {
        return $this->deliveryOption->is_prepayment_available ?? false;
    }

    public function accessDays(): ?int
    {
        $accessDays = $this->deliveryOption?->access_days;

        return is_int($accessDays) ? $accessDays : null;
    }

    public function deliveryMethod(): ?DeliveryMethodEnum
    {
        return $this->deliveryOption->delivery_method ?? $this->saved['delivery_method'] ?? null;
    }

    public function fulfillmentType(): ?FulfillmentTypeEnum
    {
        return $this->deliveryOption->fulfillment_type ?? $this->saved['fulfillment_type'] ?? null;
    }

    public function status(): ?string
    {
        return $this->deliveryOption?->product?->status?->value;
    }

    /** @return array<string, mixed>|null */
    public function cover(): ?array
    {
        if (! $this->deliveryOption instanceof ProductDeliveryOption) {
            return null;
        }

        $media = $this->deliveryOption->product?->productable?->getAllMedia() ?? [];
        $cover = $media[MediaTagEnum::COVER->value][0]                        ?? null;

        if (! is_array($cover)) {
            return null;
        }

        return [
            'url'       => $cover['url']       ?? null,
            'thumbnail' => $cover['thumbnail'] ?? null,
            'alt'       => $cover['alt']       ?? null,
        ];
    }

    public function supportsReviews(): bool
    {
        return $this->isCatalogBacked();
    }

    public function supportsSurvey(): bool
    {
        if (! $this->isCatalogBacked()) {
            return false;
        }

        return $this->productableType()?->supportsEnrollmentSurvey() ?? false;
    }

    public function reviewableType(): ?string
    {
        if (! $this->deliveryOption instanceof ProductDeliveryOption) {
            return null;
        }

        return $this->deliveryOption->product?->productable?->getMorphClass();
    }

    public function reviewableId(): ?int
    {
        return $this->deliveryOption?->product?->productable?->id;
    }

    public function supportsCertificates(): bool
    {
        return $this->isCatalogBacked();
    }

    public function providesCertificate(): bool
    {
        if (! $this->supportsCertificates()) {
            return false;
        }

        return (bool) ($this->deliveryOption?->product?->productable->provides_certificate ?? false);
    }

    public function supportsFiles(): bool
    {
        return $this->isCatalogBacked();
    }

    /** @return Collection<int, DigitalAsset> */
    public function digitalAssets(): Collection
    {
        if (! $this->deliveryOption instanceof ProductDeliveryOption) {
            return collect();
        }

        $productable = $this->deliveryOption->product?->productable;
        if ($productable instanceof DigitalAsset) {
            return collect([$productable]);
        }

        if ($productable !== null && method_exists($productable, 'digitalAssets')) {
            $productable->loadMissing('digitalAssets');

            return collect($productable->digitalAssets ?? []);
        }

        return collect();
    }

    public function supportsTeachers(): bool
    {
        return $this->isCatalogBacked();
    }

    /** @return Collection<int, mixed> */
    public function teachers(): Collection
    {
        return $this->deliveryOption->teachers ?? collect();
    }

    public function supportsJoinUrl(): bool
    {
        return $this->isCatalogBacked();
    }

    public function supportsDeliveryAccess(): bool
    {
        return $this->isCatalogBacked() || in_array($this->deliveryMethod(), [
            DeliveryMethodEnum::LMS_MOODLE,
            DeliveryMethodEnum::VIDEO_PLATFORM_SPOTPLAYER,
        ], true);
    }

    public function imsCourseCode(): ?string
    {
        $value = $this->detail('ims_course_code');

        return is_scalar($value) && (string) $value !== '' ? (string) $value : null;
    }

    public function moodleCourseId(): ?int
    {
        $value = $this->detail('moodle_course_id');

        return is_numeric($value) ? (int) $value : null;
    }

    public function spotId(): ?string
    {
        $value = $this->detail('spot_id');

        return is_scalar($value) && (string) $value !== '' ? (string) $value : null;
    }

    public function niliRoomId(): ?string
    {
        $value = $this->detail('nili_room_id');

        return is_string($value) && mb_trim($value) !== '' ? mb_trim($value) : null;
    }

    public function address(): ?string
    {
        $value = $this->detail('address');

        return is_string($value) ? $value : null;
    }

    public function mapUrl(): ?string
    {
        $value = $this->detail('map_url');

        return is_string($value) ? $value : null;
    }

    /**
     * Provider outcomes for the shared SpotPlayer projection. The live
     * reference requires its normal license key; an archived purchase has no
     * key and must still expose only its license identifier and player URL.
     *
     * @param  array<string, mixed>  $outcome
     * @return array{license_key: ?string, player_url: ?string}|null
     */
    public function spotPlayerAccess(array $outcome): ?array
    {
        if (($outcome['status'] ?? null) !== ProvisioningOutcomeStatusEnum::SUCCESS->value) {
            return null;
        }

        $data = $outcome['data'] ?? null;
        if (! is_array($data)) {
            return null;
        }

        if ($this->isCatalogBacked()) {
            try {
                $reference = SpotPlayerProvisioningReference::fromArray($data);
            } catch (InvalidArgumentException) {
                return null;
            }

            return [
                'license_key' => $reference->license_key,
                'player_url'  => $reference->player_url,
            ];
        }

        $licenseId = $data['license_id'] ?? null;
        $playerUrl = $data['player_url'] ?? null;
        if (! is_string($licenseId) || $licenseId                            === ''
                                    || ! is_string($playerUrl) || $playerUrl === ''
        ) {
            return null;
        }

        return [
            'license_key' => null,
            'player_url'  => $playerUrl,
        ];
    }

    private function savedDisplayName(): ?string
    {
        $name = $this->saved['name'] ?? null;
        if (is_string($name) && $name !== '') {
            return $name;
        }

        return $this->saved['short_name'] ?? null;
    }

    private function detail(string $key): mixed
    {
        if ($this->deliveryOption instanceof ProductDeliveryOption) {
            return data_get($this->deliveryOption->details_json ?? [], $key);
        }

        return $this->saved['details_json'][$key] ?? null;
    }
}
