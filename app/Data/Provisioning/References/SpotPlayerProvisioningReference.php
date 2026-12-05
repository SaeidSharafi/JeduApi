<?php

declare(strict_types=1);

namespace App\Data\Provisioning\References;

use App\Contracts\Provisioning\ProvisioningReference;
use App\Data\Provisioning\References\Concerns\ReadsReferenceFields;

final readonly class SpotPlayerProvisioningReference implements ProvisioningReference
{
    use ReadsReferenceFields;

    public function __construct(
        public string $spot_id,
        public string $license_key,
        public ?string $player_url = null,
    ) {}

    public static function fromArray(array $data): static
    {
        return new self(
            spot_id: self::requiredString($data, 'spot_id'),
            license_key: self::requiredString($data, 'license_key'),
            player_url: self::optionalString($data, 'player_url'),
        );
    }

    public function toArray(): array
    {
        return [
            'spot_id'     => $this->spot_id,
            'license_key' => $this->license_key,
            'player_url'  => $this->player_url,
        ];
    }
}
