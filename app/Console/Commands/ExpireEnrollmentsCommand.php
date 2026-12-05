<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\EnrollmentStatusEnum;
use App\Models\Enrollment;
use App\Services\Enrollment\EnrollmentAccessState;
use Illuminate\Console\Command;

/**
 * Persists the expiry the read path already derives.
 *
 * Only stored active rows whose derived window has passed are flipped; an
 * unlimited window (a start, no end) never expires, and cancelled, suspended
 * or revocation-in-progress rows are left to their own lifecycle.
 */
final class ExpireEnrollmentsCommand extends Command
{
    protected $signature = 'enrollments:expire-access {--limit=1000 : Maximum enrollments to inspect in one run}';

    protected $description = 'Move active enrollments whose access window has passed to expired';

    public function handle(EnrollmentAccessState $accessState): int
    {
        $limit   = max(1, (int) $this->option('limit'));
        $expired = 0;

        // The option bounds writes, not the scan: a page of still-valid rows
        // must never starve an expired row that follows it.
        foreach (Enrollment::query()
            ->where('enrollment_status', EnrollmentStatusEnum::ACTIVE->value)
            ->whereNull('revocation_status')
            ->with('productDeliveryOption')
            ->lazyById(500) as $enrollment) {
            if ($expired >= $limit) {
                break;
            }

            if ($accessState->status($enrollment) !== EnrollmentStatusEnum::EXPIRED) {
                continue;
            }

            $enrollment->update(['enrollment_status' => EnrollmentStatusEnum::EXPIRED]);
            $expired++;
        }

        $this->info("Expired {$expired} enrollment(s).");

        return self::SUCCESS;
    }
}
