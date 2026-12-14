<?php

declare(strict_types=1);

use App\Actions\Shop\Student\CreateLmsEightSsoUrlAction;
use App\Contracts\Integrations\LmsEightClientContract;
use App\Data\Integrations\LmsEightLoginUrlData;
use App\Models\User;
use App\Services\Provisioning\LearnerKey;

uses(Tests\Support\Traits\AuthTestTrait::class);

mutates(CreateLmsEightSsoUrlAction::class);

it('returns a course-less LMS Eight SSO URL for the authenticated learner', function (): void {
    $this->customer();
    $url = 'https://apiwindow.eight.ir/api/shop/v1/sso/consume/generic-ticket';

    $this->mock(LmsEightClientContract::class, function ($mock) use ($url): void {
        $mock->shouldReceive('isReady')->once()->andReturnTrue();
        $mock->shouldReceive('createOrSyncUser')
            ->once()
            ->with(
                LearnerKey::for($this->user),
                (string) $this->user->first_name,
                (string) $this->user->last_name,
                $this->user->email,
                $this->user->phone,
                'user-create:'.$this->user->id.':v1',
                'user:'.$this->user->uuid.':sso',
            );
        $mock->shouldReceive('createLoginUrl')
            ->once()
            ->with(LearnerKey::for($this->user), null, 'user:'.$this->user->uuid.':sso')
            ->andReturn(new LmsEightLoginUrlData($url, '2026-12-06T12:00:00+00:00'));
    });

    $this->postJson(route('api.v1.shop.student.lms-eight.sso'))
        ->assertOk()
        ->assertJsonPath('data.url', $url)
        ->assertJsonPath('data.expires_at', '1405-09-15 15:30:00');
});

it('refuses a course-less SSO URL when LMS Eight is not configured', function (): void {
    $this->customer();

    $this->mock(LmsEightClientContract::class, function ($mock): void {
        $mock->shouldReceive('isReady')->once()->andReturnFalse();
        $mock->shouldNotReceive('createOrSyncUser');
        $mock->shouldNotReceive('createLoginUrl');
    });

    $this->postJson(route('api.v1.shop.student.lms-eight.sso'))
        ->assertUnprocessable()
        ->assertJsonFragment(['message' => __('messages.enrollments.lms_eight_not_ready')]);
});

it('returns 403 with a profile completion code when the learner identity is unusable', function (array $identity): void {
    $user = User::factory()->create($identity);
    $this->customer($user);

    $this->mock(LmsEightClientContract::class, function ($mock): void {
        $mock->shouldNotReceive('isReady');
        $mock->shouldNotReceive('createOrSyncUser');
        $mock->shouldNotReceive('createLoginUrl');
    });

    $this->postJson(route('api.v1.shop.student.lms-eight.sso'))
        ->assertForbidden()
        ->assertJsonPath('error_code', 'PROFILE_INCOMPLETE')
        ->assertJsonPath('message', __('shop.profile_incomplete_message'));
})->with([
    'missing identity'          => [['civil_id' => null, 'civil_id_type' => null]],
    'empty after normalization' => [['civil_id' => '---']],
]);

it('requires an authenticated customer', function (): void {
    $this->postJson(route('api.v1.shop.student.lms-eight.sso'))->assertUnauthorized();
});
