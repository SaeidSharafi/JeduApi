<?php

declare(strict_types=1);

use App\Actions\Admin\Staff\CreateStaffLmsEightSsoUrlAction;
use App\Contracts\Integrations\LmsEightClientContract;
use App\Data\Integrations\LmsEightLoginUrlData;
use App\Models\Staff;

uses(Tests\Support\Traits\AuthTestTrait::class);

mutates(CreateStaffLmsEightSsoUrlAction::class);

describe('Admin / Staff LMS Eight SSO', function (): void {
    it('returns 401 for unauthenticated request', function (): void {
        $this->postJson(route('api.v1.admin.lms-eight.sso'))
            ->assertUnauthorized();
    });

    it('returns a course-less SSO URL for the authenticated staff member using email', function (): void {
        $staff = Staff::factory()->create(['email' => 'admin@school.test']);
        $this->admin_user($staff);

        $url = 'https://apiwindow.eight.ir/api/shop/v1/sso/consume/admin-ticket';

        $this->mock(LmsEightClientContract::class, function ($mock) use ($staff, $url): void {
            $mock->shouldReceive('isReady')->once()->andReturnTrue();
            $mock->shouldNotReceive('createOrSyncUser');
            $mock->shouldReceive('createLoginUrl')
                ->once()
                ->with('admin@school.test', null, 'staff:'.$staff->id.':sso')
                ->andReturn(new LmsEightLoginUrlData($url, '2026-12-06T12:00:00+00:00'));
        });

        $this->postJson(route('api.v1.admin.lms-eight.sso'))
            ->assertOk()
            ->assertJsonPath('data.url', $url)
            ->assertJsonPath('data.expires_at', '1405-09-15 15:30:00');
    });

    it('refuses the SSO URL when LMS Eight is not configured', function (): void {
        $this->admin_user();

        $this->mock(LmsEightClientContract::class, function ($mock): void {
            $mock->shouldReceive('isReady')->once()->andReturnFalse();
            $mock->shouldNotReceive('createLoginUrl');
        });

        $this->postJson(route('api.v1.admin.lms-eight.sso'))
            ->assertUnprocessable()
            ->assertJsonFragment(['message' => __('messages.enrollments.lms_eight_not_ready')]);
    });

    it('refuses the SSO URL when the staff member has no email', function (): void {
        $staff = Staff::factory()->create(['email' => null]);
        $this->admin_user($staff);

        $this->mock(LmsEightClientContract::class, function ($mock): void {
            $mock->shouldReceive('isReady')->once()->andReturnTrue();
            $mock->shouldNotReceive('createLoginUrl');
        });

        $this->postJson(route('api.v1.admin.lms-eight.sso'))
            ->assertUnprocessable()
            ->assertJsonFragment(['message' => __('messages.enrollments.lms_eight_staff_email_missing')]);
    });
});
