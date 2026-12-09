<?php

declare(strict_types=1);

use App\Enums\Sms\SmsNotificationOptionEnum;

mutates(SmsNotificationOptionEnum::class);

describe('SmsNotificationOptionEnum', function (): void {
    it('maps every option to the outgoing message type it governs', function (): void {
        expect(SmsNotificationOptionEnum::OTP->logType())->toBe('OTP')
            ->and(SmsNotificationOptionEnum::REFUND_COMPLETED->logType())->toBe('REFUND')
            ->and(SmsNotificationOptionEnum::ORDER_PAID->logType())->toBe('ORDER')
            ->and(SmsNotificationOptionEnum::ENROLLMENT_READY->logType())->toBe('ENROLLMENT')
            ->and(SmsNotificationOptionEnum::WALLET_CAMPAIGN_CREDITED->logType())->toBe('WALLET');
    });

    it('resolves every message type back to its option', function (): void {
        foreach (SmsNotificationOptionEnum::cases() as $option) {
            expect(SmsNotificationOptionEnum::fromLogType($option->logType()))->toBe($option);
        }
    });

    it('returns null for a message type with no configurable option', function (): void {
        expect(SmsNotificationOptionEnum::fromLogType('GREETING'))->toBeNull();
    });

    it('requires a pattern for every option, informational sends included', function (): void {
        $withoutPattern = ['enabled' => true, 'pattern_code' => ''];
        $withPattern    = ['enabled' => true, 'pattern_code' => 'code'];

        foreach (SmsNotificationOptionEnum::cases() as $option) {
            expect($option->isConfigured($withoutPattern))->toBeFalse()
                ->and($option->isConfigured($withPattern))->toBeTrue();
        }
    });
});
