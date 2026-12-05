<?php

declare(strict_types=1);

namespace App\Services\Provisioning\Providers;

use App\Contracts\Integrations\ImsClientContract;
use App\Contracts\Provisioning\ProvisioningProvider;
use App\Contracts\Provisioning\ProvisioningReference;
use App\Data\Provisioning\ProviderIdentityData;
use App\Data\Provisioning\References\ImsProvisioningReference;
use App\Enums\Payment\PaymentMethodEnum;
use App\Enums\Payment\PaymentStatusEnum;
use App\Enums\ProviderKeySourceEnum;
use App\Enums\ProvisioningProviderEnum;
use App\Exceptions\Integrations\RecoverableProvisioningException;
use App\Exceptions\Integrations\UnrecoverableProvisioningException;
use App\Models\Enrollment;
use App\Models\Payment;
use App\Models\ProviderIdentity;
use App\Models\User;
use App\Services\Provisioning\AccessWindow;
use App\Services\Provisioning\ProviderCapabilities;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

final readonly class ImsProvisioningProvider implements ProvisioningProvider
{
    public function __construct(private ImsClientContract $ims) {}

    public function provider(): ProvisioningProviderEnum
    {
        return ProvisioningProviderEnum::IMS;
    }

    public function identityProvider(): string
    {
        return 'ims';
    }

    public function capabilities(): ProviderCapabilities
    {
        // IMS creates a fresh enrollment on every call and exposes no window,
        // revocation, or reconciliation API.
        return new ProviderCapabilities(
            window: false,
            revocation: false,
            reconciliation: false,
            idempotentGrant: false,
        );
    }

    public function profileRequirements(): array
    {
        // IMS has always provisioned without a local profile precondition; adding
        // one would turn a previously working enrollment into a manual action.
        return [];
    }

    public function resolveIdentity(User $user, ?ProviderIdentity $recorded = null): ProviderIdentityData
    {
        // IMS assigns the student id itself; the shop addresses the learner by
        // civil ID, so there is no locally derived key to compare.
        return new ProviderIdentityData(
            key: null,
            externalId: $recorded?->external_id,
            source: ProviderKeySourceEnum::ASSIGNED,
        );
    }

    public function identityFromReference(Enrollment $enrollment, ProvisioningReference $reference): ProviderIdentityData
    {
        if (! $reference instanceof ImsProvisioningReference) {
            throw new InvalidArgumentException('IMS provisioning reference expected.');
        }

        return new ProviderIdentityData(
            key: null,
            externalId: (string) $reference->ims_student_id,
            source: ProviderKeySourceEnum::ASSIGNED,
        );
    }

    public function provision(
        Enrollment $enrollment,
        AccessWindow $window,
        ?ProviderIdentityData $identity = null,
    ): ProvisioningReference {
        if (! $this->ims->isEnabled()) {
            throw new UnrecoverableProvisioningException('IMS provider is disabled.');
        }
        $this->ims->assertConfigured();
        $enrollment = $enrollment->fresh(['customer', 'order', 'orderItem.bundlePurchase', 'productDeliveryOption']);
        $code       = data_get($enrollment->productDeliveryOption?->details_json, 'ims_course_code');
        if (! is_string($code) || $code === '') {
            throw new UnrecoverableProvisioningException(__('messages.provisioning.ims_course_code_missing'));
        }
        $payment = $enrollment->order?->payments()->where('status', PaymentStatusEnum::COMPLETED)->latest('id')
            ->first();
        if (! $payment) {
            throw new UnrecoverableProvisioningException(__('messages.provisioning.completed_payment_required'));
        }
        $customer              = $enrollment->customer;
        $usedRecordedStudentId = is_numeric($identity?->externalId);
        $recordedStudentId     = $usedRecordedStudentId ? (int) $identity->externalId : null;
        if ($recordedStudentId === null) {
            $recordedStudentId = $this->requiredExternalId(
                data_get($this->createStudent($customer), 'data.student_id')
            );
        }
        try {
            $result = $this->storeEnrollment($enrollment, $customer, $code, $payment);
        } catch (UnrecoverableProvisioningException $exception) {
            if (! $usedRecordedStudentId || ! $this->isUnknownStudent($exception)) {
                throw $exception;
            }
            // The provider no longer knows the student we recorded, so the
            // account was removed there: re-create it once and retry the
            // enrollment once with the new id.
            $recordedStudentId = $this->requiredExternalId(
                data_get($this->createStudent($customer), 'data.student_id')
            );
            $result = $this->storeEnrollment($enrollment, $customer, $code, $payment);
        }

        return new ImsProvisioningReference(
            course_code: $code,
            ims_student_id: $recordedStudentId,
            ims_enrollment_id: $this->requiredExternalId(data_get($result, 'data.enrollment_id')),
            provisioned_at: Carbon::now()->toISOString(),
        );
    }

    /** @param  array<string, mixed>  $context */
    public function reconcileAccess(Enrollment $enrollment, array $context, AccessWindow $window): ProvisioningReference
    {
        throw new UnrecoverableProvisioningException(
            __('messages.provisioning.reconciliation_not_supported')
        );
    }

    public function revoke(Enrollment $enrollment): array
    {
        throw new UnrecoverableProvisioningException(__('messages.provisioning.revocation_not_supported'));
    }

    /** @return array<string, mixed> */
    private function createStudent(User $customer): array
    {
        try {
            return $this->ims->storeStudent([
                'first_name'       => $customer->first_name,
                'last_name'        => $customer->last_name,
                'phone'            => $customer->phone,
                'email'            => $customer->email,
                'civil_id'         => $customer->civil_id,
                'civil_id_type'    => $customer->civil_id_type,
                'father_name'      => $customer->father_name,
                'gender'           => $customer->gender?->toImsValue(),
                'field_of_study'   => $customer->field_of_study,
                'education_level'  => $customer->education_level?->value,
                'education_status' => $customer->education_status?->value,
                'date_of_birth'    => $customer->date_of_birth?->format('Y-m-d'),
                'update_student'   => false,
            ]);
        } catch (RecoverableProvisioningException $exception) {
            throw new UnrecoverableProvisioningException('IMS student outcome is ambiguous; manual verification required.',
                0, $exception, array_merge($exception->metaData, ['ambiguous_outcome' => true]));
        }
    }

    /** @return array<string, mixed> */
    private function storeEnrollment(Enrollment $enrollment, User $customer, string $code, Payment $payment): array
    {
        try {
            $orderItem = $enrollment->orderItem;
            $bundle    = $orderItem?->bundlePurchase;
            // Bundle components are priced by immutable per-item snapshots: the
            // allocation is the actual paid amount, base price minus allocation is
            // a manual discount, and a Bundle never carries a discount code.
            $discountCode = $bundle ? null : $enrollment->order?->applied_coupon_code;
            $note         = __('messages.online_enrollment').PHP_EOL
                .__('messages.order.order_number', ['order_id' => $enrollment->order?->increment_id]).PHP_EOL
                .($bundle ? __('messages.order.bundle_provisioning_identity', [
                    'name' => $bundle->bundle_name, 'sku' => $bundle->sku,
                ]).PHP_EOL : '')
                .$enrollment->notes;

            return $this->ims->storeEnrollment($customer, [
                'civil_id' => $customer->civil_id, 'civil_id_type' => $customer->civil_id_type, 'course_code' => $code,
                'payment'  => [
                    'amount'          => $orderItem?->paid_amount ?? 0,
                    'discount_type'   => ($orderItem?->applicable_discount_amount ?? 0) > 0 ? 'manual' : 'none',
                    'discount_amount' => $orderItem?->applicable_discount_amount ?? 0,
                    'discount_code'   => $discountCode,
                    'tracking_code'   => $payment->last_gateway_reference ?? data_get($payment->data,
                        'transaction_id') ?? $enrollment->order?->increment_id,
                    'date'                => $this->resolvePaymentDate($payment->data, $payment->created_at),
                    'bank_account_number' => match ($payment->method) {
                        PaymentMethodEnum::MELLAT_GATEWAY => config('payments.mellat.ims_bank_account_number'),
                        PaymentMethodEnum::BANK_TRANSFER  => config('payments.bank_transfer.ims_bank_account_number'),
                        PaymentMethodEnum::WALLET         => config('payments.wallet.ims_bank_account_number'),
                        default                           => null,
                    },
                ],
                'note' => $note,
            ]);
        } catch (RecoverableProvisioningException $exception) {
            throw new UnrecoverableProvisioningException('IMS outcome is ambiguous; manual verification required.', 0,
                $exception, array_merge($exception->metaData, ['ambiguous_outcome' => true]));
        }
    }

    /**
     * Whether a failed enrollment names the learner rather than the course or the
     * payment, which is the only case where the recorded student id is stale.
     */
    private function isUnknownStudent(UnrecoverableProvisioningException $exception): bool
    {
        $status = (int) data_get($exception->metaData, 'http_status');
        if ($status === 404) {
            return true;
        }
        if ($status !== 422) {
            return false;
        }

        $errors = data_get($exception->metaData, 'validation_errors', []);
        if (! is_array($errors)) {
            return false;
        }

        foreach (array_keys($errors) as $field) {
            $field = (string) $field;
            if (str_contains($field, 'civil_id')
                || str_contains($field, 'national_code')
                || str_contains($field, 'student')
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>|null  $data
     */
    private function resolvePaymentDate(?array $data, ?CarbonInterface $createdAt): ?string
    {
        $transactionDate = data_get($data, 'transaction_date');
        if (is_string($transactionDate) && $transactionDate !== '') {
            try {
                return Carbon::parse($transactionDate)->toDateString();
            } catch (InvalidArgumentException) {
                // Fall back to the payment creation timestamp.
            }
        }

        return $createdAt?->toDateString();
    }

    private function requiredExternalId(mixed $value): int
    {
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            throw new UnrecoverableProvisioningException(
                __('messages.provisioning.provider_reference_missing', ['provider' => $this->provider()->value])
            );
        }

        return $id;
    }
}
