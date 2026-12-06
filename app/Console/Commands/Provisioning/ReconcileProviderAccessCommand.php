<?php

declare(strict_types=1);

namespace App\Console\Commands\Provisioning;

use App\Enums\ProvisioningProviderEnum;
use App\Services\Enrollment\AccessWindowResolver;
use App\Services\Provisioning\AccessReconciliationEntry;
use App\Services\Provisioning\AccessReconciliationReport;
use App\Services\Provisioning\AccessReconciliationResult;
use App\Services\Provisioning\AccessWindow;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Reports whether provider access still matches what the shop intends.
 *
 * Read-only by default: it creates no attempts and never revokes or creates an
 * account. `--repair` queues the existing access-reconciliation attempt for
 * idempotent window drift only. Provider-side window bounds are not readable
 * (see AccessReconciliationReport), so drift is measured against the window
 * recorded at the last successful grant.
 */
final class ReconcileProviderAccessCommand extends Command
{
    protected $signature = 'provisioning:reconcile-access
        {--provider= : Provider key to inspect (moodle, lms_eight)}
        {--repair : Queue an idempotent re-grant for window drift}
        {--json : Print one stable JSON document instead of a table}
        {--limit=500 : Maximum number of enrollments to inspect}';

    protected $description = 'Report drift between intended and granted provider access without changing access';

    public function handle(AccessReconciliationReport $report): int
    {
        $providerName = $this->option('provider');
        $provider     = null;

        if (is_string($providerName) && $providerName !== '') {
            $provider = ProvisioningProviderEnum::tryFrom($providerName);

            if ($provider === null) {
                $this->error("Unknown provider [{$providerName}].");

                return self::FAILURE;
            }
        }

        try {
            $result = $report->run(
                provider: $provider,
                repair: (bool) $this->option('repair'),
                limit: (int) $this->option('limit'),
            );
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        if ((bool) $this->option('json')) {
            $this->line(json_encode(
                $result->toArray(),
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
            ));

            return self::SUCCESS;
        }

        if ($result->truncated) {
            $this->warn(sprintf(
                'Only the first %d enrollment(s) were inspected; rerun with a higher --limit to cover the rest.',
                $result->enrollmentsScanned,
            ));
        }

        $this->renderTable($result);
        $this->renderSummary($result);

        return self::SUCCESS;
    }

    private function renderTable(AccessReconciliationResult $result): void
    {
        $this->table(
            ['Enrollment', 'Provider', 'Status', 'Intended end', 'Granted end', 'Provider access', 'Direction', 'Action'],
            array_map(
                fn (AccessReconciliationEntry $entry): array => [
                    $entry->enrollmentUuid,
                    $entry->provider,
                    $entry->enrollmentStatus,
                    $this->formatWindowEnd($entry->intended, invalid: 'invalid window'),
                    $this->formatWindowEnd($entry->granted, invalid: 'not recorded'),
                    match ($entry->allowsAccess) {
                        true  => 'yes',
                        false => 'no',
                        null  => 'unknown',
                    },
                    $entry->direction?->value ?? ($entry->unknown ? 'unknown' : '-'),
                    $this->action($entry),
                ],
                $result->entries,
            ),
        );
    }

    private function renderSummary(AccessReconciliationResult $result): void
    {
        $counts = $result->counts();

        $this->newLine();
        $this->line(sprintf(
            'Scanned %d enrollment(s); compared %d provider grant(s).',
            $result->enrollmentsScanned,
            count($result->entries),
        ));
        $this->line(sprintf(
            'In sync: %d | Drift: %d | Unknown: %d | Repaired: %d',
            $counts['in_sync'],
            $counts['drift'],
            $counts['unknown'],
            $counts['repaired'],
        ));

        foreach ($result->directionCounts() as $direction => $count) {
            if ($count > 0) {
                $this->line(sprintf('  %s: %d', $direction, $count));
            }
        }

        $this->comment(
            'Provider-side window bounds are not readable; window drift is measured against the last locally recorded grant.'
        );
    }

    private function action(AccessReconciliationEntry $entry): string
    {
        if ($entry->repaired) {
            return 're-grant queued';
        }

        if ($entry->repairable) {
            return 'repairable';
        }

        return 'none';
    }

    private function formatWindowEnd(?AccessWindow $window, string $invalid): string
    {
        if ($window === null) {
            return $invalid;
        }

        if ($window->end === null) {
            return 'unlimited';
        }

        return $window->end->timezone(AccessWindowResolver::TIMEZONE)->format('Y-m-d H:i');
    }
}
