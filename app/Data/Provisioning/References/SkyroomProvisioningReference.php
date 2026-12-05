<?php

declare(strict_types=1);

namespace App\Data\Provisioning\References;

use App\Contracts\Provisioning\ProvisioningReference;
use App\Data\Provisioning\References\Concerns\ReadsReferenceFields;

final readonly class SkyroomProvisioningReference implements ProvisioningReference
{
    use ReadsReferenceFields;

    public function __construct(
        public int $room_id,
        public ?int $skyroom_user_id = null,
    ) {}

    public static function fromArray(array $data): static
    {
        return new self(
            room_id: self::requiredInt($data, 'room_id'),
            skyroom_user_id: self::optionalInt($data, 'skyroom_user_id'),
        );
    }

    public function toArray(): array
    {
        return [
            'room_id'         => $this->room_id,
            'skyroom_user_id' => $this->skyroom_user_id,
        ];
    }
}
