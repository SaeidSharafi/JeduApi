<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\Sms\SmsProviderContract;
use App\Data\Sms\PatternRef;
use App\Data\Sms\SmsSendResult;
use App\Enums\Sms\SmsGatewayEnum;
use App\Enums\Sms\SmsMechanismEnum;
use App\Enums\Sms\SmsSkipReasonEnum;
use App\Models\SmsLog;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

final class IpPanelSmsService implements SmsProviderContract
{
    private string $baseUrl = 'https://api2.ippanel.com/api/v1';

    private ?string $apiKey = null;

    private null|int|string $from = null;

    public function __construct(private readonly SettingsService $settings) {}

    public function key(): SmsGatewayEnum
    {
        return SmsGatewayEnum::IPPANEL;
    }

    /**
     * @return list<SmsMechanismEnum>
     */
    public function mechanisms(): array
    {
        $mechanisms = [SmsMechanismEnum::PATTERN, SmsMechanismEnum::BULK_TEXT];

        if ($this->serviceLineEnabled()) {
            $mechanisms[] = SmsMechanismEnum::SERVICE_TEXT;
        }

        return $mechanisms;
    }

    public function isConfigured(): bool
    {
        $gateway = $this->resolveGatewaySettings();

        return $gateway['enabled']
            && $gateway['api_key'] !== null
            && $gateway['api_key'] !== ''
            && $gateway['from']    !== '';
    }

    public function setApiKey(string $apiKey): void
    {
        $this->apiKey = $apiKey;
    }

    public function setFrom(int|string $from): void
    {
        $this->from = $from;
    }

    /**
     * Record an attempt a notification option blocked before the gateway was
     * consulted.
     *
     * Public because `SmsChannel` owns the option gate; both gates write the
     * same `sms_logs` shape, including the sender the attempt would have used.
     *
     * @param  array<int, string>|string  $to
     */
    public function recordSkipped(array|string $to, string $content, string $type, SmsSkipReasonEnum $reason): void
    {
        $this->writeSkip($to, $content, $type, $this->senderFrom($this->resolveGatewaySettings(), SmsMechanismEnum::BULK_TEXT), $reason, SmsMechanismEnum::BULK_TEXT);
    }

    /**
     * Contract entry point for a pattern send.
     *
     * @param  array<string, int|string>  $values
     */
    public function sendPatternMessage(PatternRef $pattern, array $values, string $to, string $optionKey): SmsSendResult
    {
        $parameters = [];

        foreach ($pattern->variables as $name) {
            if (array_key_exists($name, $values)) {
                // IPPanel types every pattern variable as a string.
                $parameters[$name] = (string) $values[$name];
            }
        }

        return $this->dispatchPattern($pattern->code, $parameters, $to, $optionKey, SmsMechanismEnum::PATTERN);
    }

    public function sendServiceText(string $to, string $text, string $optionKey): SmsSendResult
    {
        return $this->dispatchText([$to], $text, $optionKey, SmsMechanismEnum::SERVICE_TEXT);
    }

    public function sendBulkText(string $to, string $text, string $optionKey): SmsSendResult
    {
        return $this->dispatchText([$to], $text, $optionKey, SmsMechanismEnum::BULK_TEXT);
    }

    /**
     * Legacy free-text send kept for callers that predate the contract.
     *
     * @param  array<int, string>  $to
     */
    public function send(array $to, string $message, string $type = 'custom'): void
    {
        $result = $this->dispatchText($to, $message, $type, SmsMechanismEnum::BULK_TEXT);

        if (! $result->ok && ! $result->skipped) {
            throw new RuntimeException($result->error ?? 'SMS sending failed');
        }
    }

    /**
     * Legacy pattern send kept for callers that predate the contract.
     *
     * @param  array<string, mixed>  $parameters
     */
    public function sendPattern(string $pattern, array $parameters, string $to, string $message = '', string $type = 'pattern'): void
    {
        $result = $this->dispatchPattern($pattern, $parameters, $to, $type, SmsMechanismEnum::PATTERN);

        if (! $result->ok && ! $result->skipped) {
            throw new RuntimeException($result->error ?? 'SMS sending failed');
        }
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    private function dispatchPattern(string $pattern, array $parameters, string $to, string $type, SmsMechanismEnum $mechanism): SmsSendResult
    {
        $config = $this->sendConfig($to, '', $type, $mechanism);

        if ($config === null) {
            return SmsSendResult::skipped('provider unavailable');
        }

        if ($config['sandbox']) {
            $messageId = 'Sandbox_'.randomNumber(10);

            $this->record(
                status: 200,
                data: ['pattern' => $pattern, 'parameters' => $parameters, 'message_id' => $messageId],
                content: '',
                type: $type,
                to: $to,
                from: $config['from'],
                mechanism: $mechanism,
                providerMessageId: $messageId,
            );

            return SmsSendResult::success($messageId, 200);
        }

        $response = Http::baseUrl($this->baseUrl)
            ->withHeaders(['apikey' => $config['api_key']])
            ->post('/sms/pattern/normal/send', [
                'code'      => $pattern,
                'sender'    => $config['from'],
                'recipient' => $to,
                'variable'  => $parameters,
            ]);

        $messageId = $response->json('data.message_id') ?? $response->json('message_id');
        $body      = $this->truncate($response->body());

        $this->record(
            status: $response->status(),
            data: $response->json(),
            content: '',
            type: $type,
            to: $to,
            from: $config['from'],
            mechanism: $mechanism,
            providerMessageId: is_scalar($messageId) ? (string) $messageId : null,
        );

        if ($response->failed()) {
            Log::error('SMS sending failed', [
                'pattern' => $pattern,
                'type'    => $type,
                'status'  => $response->status(),
                'message' => $response->json(),
                'to'      => $to,
                'from'    => $config['from'],
            ]);

            $response->throw();

            return SmsSendResult::failure('HTTP '.$response->status(), $response->status(), $body);
        }

        return SmsSendResult::success(is_scalar($messageId) ? (string) $messageId : null, $response->status(), $body);
    }

    /**
     * @param  array<int, string>|string  $to
     */
    private function dispatchText(array|string $to, string $message, string $type, SmsMechanismEnum $mechanism): SmsSendResult
    {
        $config = $this->sendConfig($to, $message, $type, $mechanism);

        if ($config === null) {
            return SmsSendResult::skipped('provider unavailable');
        }

        if ($config['sandbox']) {
            $messageId = 'Sandbox_'.randomNumber(10);

            $this->record(
                status: 200,
                data: ['message_id' => $messageId],
                content: $message,
                type: $type,
                to: $to,
                from: $config['from'],
                mechanism: $mechanism,
                providerMessageId: $messageId,
            );

            return SmsSendResult::success($messageId, 200);
        }

        $response = Http::baseUrl($this->baseUrl)
            ->withHeaders(['apikey' => $config['api_key']])
            ->post('/sms/send/webservice/single', [
                'sender'    => $config['from'],
                'recipient' => $to,
                'message'   => $message,
            ]);

        $messageId = $response->json('data.message_id') ?? $response->json('message_id');
        $body      = $this->truncate($response->body());

        $this->record(
            status: $response->status(),
            data: $response->json(),
            content: $message,
            type: $type,
            to: $to,
            from: $config['from'],
            mechanism: $mechanism,
            providerMessageId: is_scalar($messageId) ? (string) $messageId : null,
        );

        if ($response->failed()) {
            Log::error('SMS sending failed', [
                'status'  => $response->status(),
                'message' => $response->json(),
                'to'      => is_array($to) ? implode(',', $to) : $to,
                'from'    => $config['from'],
            ]);

            $response->throw();

            return SmsSendResult::failure('HTTP '.$response->status(), $response->status(), $body);
        }

        return SmsSendResult::success(is_scalar($messageId) ? (string) $messageId : null, $response->status(), $body);
    }

    private function serviceLineEnabled(): bool
    {
        return (bool) ($this->resolveGatewaySettings()['service_line'] ?? false);
    }

    /**
     * Resolve the credentials for one send, or record the attempt and return
     * `null` when the send must not be attempted.
     *
     * The gateway switch is a kill switch: a switched-off gateway blocks every
     * send before any HTTP call — including login codes — and the attempt is
     * recorded as skipped instead of throwing inside a queued notification job.
     * An unconfigured gateway is recorded the same way, so a missing credential
     * never surfaces as an unhandled queued-job error.
     *
     * @param  array<int, string>|string  $to
     * @return array{api_key: string, from: string, sandbox: bool}|null
     */
    private function sendConfig(array|string $to, string $content, string $type, SmsMechanismEnum $mechanism): ?array
    {
        $gateway = $this->resolveGatewaySettings();

        $apiKey = $this->apiKey ?? $gateway['api_key'];
        $from   = $this->senderFrom($gateway, $mechanism);

        if (! $gateway['enabled']) {
            $this->writeSkip($to, $content, $type, $from, SmsSkipReasonEnum::GATEWAY_DISABLED, $mechanism);

            return null;
        }

        if ($apiKey === null || $apiKey === '' || $from === '') {
            $this->writeSkip($to, $content, $type, $from, SmsSkipReasonEnum::NOT_CONFIGURED, $mechanism);

            return null;
        }

        return [
            'api_key' => $apiKey,
            'from'    => $from,
            'sandbox' => $gateway['sandbox'],
        ];
    }

    /**
     * Resolve the gateway credentials the send path uses.
     *
     * The stored `SettingKeyEnum::SMS_IPPANEL` row wins where it declares a
     * field (see `SmsGatewayEnum::resolvedSettings()`), so a key saved through
     * the settings API takes effect on the next send without a deployment; a
     * never-saved gateway falls back to `config/sms.php`.
     *
     * @return array{enabled: bool, from: string, pattern_from: string, text_from: string, api_key: string|null, sandbox: bool, service_line: bool}
     */
    private function resolveGatewaySettings(): array
    {
        $gateway  = SmsGatewayEnum::IPPANEL;
        $stored   = $this->settings->get($gateway->settingKey());
        $stored   = is_array($stored) ? $stored : [];
        $settings = $gateway->resolvedSettings($stored);

        $apiKey = $settings['api_key'] ?? null;

        // A legacy row only carries `from`; both lines follow it unless the
        // admin explicitly saved a separate pattern/text sender.
        $patternFrom = $settings['pattern_from'] ?: ($stored['from'] ?? $settings['from'] ?? '');
        $textFrom    = $settings['text_from'] ?: ($stored['from'] ?? $settings['from'] ?? '');

        return [
            'enabled'      => (bool) ($settings['enabled'] ?? false),
            'from'         => (string) ($settings['from'] ?? ''),
            'pattern_from' => (string) $patternFrom,
            'text_from'    => (string) $textFrom,
            'api_key'      => is_string($apiKey) ? $apiKey : null,
            'sandbox'      => (bool) ($settings['sandbox'] ?? false),
            'service_line' => (bool) ($settings['service_line'] ?? false),
        ];
    }

    /**
     * The sender a send or skip would use, honouring a runtime override.
     *
     * Pattern traffic and text traffic may live on different lines, so each
     * mechanism resolves its own number and falls back to the default `from`.
     *
     * @param  array{enabled: bool, from: string, pattern_from: string, text_from: string, api_key: string|null, sandbox: bool, service_line: bool}  $gateway
     */
    private function senderFrom(array $gateway, SmsMechanismEnum $mechanism): string
    {
        if ($this->from !== null) {
            return (string) $this->from;
        }

        $sender = $mechanism === SmsMechanismEnum::PATTERN ? $gateway['pattern_from'] : $gateway['text_from'];

        return $sender !== '' ? $sender : $gateway['from'];
    }

    /**
     * @param  array<int, string>|string  $to
     */
    private function writeSkip(array|string $to, string $message, string $type, string $from, SmsSkipReasonEnum $reason, SmsMechanismEnum $mechanism): void
    {
        $this->record(SmsLog::STATUS_SKIPPED, ['reason' => $reason->value], $message, $type, $to, $from, $mechanism);
    }

    /**
     * @param  array<int, string>|string  $to
     */
    private function record(
        int $status,
        mixed $data,
        string $content,
        string $type,
        array|string $to,
        string $from,
        SmsMechanismEnum $mechanism,
        ?string $providerMessageId = null,
    ): void {
        SmsLog::create([
            'status'              => $status,
            'data'                => $data,
            'content'             => $content,
            'type'                => $type,
            'to'                  => $to,
            'from'                => $from,
            'sent_at'             => now(),
            'provider'            => SmsGatewayEnum::IPPANEL->value,
            'mechanism'           => $mechanism->value,
            'provider_message_id' => $providerMessageId,
        ]);
    }

    private function truncate(string $body): string
    {
        return mb_substr($body, 0, 2000);
    }
}
