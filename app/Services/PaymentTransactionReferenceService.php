<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\Payment\PaymentTransactionStatusEnum;
use App\Models\Payment;
use App\Models\PaymentTransaction;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Random\Randomizer;

final readonly class PaymentTransactionReferenceService
{
    public function __construct(private Randomizer $randomizer = new Randomizer()) {}

    /**
     * Generate a secure random numeric string within Mellat's signed long range.
     */
    public function generate(): string
    {
        return (string) $this->randomizer->getInt(1, PHP_INT_MAX);
    }

    /**
     * Persist the attempt before gateway contact; retry local reference collisions.
     *
     * Gateways that mint their own order id (ACECR legacy) pass it as
     * `$reference`; the caller owns collision handling for that value.
     */
    public function generateFor(Payment $payment, ?string $reference = null): PaymentTransaction
    {
        if ($reference !== null) {
            return $this->create($payment, $reference);
        }

        for ($attempt = 1; ; $attempt++) {
            try {
                return $this->create($payment, $this->generate());
            } catch (UniqueConstraintViolationException $exception) {
                if ($attempt >= 3) {
                    throw $exception;
                }
            }
        }
    }

    private function create(Payment $payment, string $reference): PaymentTransaction
    {
        return DB::transaction(function () use ($payment, $reference): PaymentTransaction {
            return $payment->transactions()->create([
                'transaction_reference' => $reference,
                'attempt_number'        => $payment->transactions()->count() + 1,
                'status'                => PaymentTransactionStatusEnum::INITIATED,
                'initiated_at'          => now(),
                'ip_address'            => request()->ip(),
                'user_agent'            => request()->userAgent(),
            ]);
        });
    }
}
