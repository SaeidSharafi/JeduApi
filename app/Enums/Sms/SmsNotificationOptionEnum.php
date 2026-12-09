<?php

declare(strict_types=1);

namespace App\Enums\Sms;

use App\Data\Sms\PatternRef;

/**
 * The transactional SMS notification options the admin panel can configure.
 *
 * Declaration order is the panel order, so cases follow the customer journey:
 * sign-in, then the order story (registered → paid → confirmed → refunded),
 * then the access story it opens (ready → delayed → expiring), then the wallet.
 *
 * Adding an option is a backend-only change: add a case here, its
 * `config/sms.php` block and its `sms.notifications.<value>.label` translation,
 * and the read endpoint returns it in declaration order.
 */
enum SmsNotificationOptionEnum: string
{
    case OTP                      = 'otp';
    case ORDER_REGISTERED         = 'order_registered';
    case ORDER_PAID               = 'order_paid';
    case ORDER_COMPLETED          = 'order_completed';
    case REFUND_COMPLETED         = 'refund_completed';
    case ENROLLMENT_READY         = 'enrollment_ready';
    case PROVISIONING_DELAYED     = 'provisioning_delayed';
    case ACCESS_EXPIRING          = 'access_expiring';
    case WALLET_TOPUP             = 'wallet_topup';
    case WALLET_CAMPAIGN_CREDITED = 'wallet_campaign_credited';

    /**
     * The option governing an outgoing message type, or `null` when the type is
     * not configurable — an ad-hoc send stays ungated.
     */
    public static function fromLogType(string $logType): ?self
    {
        foreach (self::cases() as $option) {
            if ($option->logType() === $logType) {
                return $option;
            }
        }

        return null;
    }

    /**
     * Configuration-derived defaults, used until the option is saved.
     *
     * @return array<string, mixed>
     */
    public function defaultConfig(): array
    {
        return config('sms.notifications.'.$this->value, []);
    }

    /**
     * Merge one stored option over the configuration defaults, field by field.
     *
     * The stored row wins where it declares a field, so a never-saved option
     * still resolves a complete `enabled` / `pattern_code` pair. Stored keys the
     * configuration does not declare are dropped: only the documented fields
     * are part of the contract.
     *
     * @return array{enabled: bool, pattern_code: string}
     */
    public function resolve(mixed $storedOption): array
    {
        $settings = $this->resolvedSettings($storedOption);

        return [
            'enabled'      => $settings['enabled'],
            'pattern_code' => $settings['pattern_code'],
        ];
    }

    /**
     * The full effective settings.
     *
     * Every option is informational, so a pattern code is the only delivery
     * path it has; there is no free-text template to fall back to.
     *
     * @return array{enabled: bool, pattern_code: string}
     */
    public function resolvedSettings(mixed $storedOption): array
    {
        $defaults     = $this->defaultConfig();
        $storedOption = is_array($storedOption) ? array_intersect_key($storedOption, $defaults) : [];
        $settings     = array_merge($defaults, $storedOption);

        return [
            'enabled'      => (bool) ($settings['enabled'] ?? false),
            'pattern_code' => (string) ($settings['pattern_code'] ?? ''),
        ];
    }

    /**
     * The pattern configured for this option.
     *
     * One pattern code per option: only one provider is enabled at a time, so a
     * provider switch means re-entering the codes, which is a deliberate admin
     * action rather than a per-provider matrix to maintain.
     *
     * @param  array{pattern_code: string}  $settings
     */
    public function patternFor(array $settings): ?PatternRef
    {
        $code = (string) ($settings['pattern_code'] ?? '');

        if ($code === '') {
            return null;
        }

        return new PatternRef(code: $code, variables: $this->defaultVariables());
    }

    /**
     * The semantic variables this option's patterns may reference, in the order
     * a pattern author should define them.
     *
     * @return list<string>
     */
    public function defaultVariables(): array
    {
        return match ($this) {
            self::OTP                      => ['code'],
            self::REFUND_COMPLETED         => ['name', 'order_id', 'amount'],
            self::ORDER_PAID               => ['name', 'order_id', 'amount'],
            self::ORDER_REGISTERED         => ['name', 'order_id'],
            self::ORDER_COMPLETED          => ['name', 'course'],
            self::ENROLLMENT_READY         => ['name', 'course'],
            self::WALLET_TOPUP             => ['name', 'amount'],
            self::WALLET_CAMPAIGN_CREDITED => ['name', 'amount'],
            self::PROVISIONING_DELAYED     => ['name', 'course'],
            self::ACCESS_EXPIRING          => ['name', 'course', 'days'],
        };
    }

    /**
     * Sample values for this option's variables.
     *
     * The single source for the examples the panel shows and for what the admin
     * test send puts into the pattern, so the two can never disagree.
     *
     * @return array<string, int|string>
     */
    public function sampleValues(): array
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

        foreach ($this->defaultVariables() as $name) {
            $values[$name] = $samples[$name] ?? '';
        }

        return $values;
    }

    /**
     * The option's variables as the panel lists them, with a translated label
     * and a sample value per placeholder.
     *
     * @return list<array{key: string, label: string, example: int|string}>
     */
    public function variables(): array
    {
        $samples = $this->sampleValues();

        return array_map(
            fn (string $name): array => [
                'key'     => $name,
                'label'   => (string) __("sms.variables.{$name}.label"),
                'example' => $samples[$name],
            ],
            $this->defaultVariables(),
        );
    }

    /**
     * Translated display label for the admin panel.
     */
    public function label(): string
    {
        return __("sms.notifications.{$this->value}.label");
    }

    /**
     * When the customer actually receives this SMS, in business terms.
     *
     * Answers "when is it sent?", not "does a toggle exist": the panel shows it
     * beside the option so an admin can decide whether to enable it.
     */
    public function description(): string
    {
        return (string) __("sms.notifications.{$this->value}.description");
    }

    /**
     * The outgoing `SmsMessage` type this option governs.
     *
     * Matches the contract's `log_type` column, so the send path can find the
     * option an outgoing message belongs to from the type it already carries.
     */
    public function logType(): string
    {
        return match ($this) {
            self::OTP                      => 'OTP',
            self::REFUND_COMPLETED         => 'REFUND',
            self::ORDER_PAID               => 'ORDER',
            self::ORDER_REGISTERED         => 'ORDER_REGISTERED',
            self::ORDER_COMPLETED          => 'ORDER_COMPLETED',
            self::ENROLLMENT_READY         => 'ENROLLMENT',
            self::WALLET_TOPUP             => 'WALLET_TOPUP',
            self::WALLET_CAMPAIGN_CREDITED => 'WALLET',
            self::PROVISIONING_DELAYED     => 'ACCESS_DELAY',
            self::ACCESS_EXPIRING          => 'ACCESS_EXPIRING',
        };
    }

    /**
     * Whether the resolved settings let this option deliver.
     *
     * Every option is informational and therefore pattern-only, so the pattern
     * code the provider requires is always mandatory. Shared by the admin
     * `state.configured` badge and the runtime option gate so the two cannot
     * disagree.
     *
     * @param  array{enabled: bool, pattern_code: string}  $settings
     */
    public function isConfigured(array $settings): bool
    {
        return $settings['pattern_code'] !== '';
    }
}
