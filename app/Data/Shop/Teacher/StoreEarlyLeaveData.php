<?php

declare(strict_types=1);

namespace App\Data\Shop\Teacher;

use App\Helpers\JalaliDateHelper;
use App\Rules\ValidNormalizedJalaliDateRule;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Support\Validation\ValidationContext;

final class StoreEarlyLeaveData extends Data
{
    public function __construct(
        public string $attendance_date,
        public int $attendance_id,
        public string $left_early_reason,
    ) {}

    public static function prepareForPipeline(array $properties): array
    {
        return JalaliDateHelper::toGregorian($properties, [
            'attendance_date',
        ]);
    }

    public static function rules(?ValidationContext $context = null): array
    {
        return [
            'attendance_date'   => ['bail', 'required', new ValidNormalizedJalaliDateRule, 'date_format:Y-m-d', 'before_or_equal:'.now()->format('Y-m-d')],
            'attendance_id'     => ['required', 'integer'],
            'left_early_reason' => ['required', 'string', 'max:1000'],
        ];
    }

    public function bodyParameters(): array
    {
        return [
            'attendance_date' => [
                'description' => 'The date of the attendance record in Jalali format (YYYY-MM-DD).',
                'example'     => '1405-04-28',
            ],
            'attendance_id' => [
                'description' => 'The IMS attendance ID of the record.',
                'example'     => 72372,
            ],
            'left_early_reason' => [
                'description' => 'Why the student left the session early.',
                'example'     => 'Doctor appointment',
            ],
        ];
    }
}
