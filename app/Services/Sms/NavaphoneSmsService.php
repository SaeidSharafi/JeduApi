<?php

declare(strict_types=1);

namespace App\Services\Sms;

use App\Contracts\Sms\SmsProviderContract;
use App\Data\Sms\PatternRef;
use App\Data\Sms\SmsSendResult;
use App\Enums\Sms\SmsGatewayEnum;
use App\Enums\Sms\SmsMechanismEnum;
use App\Enums\Sms\SmsSkipReasonEnum;
use App\Enums\System\SettingKeyEnum;
use App\Models\SmsLog;
use App\Services\SettingsService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

final class NavaphoneSmsService implements SmsProviderContract
{
    private ?string $apiKey = null;

    private null|int|string $from = null;

    public function __construct(private readonly SettingsService $settings) {}

    public function key(): SmsGatewayEnum
    {
        return SmsGatewayEnum::NAVAPHONE;
    }

    /**
     * @return list<SmsMechanismEnum>
     */
    public function mechanisms(): array
    {
        return [SmsMechanismEnum::PATTERN];
    }

    public function isConfigured(): bool
    {
        $gateway = $this->resolveGatewaySettings();

        return $gateway['enabled'] && $gateway['api_key'] !== null && $gateway['api_key'] !== '' && $this->senderFrom($gateway) !== '';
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
     * @param  array<int, string>|string  $to
     */
    public function recordSkipped(array|string $to, string $content, string $type, SmsSkipReasonEnum $reason): void
    {
        $gateway = $this->resolveGatewaySettings();

        $this->writeSkip($to, $content, $type, $this->senderFrom($gateway), $reason);
    }

    /**
     * @param  array<string, int|string>  $values
     */
    public function sendPatternMessage(PatternRef $pattern, array $values, string $to, string $optionKey): SmsSendResult
    {
        $gateway     = $this->resolveGatewaySettings();
        $from        = $this->senderFrom($gateway);
        $patternCode = mb_trim($pattern->code);

        $apiKey = $this->apiKey ?? $gateway['api_key'];

        if (! $gateway['enabled']) {
            $this->writeSkip($to, '', $optionKey, $from, SmsSkipReasonEnum::GATEWAY_DISABLED);

            return SmsSendResult::skipped(SmsSkipReasonEnum::GATEWAY_DISABLED->value);
        }

        if ($apiKey === null || $apiKey === '' || $from === '') {
            $this->writeSkip($to, '', $optionKey, $from, SmsSkipReasonEnum::NOT_CONFIGURED);

            return SmsSendResult::skipped(SmsSkipReasonEnum::NOT_CONFIGURED->value);
        }

        if (! preg_match('/^[0-9]+$/D', $patternCode) || (int) $patternCode <= 0) {
            $this->writeSkip($to, '', $optionKey, $from, SmsSkipReasonEnum::INVALID_PATTERN);

            return SmsSendResult::skipped(SmsSkipReasonEnum::INVALID_PATTERN->value);
        }

        $parameters = [];

        foreach ($pattern->variables as $name) {
            if (array_key_exists($name, $values)) {
                $parameters[] = ['name' => $name, 'value' => (string) $values[$name]];
            }
        }

        $templateId = (int) $patternCode;
        $body       = [
            'src_phone'   => $from,
            'template_id' => $templateId,
            'phone'       => $to,
            'parameters'  => $parameters,
        ];

        if ($gateway['sandbox']) {
            $messageId = 'Sandbox_'.randomNumber(10);

            $this->record(
                status: 200,
                data: ['template_id' => $templateId, 'parameters' => $parameters, 'message_id' => $messageId],
                content: '',
                type: $optionKey,
                to: $to,
                from: $from,
            );

            return SmsSendResult::success($messageId, 200);
        }

        $response = Http::baseUrl('https://navaphone.com')
            ->withHeaders(['Authorization' => $apiKey])
            ->acceptJson()
            ->post('/sms/api/v2/send/pattern', $body);

        $parsedBody     = $response->json();
        $rawBody        = $this->truncate($response->body());
        $httpStatus     = $response->status();
        $providerStatus = is_array($parsedBody) && isset($parsedBody['status']) && is_numeric($parsedBody['status'])
            ? (int) $parsedBody['status']
            : null;
        $providerMessage = is_array($parsedBody) && is_string($parsedBody['message'] ?? null)
            ? $parsedBody['message']
            : '';

        $this->record(
            status: $response->successful() ? ($providerStatus ?? $httpStatus) : $httpStatus,
            data: $parsedBody,
            content: '',
            type: $optionKey,
            to: $to,
            from: $from,
        );

        if (! $response->successful()) {
            Log::error('SMS sending failed', [
                'status'  => $httpStatus,
                'message' => $parsedBody,
                'to'      => $to,
                'from'    => $from,
            ]);

            $authError = match ($httpStatus) {
                401     => __('sms.errors.navatel_unauthorized'),
                403     => __('sms.errors.navatel_forbidden'),
                default => null,
            };

            if ($authError !== null) {
                return SmsSendResult::failure($authError, $httpStatus, $rawBody);
            }

            $response->throw();

            return SmsSendResult::failure('HTTP '.$httpStatus, $httpStatus, $rawBody);
        }

        if ($providerStatus !== 200) {
            Log::warning('Navaphone rejected the SMS', [
                'status'  => $providerStatus,
                'message' => $providerMessage,
                'to'      => $to,
                'from'    => $from,
            ]);

            $error = match (true) {
                $providerStatus === null => 'unexpected provider response',
                $providerMessage !== ''  => $providerMessage,
                default                  => $this->providerError($providerStatus),
            };

            return SmsSendResult::failure($error, $httpStatus, $rawBody);
        }

        return SmsSendResult::success(null, $httpStatus, $rawBody);
    }

    public function sendServiceText(string $to, string $text, string $optionKey): SmsSendResult
    {
        return SmsSendResult::skipped(SmsSkipReasonEnum::PROVIDER_UNSUPPORTED->value);
    }

    public function sendBulkText(string $to, string $text, string $optionKey): SmsSendResult
    {
        return SmsSendResult::skipped(SmsSkipReasonEnum::PROVIDER_UNSUPPORTED->value);
    }

    /**
     * Resolve this gateway's stored settings over config defaults.
     *
     * @return array{enabled: bool, api_key: string|null, from: string, pattern_from: string, sandbox: bool}
     */
    private function resolveGatewaySettings(): array
    {
        $gateway     = SmsGatewayEnum::NAVAPHONE;
        $settings    = $gateway->resolvedSettings($this->settings->get(SettingKeyEnum::SMS_NAVAPHONE));
        $apiKey      = $settings['api_key'] ?? null;
        $from        = (string) ($settings['from'] ?? '');
        $patternFrom = (string) ($settings['pattern_from'] ?? '');

        return [
            'enabled'      => (bool) ($settings['enabled'] ?? false),
            'api_key'      => is_string($apiKey) ? $apiKey : null,
            'from'         => $from,
            'pattern_from' => $patternFrom,
            'sandbox'      => (bool) ($settings['sandbox'] ?? false),
        ];
    }

    /**
     * @param  array{enabled: bool, api_key: string|null, from: string, pattern_from: string, sandbox: bool}  $gateway
     */
    private function senderFrom(array $gateway): string
    {
        if ($this->from !== null) {
            return (string) $this->from;
        }

        return $gateway['pattern_from'] !== '' ? $gateway['pattern_from'] : $gateway['from'];
    }

    /**
     * @param  array<int, string>|string  $to
     */
    private function writeSkip(array|string $to, string $content, string $type, string $from, SmsSkipReasonEnum $reason): void
    {
        $this->record(SmsLog::STATUS_SKIPPED, ['reason' => $reason->value], $content, $type, $to, $from);
    }

    /**
     * @param  array<int, string>|string  $to
     */
    private function record(int $status, mixed $data, string $content, string $type, array|string $to, string $from): void
    {
        SmsLog::create([
            'status'              => $status,
            'data'                => $data,
            'content'             => $content,
            'type'                => $type,
            'to'                  => $to,
            'from'                => $from,
            'sent_at'             => now(),
            'provider'            => SmsGatewayEnum::NAVAPHONE->value,
            'mechanism'           => SmsMechanismEnum::PATTERN->value,
            'provider_message_id' => null,
        ]);
    }

    private function truncate(string $body): string
    {
        return mb_substr($body, 0, 2000);
    }

    private function providerError(int $status): string
    {
        return match ($status) {
            1000    => 'No recipient or all recipients are blocked',
            1001    => 'Insufficient balance',
            1002    => 'Invalid destination number',
            1003    => 'Invalid file format',
            1005    => 'OTP rate limit exceeded for this phone',
            1006    => 'OTP has already been sent for this phone',
            1007    => 'Template does not exist',
            500     => 'Navaphone server error',
            default => 'provider error '.$status,
        };
    }
}
