<?php

declare(strict_types=1);

use App\Enums\System\OtpType;
use App\Models\Staff;
use App\Notifications\Auth\OtpEmailNotification;
use App\Notifications\Auth\OtpSmsNotification;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    Notification::fake();
    $minOtpCode         = config('otp.code_min');
    $maxOtpCode         = config('otp.code_max');
    $this->otpCode      = random_int($minOtpCode, $maxOtpCode);
    $this->trackingCode = 'test-tracking';

    $fakeGenerator = $this->app->make(App\Contracts\OtpGeneratorInterface::class);
    if ($fakeGenerator instanceof Tests\Support\Fakes\FakeOtpGenerator) {
        $fakeGenerator->setNextOtpCode($this->otpCode)
            ->setNextTrackingCode($this->trackingCode);
    }
});

test('staff can initiate authentication with email', function (): void {
    $staff = Staff::factory()->create([
        'email'    => 'staff@example.com',
        'password' => null,
    ]);

    $response = $this->postJson('/api/v1/admin/auth/initiate', [
        'identifier' => 'staff@example.com',
        'type'       => 'email',
    ]);

    $response->assertOk()
        ->assertJsonStructure([
            'message',
            'data' => [
                'tracking_code',
                'otp_type',
                'identifier',
                'login_method',
            ],
        ])
        ->assertJson([
            'data' => [
                'login_method' => 'OTP',
            ],
        ]);
});

test('staff can initiate authentication with phone', function (): void {
    $staff = Staff::factory()->create([
        'phone'    => '09351236547',
        'password' => null,
    ]);

    $response = $this->postJson(route('api.v1.admin.auth.initiate'), [
        'identifier' => '09351236547',
    ]);

    $response->assertOk()
        ->assertJsonStructure([
            'message',
            'data' => [
                'tracking_code',
                'otp_type',
                'identifier',
                'login_method',
            ],
        ])
        ->assertJson([
            'data' => [
                'login_method' => 'OTP',
            ],
        ]);
});

test('non existent staff gets error', function (): void {
    $response = $this->postJson(\route('api.v1.admin.auth.initiate'), [
        'identifier' => 'nonexistent@example.com',
    ]);

    $response->assertNotFound()
        ->assertJson([
            'message' => __('messages.auth.login.not_found'),
        ]);
});

test('staff can reset otp', function (): void {
    $staff = Staff::factory()->create(['email' => 'staff@example.com']);

    $response = $this->postJson(route('api.v1.admin.auth.otp-resend'), [
        'identifier' => 'staff@example.com',
        'otp_type'   => OtpType::SIGNIN->value,
    ]);

    $response->assertOk()
        ->assertJsonStructure([
            'message',
            'data' => [
                'tracking_code',
                'otp_type',
                'identifier',
                'login_method',
            ],
        ]);

    Notification::assertSentTo($staff, OtpEmailNotification::class);
});

test('staff can resend otp with phone', function (): void {
    $staff = Staff::factory()->create(['phone' => '09326542145']);

    $response = $this->postJson(\route('api.v1.admin.auth.otp-resend'), [
        'identifier' => '09326542145',
        'otp_type'   => OtpType::SIGNIN->value,
    ]);

    $response->assertOk()
        ->assertJsonStructure([
            'message',
            'data' => [
                'tracking_code',
                'otp_type',
                'identifier',
                'login_method',
            ],
        ]);

    Notification::assertSentTo($staff, OtpSmsNotification::class);
});
test('staff with password gets password login action', function (): void {
    $user = Staff::factory()->create([
        'email'    => 'test@example.com',
        'password' => Hash::make('password123'),
    ]);

    $response = $this->postJson(route('api.v1.admin.auth.initiate'), [
        'identifier' => 'test@example.com',
    ]);

    $response->assertOk()
        ->assertJson([
            'message' => 'User has set password.',
            'data'    => [
                'login_method' => 'PASSWORD',
            ],
            'metadata' => [],
        ]);
});
test('staff can verify otp and login', function (): void {
    Staff::factory()->create(['email' => 'staff@example.com']);
    $this->postJson(\route('api.v1.admin.auth.initiate'), [
        'identifier' => 'staff@example.com',
    ]);

    $response = $this->postJson(\route('api.v1.admin.auth.otp-verify'), [
        'identifier'    => 'staff@example.com',
        'otp_code'      => $this->otpCode,
        'tracking_code' => $this->trackingCode,
        'otp_type'      => OtpType::SIGNIN->value,
    ]);

    $response
        ->assertOk()
        ->assertJsonStructure([
            'message',
            'data' => [
                'expires_at',
                'user',
            ],
        ])
        ->assertJsonMissingPath('data.token')
        ->assertJsonMissingPath('data.type');
});

test('staff can verify otp and login with phone', function (): void {
    $staff        = Staff::factory()->create(['phone' => '09301234567']);
    $trackingCode = 'test-tracking';

    putCachedOtp('09301234567', 'staff', OtpType::SIGNIN, $this->otpCode, $trackingCode);

    $response = $this->postJson('/api/v1/admin/auth/otp/verify', [
        'identifier'    => '09301234567',
        'type'          => 'phone',
        'otp_code'      => $this->otpCode,
        'tracking_code' => $trackingCode,
        'otp_type'      => OtpType::SIGNIN->value,
    ]);

    $response->assertOk()
        ->assertJsonStructure([
            'message',
            'data' => [
                'expires_at',
                'user',
            ],
        ])
        ->assertJsonMissingPath('data.token')
        ->assertJsonMissingPath('data.type');
});

test('staff can login with password', function (): void {
    $staff = Staff::factory()->create([
        'email'    => 'staff@example.com',
        'password' => Hash::make('password123'),
    ]);

    $response = $this->postJson('/api/v1/admin/auth/login/password', [
        'identifier' => 'staff@example.com',
        'type'       => 'email',
        'password'   => 'password123',
    ]);

    $response->assertOk()
        ->assertJsonStructure([
            'message',
            'data' => [
                'expires_at',
                'user',
            ],
        ])
        ->assertCookie('staff_token')
        ->assertJsonMissingPath('data.token')
        ->assertJsonMissingPath('data.type');

    $cookie = $response->getCookie('staff_token');

    expect($response->json('data.expires_at'))->not->toBeNull()
        ->and($cookie->isHttpOnly())->toBeTrue()
        ->and($cookie->isSecure())->toBeFalse()
        ->and($cookie->getSameSite())->toBe('lax')
        ->and($cookie->getPath())->toBe('/');
});

test('staff can login with phone and password', function (): void {
    $staff = Staff::factory()->create([
        'phone'    => '09301234567',
        'password' => Hash::make('password123'),
    ]);

    $response = $this->postJson('/api/v1/admin/auth/login/password', [
        'identifier' => '09301234567',
        'type'       => 'phone',
        'password'   => 'password123',
    ]);

    $response->assertOk()
        ->assertJsonStructure([
            'message',
            'data' => [
                'expires_at',
                'user',
            ],
        ])
        ->assertJsonMissingPath('data.token')
        ->assertJsonMissingPath('data.type');
});
test('non existent staff can not verify otp', function (): void {

    $response = $this->postJson(route('api.v1.admin.auth.otp-verify'), [
        'identifier'    => 'test@example.com',
        'type'          => 'email',
        'otp_code'      => $this->otpCode,
        'tracking_code' => $this->trackingCode,
        'otp_type'      => OtpType::SIGNIN->value,
    ]);

    $response->assertNotFound();
});
test('staff can logout', function (): void {
    $staff = Staff::factory()->create();
    $token = $staff->createToken('staff_token')->plainTextToken;

    $response = $this->withHeader('Authorization', "Bearer {$token}")
        ->postJson('/api/v1/admin/auth/logout');

    $response->assertStatus(204);

    $this->assertDatabaseCount('personal_access_tokens', 0);
});

test('staff can authenticate and logout with the http only cookie', function (): void {
    $staff = Staff::factory()->create();
    $token = $staff->createToken('staff_token')->plainTextToken;

    $response = $this->withCredentials()
        ->withCookie('staff_token', $token)
        ->withHeader('Origin', config('app.url'))
        ->postJson(route('api.v1.admin.auth.logout'));

    $response->assertNoContent()
        ->assertCookieExpired('staff_token');

    $this->assertDatabaseCount('personal_access_tokens', 0);
});

test('staff token cookie cannot authenticate as a customer', function (): void {
    $staff = Staff::factory()->create();
    $token = $staff->createToken('staff_token')->plainTextToken;

    $this->withCredentials()
        ->withCookie('staff_token', $token)
        ->withHeader('Origin', config('app.url'))
        ->postJson(route('api.v1.auth.logout'))
        ->assertUnauthorized();

    $this->assertDatabaseCount('personal_access_tokens', 1);
});

test('password login returns the super admin access payload', function (): void {
    Staff::factory()->isSuperAdmin()->create([
        'email'    => 'admin@example.com',
        'password' => Hash::make('password123'),
    ]);

    $response = $this->postJson('/api/v1/admin/auth/login/password', [
        'identifier' => 'admin@example.com',
        'type'       => 'email',
        'password'   => 'password123',
    ])->assertOk()
        ->assertJsonPath('data.user.is_admin', true)
        ->assertJsonPath('data.user.roles', []);

    expect($response->json('data.user.permissions'))
        ->toHaveCount(Permission::query()->where('guard_name', 'staff')->count())
        ->toContain('staff.view');
});

test('otp login returns the staff access payload', function (): void {
    $staff = Staff::factory()->create(['email' => 'staff@example.com']);
    $role  = Role::create(['name' => 'editor', 'label' => 'Editor', 'guard_name' => 'staff']);
    $role->syncPermissions(['staff.view']);
    $staff->assignRole($role);

    $this->postJson('/api/v1/admin/auth/initiate', [
        'identifier' => 'staff@example.com',
        'type'       => 'email',
    ])->assertOk();

    $this->postJson('/api/v1/admin/auth/otp/verify', [
        'identifier'    => 'staff@example.com',
        'otp_code'      => $this->otpCode,
        'tracking_code' => $this->trackingCode,
        'otp_type'      => OtpType::SIGNIN->value,
    ])->assertOk()
        ->assertJsonPath('data.user.is_admin', false)
        ->assertJsonPath('data.user.roles', ['editor'])
        ->assertJsonPath('data.user.permissions', ['staff.view']);
});
