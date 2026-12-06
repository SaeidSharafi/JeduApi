<?php

declare(strict_types=1);

namespace App\Services\Provisioning;

use App\Enums\AccessDriftDirectionEnum;

/**
 * The outcome of one reconciliation run.
 *
 * The array shape is deliberately free of timestamps and unordered sets so two
 * report-only runs over unchanged data produce byte-identical JSON.
 */
final readonly class AccessReconciliationResult
{
    /** @param list<AccessReconciliationEntry> $entries */
    public function __construct(
        public array $entries,
        public int $enrollmentsScanned,
        public ?string $provider,
        public bool $repair,
        public bool $truncated,
    ) {}

    /**
     * @return array{in_sync: int, drift: int, unknown: int, repaired: int}
     */
    public function counts(): array
    {
        $counts = [
            'in_sync'  => 0,
            'drift'    => 0,
            'unknown'  => 0,
            'repaired' => 0,
        ];

        foreach ($this->entries as $entry) {
            $counts[$entry->state()]++;

            if ($entry->repaired) {
                $counts['repaired']++;
            }
        }

        return $counts;
    }

    /**
     * @return array<string, int>
     */
    public function directionCounts(): array
    {
        $counts = [];
        foreach (AccessDriftDirectionEnum::cases() as $direction) {
            $counts[$direction->value] = 0;
        }

        foreach ($this->entries as $entry) {
            if ($entry->direction !== null) {
                $counts[$entry->direction->value]++;
            }
        }

        return $counts;
    }

    /**
     * @return array{
     *     provider: string|null,
     *     repair: bool,
     *     truncated: bool,
     *     summary: array{
     *         enrollments_scanned: int,
     *         providers_compared: int,
     *         in_sync: int,
     *         drift: int,
     *         unknown: int,
     *         repaired: int,
     *         directions: array<string, int>,
     *     },
     *     entries: list<array<string, mixed>>,
     * }
     */
    public function toArray(): array
    {
        $counts = $this->counts();

        return [
            'provider'  => $this->provider,
            'repair'    => $this->repair,
            'truncated' => $this->truncated,
            'summary'   => [
                'enrollments_scanned' => $this->enrollmentsScanned,
                'providers_compared'  => count($this->entries),
                'in_sync'             => $counts['in_sync'],
                'drift'               => $counts['drift'],
                'unknown'             => $counts['unknown'],
                'repaired'            => $counts['repaired'],
                'directions'          => $this->directionCounts(),
            ],
            'entries' => array_map(
                static fn (AccessReconciliationEntry $entry): array => $entry->toArray(),
                $this->entries,
            ),
        ];
    }
}
