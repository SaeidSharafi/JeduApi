<?php

declare(strict_types=1);

namespace App\Data\Admin\ProductDeliveryOption\DetailsData;

use App\Contracts\DeliveryOptionDetailDataContract;
use App\Data\Casts\AdvancedDateTimeInterfaceCast;
use App\Data\Transformer\AdvancedDateTimeInterfaceTransformer;
use Hekmatinasser\Verta\Verta;
use Spatie\LaravelData\Attributes\WithCast;
use Spatie\LaravelData\Attributes\WithTransformer;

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
        #[WithCast(AdvancedDateTimeInterfaceCast::class), WithTransformer(AdvancedDateTimeInterfaceTransformer::class, 'Y-m-d')]
        public ?Verta $enrollment_start_date,
        #[WithCast(AdvancedDateTimeInterfaceCast::class), WithTransformer(AdvancedDateTimeInterfaceTransformer::class, 'Y-m-d')]
        public ?Verta $enrollment_end_date,
    ) {}
}
