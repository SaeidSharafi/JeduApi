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
use App\Services\PaymentTransactionReferenceService;
use App\Services\SettingsService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final readonly class AcecrGatewayPaymentProcessor implements PaymentProcessorContract
{
    private const CALLBACK_TOLERANCE_SECONDS = 300;

    /** Statuses that mean the money moved and was later returned. */
    private const POST_PAYMENT_STATUSES = ['refunded', 'partially_refunded', 'reversed'];

    public function __construct(
        private PaymentTransactionReferenceService $referenceService,
        private SettingsService $settingsService,
    ) {}

    public function canHandle(PaymentMethodEnum $paymentMethod): bool
    {
        return $paymentMethod === PaymentMethodEnum::ACECR_GATEWAY;
    }

    public function requiresRedirect(): bool
    {
        return true;
    }

    public function process(Payment $payment): PaymentProcessResultData
    {
        $this->credential('webhook_secret');
        $callbackUrl = route('api.v1.shop.payment.gateway.callback', ['payment' => $payment->uuid]);
        if (parse_url($callbackUrl, PHP_URL_SCHEME) !== 'https') {
            throw new RuntimeException('ACECR requires a public HTTPS callback URL.');
        }

        $transaction = $this->referenceService->generateFor($payment);
        $reference   = $transaction->transaction_reference;
        $payload     = ['orderId' => $reference, 'amount' => $payment->amount, 'callbackUrl' => $callbackUrl];
        $gateway     = data_get($this->settingsService->get(PaymentMethodEnum::ACECR_GATEWAY->settingKey()), 'config.gateway');
        if (is_string($gateway) && $gateway !== '') {
            $payload['gateway'] = $gateway;
        }
        $transaction->update(['gateway_request' => $payload]);
        $payment->update(['last_gateway_reference' => $reference]);

        $body     = json_encode($payload, JSON_THROW_ON_ERROR);
        $response = $this->sendWithRetry('POST', '/payments', $body, $reference);
        if (! $response->successful()) {
            $detail = $this->providerError($response);

            // A timeout, conflict, or upstream failure is ambiguous; do not create a second charge.
            if (in_array($response->status(), [400, 401, 403, 422], true)) {
                $transaction->update([
                    'status'        => PaymentTransactionStatusEnum::FAILED,
                    'completed_at'  => now(),
                    'error_message' => $detail !== '' ? $detail : 'ACECR rejected payment creation.',
                ]);
                $payment->update(['status' => PaymentStatusEnum::FAILED]);
            }

            throw new RuntimeException(__('payment_gateways.acecr.errors.creation_failed', [
                'status' => $response->status(),
                'detail' => $detail === '' ? '' : ': '.$detail,
            ]));
        }

        $paymentId   = $response->json('paymentId');
        $redirectUrl = $response->json('redirectUrl');
        if (! is_string($paymentId) || ! Str::isUuid($paymentId)
                                    || ! $this->matchesPayment($payment, $reference, $response)
                                    || ! is_string($redirectUrl) || ! $this->isHostedPaymentUrl($redirectUrl)) {
            throw new RuntimeException('ACECR returned invalid payment creation data.');
        }

        $transaction->update(['gateway_response' => ['paymentId' => $paymentId]]);

        return PaymentProcessResultData::pendingWithRedirect(payment: $payment, redirectUrl: $redirectUrl, method: 'GET');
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

        $reference = $callbackData['orderId']   ?? null;
        $paymentId = $callbackData['paymentId'] ?? null;
        if ($payment->status !== PaymentStatusEnum::PENDING || ! is_string($reference)
                                                            || ! is_string($paymentId) || ! Str::isUuid($paymentId)
                                                            || (string) $payment->amount !== $this->decimal($callbackData['amount'] ?? null)
                                                            || ! $this->hasValidCallbackSignature($callbackData)) {
            throw ValidationException::withMessages(['payment' => __('payment_gateways.acecr.errors.invalid_callback')]);
        }

        $transaction = $payment->transactions()
            ->where('transaction_reference', $reference)
            ->where('status', PaymentTransactionStatusEnum::INITIATED)
            ->first();

        if ($transaction === null || ($transaction->gateway_response['paymentId'] ?? null) !== $paymentId) {
            throw ValidationException::withMessages(['payment' => __('payment_gateways.acecr.errors.invalid_callback')]);
        }

        $response = $this->send('GET', '/payments/'.$paymentId);
        if (! $response->successful() || $response->json('paymentId') !== $paymentId || ! $this->matchesPayment($payment, $reference, $response)) {
            throw new RuntimeException('ACECR could not confirm the matching payment.');
        }

        $status = $response->json('status');
        if (in_array($status, ['pending', 'redirected'], true)) {
            return $payment;
        }

        $paid = $status === 'paid';

        // These describe a capture that was returned afterwards: completing the
        // payment would grant access, failing it would hide that money moved.
        // The caller runs inside DB::transaction(), so throwing would roll this
        // record back; leave the attempt INITIATED and flag it for review instead.
        if (! $paid && in_array($status, self::POST_PAYMENT_STATUSES, true)) {
            $transaction->update([
                'gateway_response' => ['paymentId' => $paymentId, 'status' => $status, 'referenceId' => $response->json('referenceId')],
                'error_code'       => $status,
            ]);

            Log::warning('ACECR returned a post-payment status; the payment needs manual review', [
                'payment_uuid' => $payment->uuid,
                'status'       => $status,
            ]);

            return $payment;
        }

        if (! $paid && ! in_array($status, ['failed', 'canceled', 'expired', 'imported'], true)) {
            throw new RuntimeException('ACECR returned an unrecognized payment status.');
        }

        $bankReference = $response->json('referenceId');
        $transaction->update([
            'status'           => $paid ? PaymentTransactionStatusEnum::COMPLETED : PaymentTransactionStatusEnum::FAILED,
            'gateway_response' => ['paymentId' => $paymentId, 'status' => $status, 'referenceId' => $bankReference],
            'completed_at'     => now(),
            'error_code'       => $paid ? null : $status,
        ]);
        $payment->update([
            'status'                 => $paid ? PaymentStatusEnum::COMPLETED : PaymentStatusEnum::FAILED,
            'last_gateway_reference' => $paid && (is_string($bankReference) || is_int($bankReference)) ? (string) $bankReference : $payment->last_gateway_reference,
            'last_attempted_at'      => now(),
        ]);

        if ($paid) {
            PaymentCompletedEvent::dispatch($payment);
        }

        return $payment;
    }

    /** @param array<string, mixed> $callbackData */
    private function hasValidCallbackSignature(array $callbackData): bool
    {
        $signature = $callbackData['signature'] ?? null;
        $timestamp = $this->decimal($callbackData['ts'] ?? null);
        if (! is_string($signature) || preg_match('/\A[0-9a-f]{64}\z/', $signature) !== 1 || $timestamp === null
                                    || abs(now()->timestamp - (int) $timestamp) > self::CALLBACK_TOLERANCE_SECONDS) {
            return false;
        }

        unset($callbackData['signature']);
        ksort($callbackData, SORT_STRING);
        foreach ($callbackData as $value) {
            if (! is_string($value) && ! is_int($value) && $value !== null) {
                return false;
            }
        }

        // Laravel converts empty form values to null; the provider signs them as empty strings.
        $canonical = urldecode(http_build_query(array_map(static fn ($value): string => (string) $value, $callbackData), '', '&'));
        $expected  = hash_hmac('sha256', $timestamp.'.'.$canonical, $this->credential('webhook_secret'));

        return hash_equals($expected, $signature);
    }

    private function matchesPayment(Payment $payment, string $reference, Response $response): bool
    {
        return $response->json('orderId') === $reference && $this->decimal($response->json('amount')) === (string) $payment->amount;
    }

    private function isHostedPaymentUrl(string $url): bool
    {
        $hosted = parse_url($url);
        $api    = parse_url(config('payments.acecr_rest.api_url'));

        return filter_var($url, FILTER_VALIDATE_URL) !== false && ($hosted['scheme'] ?? null)                                                       === 'https'
                                                               && isset($hosted['host'], $api['host']) && strcasecmp($hosted['host'], $api['host']) === 0
                                                               && ($hosted['port'] ?? 443)                                                          === ($api['port'] ?? 443)
                                                               && ! isset($hosted['user']) && ! isset($hosted['pass']) && ! isset($hosted['fragment'])
                                                               && preg_match('#\A/pay/[A-Za-z0-9._~-]+\z#', $hosted['path'] ?? '') === 1;
    }

    /**
     * The provider explains every refusal in `{error: {code, message}}`; dropping it
     * collapses DUPLICATE_ORDER, INVALID_CALLBACK_URL, GATEWAY_NOT_AVAILABLE and the
     * limit errors into a bare status code.
     */
    private function providerError(Response $response): string
    {
        $code    = $response->json('error.code');
        $message = $response->json('error.message');

        if (is_string($code) || is_string($message)) {
            $code    = is_string($code) ? mb_trim($code) : '';
            $message = is_string($message) ? mb_trim($message) : '';

            return mb_trim($code.': '.$message, ' :');
        }

        $collapsed = preg_replace('/\s+/u', ' ', $response->body());
        $excerpt   = is_string($collapsed) ? mb_trim($collapsed) : '';

        return mb_substr($excerpt, 0, 200);
    }

    /**
     * A dropped connection is the one case the guide says to retry, and only with
     * the same Idempotency-Key so a payment that did land is reused, not duplicated.
     */
    private function sendWithRetry(string $method, string $path, string $body = '', ?string $idempotencyKey = null): Response
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return $this->send($method, $path, $body, $idempotencyKey);
            } catch (ConnectionException $exception) {
                if ($attempt >= 3) {
                    throw $exception;
                }

                usleep(200_000 * $attempt);
            }
        }
    }

    private function send(string $method, string $path, string $body = '', ?string $idempotencyKey = null): Response
    {
        $timestamp = (string) now()->timestamp;
        $request   = Http::acceptJson()->connectTimeout(3)->timeout(10)->withoutRedirecting()->withHeaders([
            'X-Api-Key'   => $this->credential('api_key'),
            'X-Timestamp' => $timestamp,
            'X-Signature' => hash_hmac('sha256', $timestamp.'.'.$body, $this->credential('api_secret')),
        ]);
        $baseUrl = config('payments.acecr_rest.api_url');
        if (! is_string($baseUrl) || filter_var($baseUrl, FILTER_VALIDATE_URL) === false
                                  || parse_url($baseUrl, PHP_URL_SCHEME) !== 'https') {
            throw new RuntimeException('ACECR REST requires an HTTPS API URL.');
        }
        $url = mb_rtrim($baseUrl, '/').$path;

        return $method === 'GET'
            ? $request->get($url)
            : $request->withHeaders(['Idempotency-Key' => $idempotencyKey])->withBody($body, 'application/json')->post($url);
    }

    private function credential(string $key): string
    {
        $stored     = data_get($this->settingsService->get(PaymentMethodEnum::ACECR_GATEWAY->settingKey()), 'config.'.$key);
        $credential = is_string($stored) && mb_trim($stored) !== '' ? $stored : config('payments.acecr_rest.'.$key);
        if (! is_string($credential) || mb_trim($credential) === '') {
            throw new RuntimeException('ACECR REST credentials are not configured.');
        }

        return $credential;
    }

    private function decimal(mixed $value): ?string
    {
        return (is_int($value) || is_string($value)) && preg_match('/\A[0-9]{1,19}\z/', (string) $value) === 1 ? (string) $value : null;
    }
}
