<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Contracts\Payment\PaymentProcessorContract;
use App\Data\Admin\Payment\PaymentProcessResultData;
use App\Enums\Payment\PaymentMethodEnum;
use App\Enums\Payment\PaymentStatusEnum;
use App\Enums\Payment\PaymentTransactionStatusEnum;
use App\Events\PaymentCompletedEvent;
use App\Exceptions\Payment\DuplicatePaymentException;
use App\Models\Payment;
use App\Models\PaymentTransaction;
use App\Services\PaymentTransactionReferenceService;
use App\Services\SettingsService;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

final readonly class AcecrLegacyGatewayPaymentProcessor implements PaymentProcessorContract
{
    public function __construct(
        private PaymentTransactionReferenceService $referenceService,
        private SettingsService $settingsService,
    ) {}

    public function canHandle(PaymentMethodEnum $paymentMethod): bool
    {
        return $paymentMethod === PaymentMethodEnum::ACECR_LEGACY_GATEWAY;
    }

    public function requiresRedirect(): bool
    {
        return true;
    }

    public function process(Payment $payment): PaymentProcessResultData
    {
        $config      = $this->gatewayConfig();
        $callbackUrl = route('api.v1.shop.payment.gateway.callback', ['payment' => $payment->uuid]);
        if (parse_url($callbackUrl, PHP_URL_SCHEME) !== 'https') {
            throw new RuntimeException('ACECR legacy gateway requires a public HTTPS callback URL.');
        }
        $transaction = $this->referenceService->generateFor($payment);
        $reference   = $transaction->transaction_reference;
        $payload     = [
            'returnurl'      => $callbackUrl,
            'description'    => 'Payment '.$reference,
            'price'          => $payment->amount,
            'orderId'        => $reference,
            'additionaldata' => $config['additional_data'],
            'MerchantID'     => 'Integrated:'.$config['terminal_id'],
        ];
        $transaction->update(['gateway_request' => $payload]);
        $payment->update(['last_gateway_reference' => $reference]);

        try {
            $response = $this->request($config['server_url'].'/ProceedPayment', $payload);
            if (! $response->successful()) {
                throw new RuntimeException('ACECR payment initiation returned HTTP '.$response->status().'.');
            }

            $refId = $this->extractRefId($response->body());
            if ($refId === null) {
                throw new RuntimeException('ACECR returned invalid payment initiation data.');
            }
        } catch (Throwable $exception) {
            $transaction->update([
                'status'        => PaymentTransactionStatusEnum::FAILED,
                'completed_at'  => now(),
                'error_message' => $exception->getMessage(),
            ]);
            $payment->update(['status' => PaymentStatusEnum::FAILED]);
            throw $exception;
        }

        $transaction->update(['gateway_response' => ['RefId' => $refId]]);

        return PaymentProcessResultData::pendingWithRedirect(
            payment: $payment,
            redirectUrl: $config['gateway_url'],
            redirectData: ['RefId' => $refId],
            method: 'POST',
        );
    }

    /** @param array<string, mixed> $callbackData */
    public function verify(Payment $payment, array $callbackData): Payment
    {
        if ($payment->status === PaymentStatusEnum::COMPLETED) {
            return $payment;
        }

        if ($payment->order?->payments()->where('status', PaymentStatusEnum::COMPLETED)->whereKeyNot($payment->id)->exists()) {
            throw new DuplicatePaymentException(paymentId: $payment->id, orderId: $payment->order_id);
        }

        $saleOrderId     = $callbackData['SaleOrderId']     ?? null;
        $saleReferenceId = $callbackData['SaleReferenceId'] ?? null;
        $refId           = $callbackData['RefId']           ?? null;
        $resCode         = $callbackData['ResCode']         ?? null;
        $transaction     = is_string($saleOrderId)
            ? $payment->transactions()->where('transaction_reference', $saleOrderId)->where('status', PaymentTransactionStatusEnum::INITIATED)->first()
            : null;
        $safeCallback = array_intersect_key($callbackData, array_flip(['SaleOrderId', 'SaleReferenceId', 'ResCode', 'RefId', 'FinalAmount']));

        if ($payment->status !== PaymentStatusEnum::PENDING
            || ! is_string($saleOrderId)
            || ! is_string($saleReferenceId) || $saleReferenceId === ''
            || ! is_string($refId) || $refId                     === ''
            || ! is_string($resCode)
            || $transaction === null
            || ($transaction->gateway_response['RefId'] ?? null) !== $refId) {
            throw ValidationException::withMessages(['payment' => __('payment_gateways.acecr_legacy.errors.invalid_callback')]);
        }

        if ($resCode !== '0') {
            $this->failPayment($payment, $transaction, $safeCallback, $resCode);

            return $payment;
        }
        if (array_key_exists('FinalAmount', $callbackData) && (string) $callbackData['FinalAmount'] !== (string) $payment->amount) {
            $this->failPayment($payment, $transaction, $safeCallback, 'amount_mismatch');

            return $payment;
        }

        $config  = $this->gatewayConfig();
        $payload = ['SaleOrderId' => $saleOrderId, 'SaleReferenceId' => $saleReferenceId, 'ResCode' => '0'];

        try {
            $verifyResponse = $this->request($config['server_url'].'/VerifyRequest', $payload);
            $verifyCode     = $this->providerCode($verifyResponse);
            if (! in_array($verifyCode, ['0', '43', '45'], true)) {
                $this->failPayment($payment, $transaction, $safeCallback, 'verification_failed');

                return $payment;
            }
        } catch (Throwable $exception) {
            throw new RuntimeException(__('payment_gateways.acecr_legacy.errors.verification_failed'), previous: $exception);
        }

        try {
            $settleResponse = $this->request($config['server_url'].'/SettleRequest', $payload);
            $settleCode     = $this->providerCode($settleResponse);
            if (! in_array($settleCode, ['0', '43', '45'], true)) {
                $this->failPayment($payment, $transaction, $safeCallback, 'settlement_failed');

                return $payment;
            }
        } catch (Throwable $exception) {
            throw new RuntimeException(__('payment_gateways.acecr_legacy.errors.settlement_failed'), previous: $exception);
        }

        $transaction->update([
            'status'           => PaymentTransactionStatusEnum::COMPLETED,
            'gateway_response' => $safeCallback,
            'completed_at'     => now(),
        ]);
        $payment->update([
            'status'                 => PaymentStatusEnum::COMPLETED,
            'last_gateway_reference' => $saleReferenceId,
            'last_attempted_at'      => now(),
        ]);
        PaymentCompletedEvent::dispatch($payment);

        return $payment;
    }

    /** @return array{server_url: string, gateway_url: string, additional_data: string, terminal_id: string} */
    private function gatewayConfig(): array
    {
        $settings       = $this->settingsService->get(PaymentMethodEnum::ACECR_LEGACY_GATEWAY->settingKey(), PaymentMethodEnum::ACECR_LEGACY_GATEWAY->defaultConfig());
        $config         = is_array($settings) ? data_get($settings, 'config', []) : [];
        $serverUrl      = config('payments.acecr_legacy.server_url');
        $gatewayUrl     = config('payments.acecr_legacy.gateway_url');
        $additionalData = data_get($config, 'additional_data', config('payments.acecr_legacy.additional_data'));
        $terminalId     = data_get($config, 'terminal_id');

        if (! is_string($serverUrl) || filter_var($serverUrl, FILTER_VALIDATE_URL) === false
                                    || parse_url($serverUrl, PHP_URL_SCHEME) !== 'https'
                                    || ! is_string($gatewayUrl) || filter_var($gatewayUrl, FILTER_VALIDATE_URL) === false
                                    || parse_url($gatewayUrl, PHP_URL_SCHEME) !== 'https'
                                    || ! is_string($additionalData) || $additionalData === ''
                                    || ! is_string($terminalId) || $terminalId         === '') {
            throw new RuntimeException('ACECR legacy gateway configuration is incomplete.');
        }

        return [
            'server_url'      => mb_rtrim($serverUrl, '/'),
            'gateway_url'     => $gatewayUrl,
            'additional_data' => $additionalData,
            'terminal_id'     => $terminalId,
        ];
    }

    /** @param array<string, mixed> $payload */
    private function request(string $url, array $payload): Response
    {
        return Http::acceptJson()->asJson()->connectTimeout(5)->timeout(30)->withoutRedirecting()->post($url, $payload);
    }

    private function extractRefId(string $html): ?string
    {
        if (preg_match("/postRefId\\s*\\(\\s*['\"]([A-Za-z0-9_-]{1,128})['\"]\\s*,/i", $html, $matches) !== 1) {
            return null;
        }

        return $matches[1];
    }

    private function providerCode(Response $response): string
    {
        if (! $response->successful()) {
            throw new RuntimeException('ACECR confirmation returned HTTP '.$response->status().'.');
        }

        $body = mb_trim($response->body());
        if (str_starts_with($body, '"') && str_ends_with($body, '"')) {
            $decoded = json_decode($body, true);
            $body    = is_string($decoded) ? mb_trim($decoded) : '';
        }
        if (preg_match('/\\A[0-9]{1,3}\\z/', $body) !== 1) {
            throw new RuntimeException('ACECR confirmation returned an invalid response.');
        }

        return $body;
    }

    /** @param array<string, mixed> $callbackData */
    private function failPayment(Payment $payment, PaymentTransaction $transaction, array $callbackData, string $error): void
    {
        $message = match ($error) {
            'verification_failed' => __('payment_gateways.acecr_legacy.errors.verification_failed'),
            'settlement_failed'   => __('payment_gateways.acecr_legacy.errors.settlement_failed'),
            default               => $error,
        };
        $transaction->update([
            'status'           => PaymentTransactionStatusEnum::FAILED,
            'gateway_response' => $callbackData,
            'completed_at'     => now(),
            'error_code'       => $error,
            'error_message'    => $message,
        ]);
        $payment->update(['status' => PaymentStatusEnum::FAILED, 'last_attempted_at' => now()]);
    }
}
