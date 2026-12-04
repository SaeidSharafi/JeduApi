<?php

declare(strict_types=1);

namespace App\Actions\Admin\Settings\Sms;

use App\Data\Admin\Settings\Sms\SendTestSmsData;
use App\Data\Sms\SmsSendResult;
use App\Enums\Sms\SmsMechanismEnum;
use App\Enums\Sms\SmsNotificationOptionEnum;
use App\Enums\System\SettingKeyEnum;
use App\Services\SettingsService;
use App\Services\Sms\SmsManager;
use Illuminate\Validation\ValidationException;

/**
 * Sends one test message for a notification option.
 *
 * It deliberately bypasses the option's `enabled` flag: the reason to test is
 * to validate a pattern before switching it on. The provider's sandbox switch
 * still applies, and the attempt is written to `sms_logs` like any other send.
 */
final class SendTestSmsAction
{
    public function __construct(
        private readonly SettingsService $settings,
        private readonly SmsManager $manager,
    ) {}

    /**
     * @return array{ok: bool, mechanism: string, provider_message_id: ?string, http_status: ?int, error: ?string}
     */
    public function handle(SmsNotificationOptionEnum $option, SendTestSmsData $data): array
    {
        $provider = $this->manager->provider();

        if ($provider === null) {
            throw ValidationException::withMessages([
                'gateway' => __('sms.errors.test_gateway_missing'),
            ]);
        }

        $settings = $option->resolvedSettings($this->storedOptions()[$option->value] ?? null);
        $pattern  = $option->patternFor($settings);
        $values   = $this->sampleValues($option, $data->variables);

        if ($pattern !== null) {
            $result = $provider->sendPatternMessage($pattern, $values, $data->phone, 'TEST');

            return $this->result($result, SmsMechanismEnum::PATTERN);
        }

        if ($option->requiresPattern()) {
            throw ValidationException::withMessages([
                'pattern_code' => __('sms.errors.test_pattern_missing', ['option' => $option->label()]),
            ]);
        }

        if (! $this->manager->supports(SmsMechanismEnum::BULK_TEXT)) {
            throw ValidationException::withMessages([
                'pattern_code' => __('sms.errors.test_provider_unsupported'),
            ]);
        }

        $text = $settings['text_template'] ?? __('sms.test_message', ['option' => $option->label()]);

        return $this->result(
            $provider->sendBulkText($data->phone, $text, 'TEST'),
            SmsMechanismEnum::BULK_TEXT,
        );
    }

    /**
     * @param  array<string, int|string>  $overrides
     * @return array<string, int|string>
     */
    private function sampleValues(SmsNotificationOptionEnum $option, array $overrides): array
    {
        $samples = [
            'code'     => '123456',
            'name'     => 'مشتری نمونه',
            'course'   => 'دوره نمونه',
            'order_id' => 1,
            'amount'   => 100000,
            'days'     => 7,
        ];

        $values = [];

        foreach ($option->defaultVariables() as $name) {
            $values[$name] = $overrides[$name] ?? $samples[$name] ?? '';
        }

        return $values;
    }

    /**
     * @return array{ok: bool, mechanism: string, provider_message_id: ?string, http_status: ?int, error: ?string}
     */
    private function result(SmsSendResult $result, SmsMechanismEnum $mechanism): array
    {
        return [
            'ok'                  => $result->ok,
            'mechanism'           => $mechanism->value,
            'provider_message_id' => $result->providerMessageId,
            'http_status'         => $result->httpStatus,
            'error'               => $result->error,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function storedOptions(): array
    {
        $stored = $this->settings->get(SettingKeyEnum::SMS_NOTIFICATIONS);

        return is_array($stored) ? $stored : [];
    }
}
