<?php

declare(strict_types=1);

namespace App\Services\Enrollment;

use App\Models\Enrollment;
use App\Services\Provisioning\AccessWindow;
use Carbon\CarbonImmutable;

/**
 * Decides the single access window an Enrollment grants.
 *
 * Boundaries are day-granular in Tehran: the start is the start of the access
 * start date and any end is the end of its date. The window is derived only
 * from the Enrollment and the delivery option's access duration; adapters never
 * re-derive it from catalog details.
 */
final readonly class AccessWindowResolver
{
    public const string TIMEZONE = 'Asia/Tehran';

    public function __construct(private EnrollmentCourseResolver $courses) {}

    /**
     * End is the staff-set access end when present, otherwise the start plus the
     * delivery option's access duration, otherwise unlimited.
     */
    public function for(Enrollment $enrollment): AccessWindow
    {
        $start = $enrollment->access_start_date !== null
            ? CarbonImmutable::parse($enrollment->access_start_date->format('Y-m-d'), self::TIMEZONE)->startOfDay()
            : null;

        $end = $enrollment->access_end_date !== null
            ? CarbonImmutable::parse($enrollment->access_end_date->format('Y-m-d'), self::TIMEZONE)->endOfDay()
            : $this->durationEnd($enrollment, $start);

        return new AccessWindow($start, $end);
    }

    private function durationEnd(Enrollment $enrollment, ?CarbonImmutable $start): ?CarbonImmutable
    {
        if ($start === null) {
            return null;
        }

        $accessDays = $this->courses->resolve($enrollment)->accessDays();
        if (! is_int($accessDays) || $accessDays < 1) {
            return null;
        }

        return $start->addDays($accessDays)->endOfDay();
    }
}
