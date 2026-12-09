<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Contracts\Payment\PaymentProcessorContract;
use App\Data\Admin\Payment\PaymentProcessResultData;
use App\Enums\Payment\PaymentMethodEnum;
use App\Enums\Payment\PaymentStatusEnum;
use App\Enums\Payment\PaymentTransactionStatusEnum;
use App\Events\PaymentCompletedEvent;
use App\Exceptions\Gateway\PaymentGatewayRejectedException;
use App\Exceptions\Payment\DuplicatePaymentException;
use App\Models\Payment;
use App\Models\PaymentTransaction;
use App\Services\PaymentTransactionReferenceService;
use App\Services\SettingsService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * ACECR legacy (pay.acecr.ac.ir/Mellat) integration.
 *
 * Follows the provider's Legacy API guide:
 *  - the order id is minted by the gateway (`GET /GenerateOrderID`), not locally;
 *  - `ProceedPayment` receives `merchantID` (lower-case d) and the JSON body below;
 *  - confirmation is `VerifyRequest` followed by `SettleRequest`, each answering a
 *    Mellat result code as a JSON string: `0` success, `43` already verified,
 *    `45` already settled. `TrasnactionisValid` is documented as local validation,
 *    not the bank verify, and `PayElectronically` is the provider's combined call.
 */
final readonly class AcecrLegacyGatewayPaymentProcessor implements PaymentProcessorContract
{
    /**
     * `VerifyRequest`/`SettleRequest` result codes that mean the bank already has
     * the money. The provider documents 43 (already verified) and 45 (already
     * settled) as success, so a repeat callback cannot fail a paid transaction.
     */
    private const SUCCESS_CODES = ['0', '43', '45'];

    public function __construct(
        private PaymentTransactionReferenceService $referenceService,
        private SettingsService $settingsService,
        private readonly ?PaymentOutcomeClassifier $outcomeClassifier = null,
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

        $transaction = null;

        try {
            $transaction = $this->startAttempt($payment, $config);
            $reference   = $transaction->transaction_reference;
            $payload     = [
                'returnurl'      => $callbackUrl,
                'description'    => '',
                'price'          => $payment->amount,
                'orderId'        => $reference,
                'additionaldata' => $this->additionalData($config, $reference),
                'merchantID'     => 'Integrated:'.$config['terminal_id'],
            ];
            $transaction->update(['gateway_request' => $payload]);
            $payment->update(['last_gateway_reference' => $reference]);

            $response = $this->request($config['server_url'].'/ProceedPayment', $payload);
            if (! $response->successful()) {
                $message = __('payment_gateways.acecr_legacy.errors.initiation_failed', [
                    'status' => $response->status(),
                    'detail' => $this->failureDetail($response),
                ]);

                // A 4xx (other than timeout/rate limiting) is a provider
                // decision and no charge exists; 5xx stays ambiguous.
                if ($response->clientError() && ! in_array($response->status(), [408, 429], true)) {
                    throw new PaymentGatewayRejectedException($message);
                }

                throw new RuntimeException($message);
            }

            $refId = $this->extractRefId($response->body());
            if ($refId === null) {
                // The provider answers 200 with a plain-text reason (e.g. "IP نامعتبر است.")
                throw new PaymentGatewayRejectedException(__('payment_gateways.acecr_legacy.errors.initiation_invalid', [
                    'detail' => $this->failureDetail($response),
                ]));
            }
        } catch (Throwable $exception) {
            $transaction?->update([
                'status'        => PaymentTransactionStatusEnum::FAILED,
                'completed_at'  => now(),
                'error_message' => $exception->getMessage(),
            ]);

            // Transport/ambiguous failures must not be persisted as a confirmed
            // decline; the saved attempt stays PENDING until it is resolved.
            $classifier = $this->outcomeClassifier ?? app(PaymentOutcomeClassifier::class);
            if ($classifier->isDefinitiveFailure($payment->status, $exception)) {
                $payment->update(['status' => PaymentStatusEnum::FAILED]);
            }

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
            || ! is_string($resCode)
            || $transaction === null
            || ! $this->refIdMatches($refId, $transaction)) {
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
        $payload = [
            'SaleOrderId'     => $saleOrderId,
            'SaleReferenceId' => $saleReferenceId,
            'ResCode'         => $resCode,
        ];

        try {
            $verificationCode = $this->codeRequest($config['server_url'].'/VerifyRequest', $payload);
        } catch (Throwable $exception) {
            throw new RuntimeException(__('payment_gateways.acecr_legacy.errors.verification_failed'), previous: $exception);
        }

        if (! in_array($verificationCode, self::SUCCESS_CODES, true)) {
            $this->failPayment($payment, $transaction, $safeCallback, 'verification_failed', $verificationCode);

            return $payment;
        }

        try {
            $settlementCode = $this->codeRequest($config['server_url'].'/SettleRequest', $payload);
        } catch (Throwable $exception) {
            throw new RuntimeException(__('payment_gateways.acecr_legacy.errors.settlement_failed'), previous: $exception);
        }

        if (! in_array($settlementCode, self::SUCCESS_CODES, true)) {
            $this->failPayment($payment, $transaction, $safeCallback, 'settlement_failed', $settlementCode);

            return $payment;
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

    /**
     * The gateway mints the order id and looks it up later on confirmation.
     *
     * @param  array{server_url: string, gateway_url: string, additional_data: string, terminal_id: string}  $config
     */
    private function startAttempt(Payment $payment, array $config): PaymentTransaction
    {
        for ($attempt = 1; ; $attempt++) {
            $orderId = $this->generateOrderId($config['server_url']);

            try {
                return $this->referenceService->generateFor($payment, $orderId);
            } catch (UniqueConstraintViolationException $exception) {
                if ($attempt >= 3) {
                    throw $exception;
                }
            }
        }
    }

    private function generateOrderId(string $serverUrl): string
    {
        $response = Http::connectTimeout(5)->timeout(15)->get($serverUrl.'/GenerateOrderID');
        $orderId  = mb_trim($response->body());

        if (! $response->successful() || preg_match('/\A[0-9]{1,19}\z/', $orderId) !== 1) {
            throw new PaymentGatewayRejectedException(__('payment_gateways.acecr_legacy.errors.order_id_failed', [
                'status' => $response->status(),
                'detail' => $this->failureDetail($response),
            ]));
        }

        return $orderId;
    }

    /**
     * An empty setting keeps the provider's own reference format.
     *
     * @param  array{server_url: string, gateway_url: string, additional_data: string, terminal_id: string}  $config
     */
    private function additionalData(array $config, string $reference): string
    {
        return $config['additional_data'] !== ''
            ? $config['additional_data']
            : 'ResNumber : '.$reference;
    }

    /**
     * A callback without RefId is accepted; when the provider repeats it, it must
     * match the attempt we stored.
     */
    private function refIdMatches(mixed $refId, PaymentTransaction $transaction): bool
    {
        if ($refId === null) {
            return true;
        }

        return is_string($refId)
            && $refId !== ''
            && ($transaction->gateway_response['RefId'] ?? null) === $refId;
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
                                    || ! is_string($terminalId) || $terminalId === '') {
            throw new RuntimeException('ACECR legacy gateway configuration is incomplete.');
        }

        return [
            'server_url'      => mb_rtrim($serverUrl, '/'),
            'gateway_url'     => $gatewayUrl,
            'additional_data' => is_string($additionalData) ? mb_trim($additionalData) : '',
            'terminal_id'     => $terminalId,
        ];
    }

    /** @param array<string, mixed> $payload */
    private function request(string $url, array $payload): Response
    {
        return Http::asJson()->connectTimeout(5)->timeout(30)->withoutRedirecting()->post($url, $payload);
    }

    /**
     * The provider explains every rejection in the response body; without it the
     * exception only carries the status code and the cause stays invisible in logs.
     * Returns an empty string when the body carries no readable detail.
     */
    private function failureDetail(Response $response): string
    {
        $collapsed = preg_replace('/\s+/u', ' ', $response->body());
        $body      = is_string($collapsed) ? mb_trim($collapsed) : '';

        return $body === '' ? '' : ': '.mb_substr($body, 0, 200);
    }

    /**
     * `VerifyRequest`/`SettleRequest` answer a result code as a JSON string
     * (`"0"`, `"42"`), so a non-2xx status or an unusable body is an error and a
     * numeric code is the provider's decision.
     *
     * @param  array<string, mixed>  $payload
     */
    private function codeRequest(string $url, array $payload): string
    {
        $response = $this->request($url, $payload);

        if (! $response->successful()) {
            throw new RuntimeException(__('payment_gateways.acecr_legacy.errors.confirmation_failed', [
                'status' => $response->status(),
                'detail' => $this->failureDetail($response),
            ]));
        }

        $decoded = json_decode($response->body(), true);
        $code    = is_string($decoded) || is_int($decoded) ? (string) $decoded : '';

        if (preg_match('/\A[0-9]{1,5}\z/', $code) !== 1) {
            throw new RuntimeException(__('payment_gateways.acecr_legacy.errors.confirmation_failed', [
                'status' => $response->status(),
                'detail' => ': '.mb_substr(mb_trim($response->body()), 0, 200),
            ]));
        }

        return $code;
    }

    private function extractRefId(string $html): ?string
    {
        if (preg_match("/postRefId\\s*\\(\\s*['\"]([A-Za-z0-9_-]{1,128})['\"]\\s*,/i", $html, $matches) !== 1) {
            return null;
        }

        return $matches[1];
    }

    /** @param array<string, mixed> $callbackData */
    private function failPayment(Payment $payment, PaymentTransaction $transaction, array $callbackData, string $error, ?string $providerMessage = null): void
    {
        $message = match ($error) {
            'verification_failed' => __('payment_gateways.acecr_legacy.errors.verification_failed'),
            'settlement_failed'   => __('payment_gateways.acecr_legacy.errors.settlement_failed'),
            default               => $error,
        };

        if ($providerMessage !== null) {
            $message .= ': '.$providerMessage;
        }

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
