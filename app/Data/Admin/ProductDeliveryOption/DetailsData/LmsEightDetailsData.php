<?php

declare(strict_types=1);

namespace App\Data\Admin\ProductDeliveryOption\DetailsData;

use App\Contracts\DeliveryOptionDetailDataContract;

/**
 * LMS Eight delivery details.
 *
 * The provider API is not available yet, so the course reference is stored
 * locally and becomes the enrollment payload once the adapter is implemented.
 * Field names mirror the Moodle details so the provisioning adapter can read
 * the same shape when it lands.
 */
final class LmsEightDetailsData extends BaseDeliveryOptionDetailData implements DeliveryOptionDetailDataContract
{
    public function __construct(
        public int $lms_course_id,
        public ?int $activity_id,
    ) {}
}
