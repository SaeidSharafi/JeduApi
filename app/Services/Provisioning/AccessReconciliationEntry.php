<?php

declare(strict_types=1);

namespace App\Services\Provisioning;

use App\Enums\AccessDriftDirectionEnum;

/**
 * One provider/enrollment comparison in the access reconciliation report.
 *
 * `direction` is set only for real drift; `unknown` marks a comparison that
 * could not be decided (unreachable provider, unreadable grant, invalid
 * intended window) and must never carry a direction.
 */
final readonly class AccessReconciliationEntry
{
    public function __construct(
        public string $provider,
        public string $enrollmentUuid,
        public string $enrollmentStatus,
        public ?AccessWindow $intended,
        public ?AccessWindow $granted,
        public ?bool $allowsAccess,
        public ?AccessDriftDirectionEnum $direction,
        public bool $unknown,
        public bool $reachable,
        public bool $windowKnown,
        public bool $repairable,
        public bool $repaired = false,
        public ?string $note = null,
    ) {}

    public function state(): string
    {
        return match (true) {
            $this->unknown            => 'unknown',
            $this->direction !== null => 'drift',
            default                   => 'in_sync',
        };
    }

    /**
     * @return array{
     *     provider: string,
     *     enrollment_uuid: string,
     *     enrollment_status: string,
     *     intended: array{start: string|null, end: string|null}|null,
     *     granted: array{start: string|null, end: string|null}|null,
     *     provider_allows_access: bool|null,
     *     direction: string|null,
     *     state: string,
     *     reachable: bool,
     *     window_known: bool,
     *     repairable: bool,
     *     repaired: bool,
     *     note: string|null,
     * }
     */
    public function toArray(): array
    {
        return [
            'provider'               => $this->provider,
            'enrollment_uuid'        => $this->enrollmentUuid,
            'enrollment_status'      => $this->enrollmentStatus,
            'intended'               => $this->intended === null ? null : $this->window($this->intended),
            'granted'                => $this->granted  === null ? null : $this->window($this->granted),
            'provider_allows_access' => $this->allowsAccess,
            'direction'              => $this->direction?->value,
            'state'                  => $this->state(),
            'reachable'              => $this->reachable,
            'window_known'           => $this->windowKnown,
            'repairable'             => $this->repairable,
            'repaired'               => $this->repaired,
            'note'                   => $this->note,
        ];
    }

    /** @return array{start: string|null, end: string|null} */
    private function window(AccessWindow $window): array
    {
        return [
            'start' => $window->start?->toISOString(),
            'end'   => $window->end?->toISOString(),
        ];
    }
}
