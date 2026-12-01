<?php

declare(strict_types=1);

namespace App\Data\Shop\Teacher;

use Spatie\LaravelData\Data;

final class InstructorNameData extends Data
{
    public function __construct(public string $name) {}
}
