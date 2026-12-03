<?php

declare(strict_types=1);

namespace App\Data\Admin\ProductDeliveryOption\DetailsData;

use App\Contracts\DeliveryOptionDetailDataContract;
use App\Data\Casts\AdvancedDateTimeInterfaceCast;
use App\Data\Transformer\AdvancedDateTimeInterfaceTransformer;
use Hekmatinasser\Verta\Verta;
use Spatie\LaravelData\Attributes\Validation\ArrayType;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Nullable;
use Spatie\LaravelData\Attributes\Validation\StringType;
use Spatie\LaravelData\Attributes\WithCast;
use Spatie\LaravelData\Attributes\WithTransformer;
use Spatie\LaravelData\Data;

abstract class BaseDeliveryOptionDetailData extends Data implements DeliveryOptionDetailDataContract
{
    public ?string $ims_course_code = null;

    #[WithCast(AdvancedDateTimeInterfaceCast::class), WithTransformer(AdvancedDateTimeInterfaceTransformer::class, 'Y-m-d')]
    public ?Verta $start_date = null;

    public ?array $schedule_days = null;

    public ?int $duration = null;

    #[Nullable, StringType, Max(255)]
    public ?string $venue = null;

    /** @var array<int, string>|null */
    #[Nullable, ArrayType]
    public ?array $includes = null;
}
