<?php

declare(strict_types=1);

namespace App\Data\Casts;

use App\Helpers\OutcomesNormalizer;
use Spatie\LaravelData\Casts\Cast;
use Spatie\LaravelData\Support\Creation\CreationContext;
use Spatie\LaravelData\Support\DataProperty;

final readonly class NormalizeOutcomes implements Cast
{
    public function cast(DataProperty $property, mixed $value, array $properties, CreationContext $context): mixed
    {
        return OutcomesNormalizer::normalize($value);
    }
}
