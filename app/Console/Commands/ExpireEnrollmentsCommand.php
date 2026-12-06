<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\EnrollmentStatusEnum;
use App\Models\Enrollment;
use App\Services\Enrollment\EnrollmentAccessState;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Persists the expiry the read path already derives.
 *
 * Only stored active rows whose derived window has passed are flipped; an
 * unlimited window (a start, no end) never expires, and cancelled, suspended
 * or revocation-in-progress rows are left to their own lifecycle.
 */
final class ExpireEnrollmentsCommand extends Command
{
    protected $signature = 'enrollments:expire-access {--limit=1000 : Maximum enrollments to expire in one run}';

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

            $expired += (int) $this->expireIfStillEligible($enrollment->id, $accessState);
        }

        $this->info("Expired {$expired} enrollment(s).");

        return self::SUCCESS;
    }

    private function expireIfStillEligible(int $enrollmentId, EnrollmentAccessState $accessState): bool
    {
        return DB::transaction(function () use ($enrollmentId, $accessState): bool {
            $current = Enrollment::query()->lockForUpdate()->find($enrollmentId);
            if ($current === null
                || $current->enrollment_status !== EnrollmentStatusEnum::ACTIVE
                || $current->revocation_status !== null) {
                return false;
            }

            // Duration can affect the decision when no explicit end is stored.
            if ($current->access_start_date !== null && $current->access_end_date === null) {
                $current->setRelation('productDeliveryOption', $current->productDeliveryOption()->sharedLock()->first());
            }

            if ($accessState->status($current) !== EnrollmentStatusEnum::EXPIRED) {
                return false;
            }

            return $current->update(['enrollment_status' => EnrollmentStatusEnum::EXPIRED]);
        }, attempts: 3);
    }
}
