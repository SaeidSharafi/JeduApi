<?php

declare(strict_types=1);

namespace App\Data\Shop\Vendor;

use App\Models\Vendor;
use Spatie\LaravelData\Data;

final class VendorCardData extends Data
{
    public function __construct(
        public int $id,
        public string $name,
        public ?string $logo_url,
    ) {}

    public static function fromModel(Vendor $vendor): self
    {
        return new self(
            id: $vendor->id,
            name: $vendor->name,
            logo_url: $vendor->logo_url,
        );
    }
}
