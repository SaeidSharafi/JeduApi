<?php

declare(strict_types=1);

namespace App\Data\Shop\Product;

use Hekmatinasser\Verta\Verta;
use Spatie\LaravelData\Attributes\WithTransformer;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Transformers\DateTimeInterfaceTransformer;

final class DeliveryOptionDetailsData extends Data
{
    /**
     * @param  array<int, string>  $includes
     */
    public function __construct(
        #[WithTransformer(DateTimeInterfaceTransformer::class, format: 'Y-m-d')]
        public ?Verta $starts_at,
        public ?string $venue,
        public ?int $capacity,
        public ?int $access_duration_days,
        public array $includes,
    ) {}
}
