<?php

declare(strict_types=1);

namespace App\Data\Admin\Refund;

use Spatie\LaravelData\Data;

/**
 * The deduction policy to simulate for one order.
 *
 * Same two fields (and the same conflict rule) as the full-order refund request,
 * so an admin can preview exactly the numbers the real call will store.
 *
 * Query parameters.
 */
final class RefundPreviewQueryData extends Data
{
    public function __construct(
        public readonly ?int $deduction_amount = null,
        public readonly ?int $deduction_percent = null,
    ) {}

    public static function rules(): array
    {
        return [
            'deduction_amount'  => ['nullable', 'integer', 'min:0'],
            'deduction_percent' => ['nullable', 'integer', 'min:0', 'max:100'],
        ];
    }

    /**
     * @codeCoverageIgnore
     *
     * @return array<string, array<string, mixed>>
     */
    public function queryParameters(): array
    {
        return [
            'deduction_amount' => [
                'description' => 'Flat deduction amount in Rials applied to the refundable sum.',
                'example'     => 100000,
            ],
            'deduction_percent' => [
                'description' => 'Percentage of each unit\'s catalogue base value to retain.',
                'example'     => 10,
            ],
        ];
    }
}
