<?php

declare(strict_types=1);

use App\Enums\PermissionEnum;
use App\Models\SmsLog;

beforeEach(function (): void {
    $this->authorized_user([PermissionEnum::SETTING_VIEW_ANY->value]);

    SmsLog::create([
        'status'              => 200,
        'data'                => ['data' => ['message_id' => 'm-1']],
        'content'             => '',
        'type'                => 'OTP',
        'to'                  => ['09123456789'],
        'from'                => '1000',
        'sent_at'             => now()->subMinute(),
        'provider'            => 'ippanel',
        'mechanism'           => 'pattern',
        'provider_message_id' => 'm-1',
    ]);

    SmsLog::create([
        'status'    => SmsLog::STATUS_SKIPPED,
        'data'      => ['reason' => 'option_disabled'],
        'content'   => 'hello',
        'type'      => 'ORDER',
        'to'        => ['09120000000'],
        'from'      => '1000',
        'sent_at'   => now(),
        'provider'  => 'ippanel',
        'mechanism' => 'bulk_text',
    ]);
});

it('lists sms attempts with provider and mechanism', function (): void {
    $response = $this->getJson(route('api.v1.admin.settings.sms-logs.index'));

    $response->assertOk()
        ->assertJsonCount(2, 'data.data')
        ->assertJsonPath('data.data.0.type', 'ORDER')
        ->assertJsonPath('data.data.0.status', 0)
        ->assertJsonPath('data.data.0.mechanism', 'bulk_text')
        ->assertJsonPath('data.data.0.data.reason', 'option_disabled')
        ->assertJsonPath('data.data.1.type', 'OTP')
        ->assertJsonPath('data.data.1.provider_message_id', 'm-1');
});

it('filters by type and recipient', function (): void {
    $this->getJson(route('api.v1.admin.settings.sms-logs.index', ['type' => 'OTP']))
        ->assertOk()
        ->assertJsonCount(1, 'data.data')
        ->assertJsonPath('data.data.0.type', 'OTP');

    $this->getJson(route('api.v1.admin.settings.sms-logs.index', ['to' => '09120000000']))
        ->assertOk()
        ->assertJsonCount(1, 'data.data')
        ->assertJsonPath('data.data.0.status', 0);
});

it('requires the settings view permission', function (): void {
    $this->authorized_user([]);

    $this->getJson(route('api.v1.admin.settings.sms-logs.index'))->assertForbidden();
});
