<?php

declare(strict_types=1);

namespace App\Data\Admin\ProductDeliveryOption\DetailsData;

use App\Contracts\DeliveryOptionDetailDataContract;
use Spatie\LaravelData\Support\Validation\ValidationContext;

/**
 * LMS Eight delivery details.
 *
 * The course reference is either the provider's numeric id or its slug; the
 * API accepts both for the `{course_id}` path segment. `activity_id` is accepted
 * for parity with the Moodle details and is not part of the shop API contract.
 */
final class LmsEightDetailsData extends BaseDeliveryOptionDetailData implements DeliveryOptionDetailDataContract
{
    public function __construct(
        public int|string $lms_course_id,
        public ?int $activity_id,
    ) {}

    /**
     * Accept both the provider's numeric id and its slug. The union type alone
     * would infer a numeric rule, so the reference rule is stated explicitly.
     *
     * @return array<string, array<int, string>>
     */
    public static function rules(?ValidationContext $context = null): array
    {
        return [
            'lms_course_id' => [
                'required', 'max:100', 'regex:/\A(?:\d+|[A-Za-z0-9][A-Za-z0-9._~-]*)\z/',
            ],
        ];
    }
}
