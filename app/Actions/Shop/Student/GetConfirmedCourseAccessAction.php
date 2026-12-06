<?php

declare(strict_types=1);

namespace App\Actions\Shop\Student;

use App\Enums\ProvisioningProviderEnum;
use App\Exceptions\Integrations\UnrecoverableProvisioningException;
use App\Models\Enrollment;
use App\Services\Provisioning\AccessWindow;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;

final class GetConfirmedCourseAccessAction
{
    public function handle(Enrollment $enrollment, ProvisioningProviderEnum $provider): ?AccessWindow
    {
        $window = data_get($enrollment->provisioning_data, "providers.{$provider->value}.window");

        if (! is_array($window) || ! array_key_exists('start', $window) || ! array_key_exists('end', $window)) {
            return null;
        }

        try {
            return new AccessWindow($this->boundary($window['start']), $this->boundary($window['end']));
        } catch (InvalidFormatException|UnrecoverableProvisioningException) {
            return null;
        }
    }

    public function allowsEntry(Enrollment $enrollment, ProvisioningProviderEnum $provider, ?AccessWindow $window): bool
    {
        // Missing historical confirmation is distinct from a recorded, lapsed grant.
        if ($window === null) {
            return data_get($enrollment->provisioning_data, "providers.{$provider->value}.window") === null;
        }

        return ! ($window->start?->isFuture() ?? false) && ! ($window->end?->isPast() ?? false);
    }

    private function boundary(mixed $value): ?CarbonImmutable
    {
        if ($value === null) {
            return null;
        }

        if (! is_string($value) || mb_trim($value) === '') {
            throw new InvalidFormatException('Invalid recorded grant boundary.');
        }

        return CarbonImmutable::parse($value);
    }
}
