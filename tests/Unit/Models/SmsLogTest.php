<?php

declare(strict_types=1);

it('to array', function (): void {
    $smsLog = App\Models\SmsLog::create([
        'status'              => 200,
        'data'                => ['message_id' => '1234567890'],
        'content'             => 'Test message content',
        'type'                => 'custom',
        'to'                  => ['+1234567890'],
        'from'                => '+0987654321',
        'provider'            => 'test_provider',
        'mechanism'           => 'test_mechanism',
        'provider_message_id' => '1234567890',
        'delivery_status'     => 'delivered',
        'delivered_at'        => now(),
        'sent_at'             => now(),
    ])->fresh();

    expect($smsLog->toArray())
        ->toEqual([
            'id'                  => $smsLog->id,
            'status'              => $smsLog->status,
            'data'                => $smsLog->data,
            'content'             => $smsLog->content,
            'type'                => $smsLog->type,
            'to'                  => $smsLog->to,
            'from'                => $smsLog->from,
            'provider'            => $smsLog->provider,
            'mechanism'           => $smsLog->mechanism,
            'provider_message_id' => $smsLog->provider_message_id,
            'delivery_status'     => $smsLog->delivery_status,
            'delivered_at'        => $smsLog->delivered_at?->utc()->toJSON(),
            'sent_at'             => $smsLog->sent_at?->utc()->toJSON(),
            'created_at'          => $smsLog->created_at?->utc()->toJSON(),
            'updated_at'          => $smsLog->updated_at?->utc()->toJSON(),
        ]);
});
