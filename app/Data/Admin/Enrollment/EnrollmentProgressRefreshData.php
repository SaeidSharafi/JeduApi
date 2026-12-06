<?php

declare(strict_types=1);

namespace App\Data\Admin\Enrollment;

use App\Enums\ProvisioningProviderEnum;
use Spatie\LaravelData\Data;

final class EnrollmentProgressRefreshData extends Data
{
    public function __construct(
        public string $message,
        public ProvisioningProviderEnum $provider,
    ) {}
}
