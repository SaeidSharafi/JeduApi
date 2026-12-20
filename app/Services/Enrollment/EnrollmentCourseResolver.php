<?php

declare(strict_types=1);

namespace App\Services\Enrollment;

use App\Enums\Product\DeliveryMethodEnum;
use App\Enums\Product\FulfillmentTypeEnum;
use App\Exceptions\InvalidEnrollmentCourseSourceException;
use App\Models\Enrollment;
use App\Models\OrderItem;
use App\Models\ProductDeliveryOption;

/**
 * Resolves the one course identity and purchase facts an Enrollment exposes,
 * regardless of whether the course is still in the live catalog.
 */
final readonly class EnrollmentCourseResolver
{
    public function resolve(Enrollment $enrollment): ResolvedEnrollmentCourse
    {
        $orderItem         = $enrollment->orderItem;
        $hasDeliveryOption = $this->hasCatalogBackedSource($enrollment);

        if ($hasDeliveryOption) {
            $deliveryOption = $enrollment->productDeliveryOption;
            if (! $deliveryOption instanceof ProductDeliveryOption) {
                throw new InvalidEnrollmentCourseSourceException('Enrollment delivery option could not be resolved.');
            }

            return ResolvedEnrollmentCourse::fromDeliveryOption($deliveryOption, $orderItem);
        }

        $snapshot    = $orderItem?->product_data_snapshot_json;
        $savedCourse = is_array($snapshot) ? ($snapshot['historical_course'] ?? null) : null;
        if (! is_array($savedCourse)) {
            throw new InvalidEnrollmentCourseSourceException();
        }

        return ResolvedEnrollmentCourse::fromSavedPurchase(
            $this->savedFacts($savedCourse),
            $orderItem,
        );
    }

    public function hasCatalogBackedSource(Enrollment $enrollment): bool
    {
        $hasDeliveryOption = $enrollment->product_delivery_option_id !== null;

        if ($hasDeliveryOption === $this->hasSavedCourse($enrollment->orderItem)) {
            throw new InvalidEnrollmentCourseSourceException();
        }

        return $hasDeliveryOption;
    }

    private function hasSavedCourse(?OrderItem $orderItem): bool
    {
        $snapshot = $orderItem?->product_data_snapshot_json;

        return is_array($snapshot) && is_array($snapshot['historical_course'] ?? null);
    }

    /**
     * Normalize the saved purchase snapshot into the facts the read model
     * exposes. No raw snapshot array escapes this boundary.
     *
     * @param  array<string, mixed>  $course
     * @return array{
     *     name: string,
     *     short_name: ?string,
     *     uuid: string,
     *     price: int,
     *     delivery_method: DeliveryMethodEnum,
     *     fulfillment_type: FulfillmentTypeEnum,
     *     details_json: array<string, mixed>
     * }
     */
    private function savedFacts(array $course): array
    {
        $name = $course['name'] ?? null;
        if (! is_string($name) || mb_trim($name) === '') {
            throw new InvalidEnrollmentCourseSourceException('Historical enrollment course is missing a name.');
        }

        $uuid = $course['uuid'] ?? null;
        if (! is_string($uuid) || mb_trim($uuid) === '') {
            throw new InvalidEnrollmentCourseSourceException('Historical enrollment course is missing a UUID.');
        }

        $shortName = $course['short_name'] ?? null;
        if ($shortName !== null && ! is_string($shortName)) {
            throw new InvalidEnrollmentCourseSourceException('Historical enrollment course short name is invalid.');
        }

        $deliveryMethod = DeliveryMethodEnum::tryFrom((string) ($course['delivery_method'] ?? ''));
        if (! $deliveryMethod instanceof DeliveryMethodEnum) {
            throw new InvalidEnrollmentCourseSourceException('Historical enrollment course has an invalid delivery method.');
        }

        $fulfillmentType = FulfillmentTypeEnum::tryFrom((string) ($course['fulfillment_type'] ?? ''));
        if (! $fulfillmentType instanceof FulfillmentTypeEnum) {
            throw new InvalidEnrollmentCourseSourceException('Historical enrollment course has an invalid fulfillment type.');
        }

        $price = $course['price'] ?? null;
        if (! is_numeric($price)) {
            throw new InvalidEnrollmentCourseSourceException('Historical enrollment course is missing a price.');
        }

        $details = $course['details_json'] ?? null;
        if (! is_array($details)) {
            throw new InvalidEnrollmentCourseSourceException('Historical enrollment course is missing purchase details.');
        }

        return [
            'name'             => $name,
            'short_name'       => $shortName,
            'uuid'             => $uuid,
            'price'            => (int) $price,
            'delivery_method'  => $deliveryMethod,
            'fulfillment_type' => $fulfillmentType,
            'details_json'     => $details,
        ];
    }
}
