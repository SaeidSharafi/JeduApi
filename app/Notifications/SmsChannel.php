<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Actions\Notification\SendCustomerNotificationAction;
use App\Contracts\Notifications\CustomerNotificationContract;
use App\Contracts\Sms\SmsProviderContract;
use App\Enums\Sms\SmsDeliveryEnum;
use App\Enums\Sms\SmsMechanismEnum;
use App\Enums\Sms\SmsNotificationOptionEnum;
use App\Enums\Sms\SmsSkipReasonEnum;
use App\Enums\System\SettingKeyEnum;
use App\Models\NotificationDelivery;
use App\Services\SettingsService;
use App\Services\Sms\SmsManager;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

final class SmsChannel
{
    public function __construct(
        private readonly SettingsService $settings,
        private readonly SmsManager $manager,
        private readonly SendCustomerNotificationAction $deliveries,
    ) {}

    /**
     * Send the given notification.
     *
     * Gating happens here, at send time: a queued notification can outlive an
     * admin toggle, so the option, the active gateway and the mechanism are
     * resolved when the message is actually sent. A message whose type maps to
     * a configurable option obeys it; a disabled option skips, a configured
     * pattern wins over free text, and an `instant` option on a provider with
     * neither a pattern nor a service line skips rather than degrading to bulk.
     *
     * @param  OtpSmsNotification|Notification  $notification
     */
    public function send(object $notifiable, Notification $notification): void
    {
        if (! $to = $notifiable->routeNotificationFor('sms', $notification)) {
            return;
        }

        $message = $notification->toSms($notifiable);

        if (! $message instanceof SmsMessage) {
            Log::error('Notification did not return an SmsMessage object.', ['notification' => $notification::class]);

            return;
        }

        $delivery = $notification instanceof CustomerNotificationContract
            ? $this->deliveries->claim($notifiable, $notification, 'sms')
            : null;

        if ($notification instanceof CustomerNotificationContract && $delivery === null) {
            return;
        }

        $option   = SmsNotificationOptionEnum::fromLogType($message->type);
        $content  = $message->content ?? '';
        $settings = $option?->resolvedSettings($this->storedOptions()[$option->value] ?? null);

        if ($option instanceof SmsNotificationOptionEnum && $settings !== null && ! $settings['enabled']) {
            $this->manager->attemptProvider()->recordSkipped($to, $content, $message->type, SmsSkipReasonEnum::OPTION_DISABLED);
            $this->settle($delivery, SmsSkipReasonEnum::OPTION_DISABLED->value);

            return;
        }

        $provider = $this->manager->provider();

        if ($provider === null) {
            $this->manager->attemptProvider()->recordSkipped($to, $content, $message->type, SmsSkipReasonEnum::GATEWAY_DISABLED);
            $this->settle($delivery, SmsSkipReasonEnum::GATEWAY_DISABLED->value);

            return;
        }

        $mechanism = $this->resolveMechanism($option, $settings, $content, $provider);

        if ($mechanism === null) {
            $deliveryIntent = $option instanceof SmsNotificationOptionEnum && $settings !== null
                ? (SmsDeliveryEnum::tryFrom($settings['delivery']) ?? $option->delivery())
                : SmsDeliveryEnum::BULK;

            $reason = $content === '' && $deliveryIntent === SmsDeliveryEnum::BULK
                ? SmsSkipReasonEnum::EMPTY_MESSAGE
                : SmsSkipReasonEnum::PATTERN_MISSING;

            $this->manager->attemptProvider()->recordSkipped($to, $content, $message->type, $reason);
            $this->settle($delivery, $reason->value);

            return;
        }

        try {
            $result = match ($mechanism) {
                SmsMechanismEnum::PATTERN => $provider->sendPatternMessage(
                    pattern: $option->patternFor($settings),
                    values: $message->parameters,
                    to: $to,
                    optionKey: $message->type,
                ),
                SmsMechanismEnum::SERVICE_TEXT => $provider->sendServiceText($to, $content, $message->type),
                SmsMechanismEnum::BULK_TEXT    => $provider->sendBulkText($to, $content, $message->type),
            };
        } catch (Throwable $exception) {
            if ($delivery !== null) {
                $this->deliveries->markFailed($delivery, $exception->getMessage());
            }

            throw $exception;
        }

        if ($result->ok) {
            if ($delivery !== null) {
                $this->deliveries->markSent($delivery);
            }

            return;
        }

        if ($result->skipped) {
            $this->settle($delivery, $result->error ?? 'provider_skipped');

            return;
        }

        if ($delivery !== null) {
            $this->deliveries->markFailed($delivery, $result->error ?? 'sms_failed');
        }

        throw new RuntimeException($result->error ?? 'SMS sending failed');
    }

    /**
     * @param  array{enabled: bool, pattern_code: string, delivery: string, text_template: ?string}|null  $settings
     */
    private function resolveMechanism(?SmsNotificationOptionEnum $option, ?array $settings, string $content, SmsProviderContract $provider): ?SmsMechanismEnum
    {
        if (! $option instanceof SmsNotificationOptionEnum || $settings === null) {
            return $content === '' || ! in_array(SmsMechanismEnum::BULK_TEXT, $provider->mechanisms(), true)
                ? null
                : SmsMechanismEnum::BULK_TEXT;
        }

        if ($option->patternFor($settings) !== null && in_array(SmsMechanismEnum::PATTERN, $provider->mechanisms(), true)) {
            return SmsMechanismEnum::PATTERN;
        }

        $delivery = SmsDeliveryEnum::tryFrom($settings['delivery']) ?? $option->delivery();

        if ($delivery === SmsDeliveryEnum::INSTANT && in_array(SmsMechanismEnum::SERVICE_TEXT, $provider->mechanisms(), true)) {
            return SmsMechanismEnum::SERVICE_TEXT;
        }

        if ($delivery === SmsDeliveryEnum::BULK && in_array(SmsMechanismEnum::BULK_TEXT, $provider->mechanisms(), true) && $content !== '') {
            return SmsMechanismEnum::BULK_TEXT;
        }

        return null;
    }

    private function settle(?NotificationDelivery $delivery, string $reason): void
    {
        if ($delivery === null) {
            return;
        }

        $this->deliveries->markSkipped($delivery, $reason);
    }

    /**
     * The raw stored notification-option map, before any per-option defaults.
     *
     * @return array<string, mixed>
     */
    private function storedOptions(): array
    {
        $stored = $this->settings->get(SettingKeyEnum::SMS_NOTIFICATIONS);

        return is_array($stored) ? $stored : [];
    }
}
