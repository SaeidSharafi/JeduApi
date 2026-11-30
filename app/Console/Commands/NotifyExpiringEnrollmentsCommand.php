<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\EnrollmentStatusEnum;
use App\Models\Enrollment;
use App\Notifications\Customer\AccessExpiringNotification;
use Illuminate\Console\Command;

/**
 * Warns customers before their access ends, at 30 and 7 days.
 *
 * The notification's dedupe key includes `access_end_date` and the window, so a
 * daily run sends once per window and a renewal (new end date) notifies again.
 */
final class NotifyExpiringEnrollmentsCommand extends Command
{
    protected $signature = 'enrollments:notify-expiring {--days=30,7 : Comma-separated day windows}';

    protected $description = 'Notify customers whose access ends in one of the configured windows';

    public function handle(): int
    {
        $windows = array_filter(array_map(
            static fn (string $day): int => (int) mb_trim($day),
            explode(',', (string) $this->option('days')),
        ));

        $sent = 0;

        foreach ($windows as $days) {
            $target = now()->addDays($days)->toDateString();

            Enrollment::query()
                ->with('customer')
                ->where('enrollment_status', EnrollmentStatusEnum::ACTIVE->value)
                ->whereDate('access_end_date', $target)
                ->each(function (Enrollment $enrollment) use ($days, &$sent): void {
                    if ($enrollment->customer === null) {
                        return;
                    }

                    $enrollment->customer->notify(new AccessExpiringNotification($enrollment, $days));
                    $sent++;
                });
        }

        $this->info("Queued {$sent} expiring-access notifications.");

        return self::SUCCESS;
    }
}
