<?php

declare(strict_types=1);

namespace App\Data\Admin\ProductDeliveryOption\DetailsData;

use App\Contracts\DeliveryOptionDetailDataContract;

/**
 * LMS Eight delivery details.
 *
 * The numeric course id is the provider's own course reference; the adapter
 * sends it as the `{course_id}` path segment when it grants access. `activity_id`
 * is accepted for parity with the Moodle details and is not part of the shop API
 * contract.
 */
final class LmsEightDetailsData extends BaseDeliveryOptionDetailData implements DeliveryOptionDetailDataContract
{
    public function __construct(
        public int $lms_course_id,
        public ?int $activity_id,
    ) {}
}
