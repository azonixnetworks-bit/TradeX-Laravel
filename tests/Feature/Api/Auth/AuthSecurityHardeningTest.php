<?php

namespace Tests\Feature\Api\Auth;

use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\AuditLog;
use App\Models\SecurityIncident;
use App\Models\User;
use App\Models\UserDevice;
use App\Services\Auth\TotpService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Tests\TestCase;

class AuthSecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_success_is_security_audited(): void
    {
        [
            $user,
            $payload,
        ] = $this->userAndPayload();

        $this
            ->postJson(
                '/api/v1/auth/login',
                $payload
            )
            ->assertOk();

        $this->assertDatabaseHas(
            'audit_logs',
            [
                'actor_type' => 'USER',
                'actor_id' => $user->getKey(),
                'action' => 'API_LOGIN_SUCCESS',
                'module' => 'AUTH',
            ]
        );
    }

    public function test_login_endpoint_is_rate_limited(): void
    {
        [
            $user,
            $payload,
        ] = $this->userAndPayload();

        $payload['password'] =
            'WrongPassword!';

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this
                ->postJson(
                    '/api/v1/auth/login',
                    $payload
                )
                ->assertUnauthorized();
        }

        $this
            ->postJson(
                '/api/v1/auth/login',
                $payload
            )
            ->assertStatus(429);
    }

    public function test_failed_passwords_lock_the_account_key_across_ips(): void
    {
        [, $payload] = $this->userAndPayload();
        $payload['password'] = 'WrongPassword!';

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this
                ->withServerVariables(['REMOTE_ADDR' => '10.0.0.'.$attempt])
                ->postJson('/api/v1/auth/login', $payload)
                ->assertUnauthorized()
                ->assertJsonPath('error.code', 'INVALID_CREDENTIALS');
        }

        $payload['password'] = 'StrongPassword123!';

        $this
            ->withServerVariables(['REMOTE_ADDR' => '10.0.1.1'])
            ->postJson('/api/v1/auth/login', $payload)
            ->assertStatus(429)
            ->assertJsonPath('error.code', 'ACCOUNT_LOGIN_LOCKED');
    }

    public function test_one_ip_targeting_multiple_accounts_is_blocked_and_incident_ready(): void
    {
        config()->set('tradex_auth.multi_account_ip.distinct_accounts', 3);
        config()->set('tradex_auth.multi_account_ip.window_minutes', 10);
        config()->set('tradex_auth.multi_account_ip.block_seconds', 3600);

        $ip = '198.51.100.44';

        foreach (['one', 'two', 'three'] as $account) {
            $this
                ->withServerVariables(['REMOTE_ADDR' => $ip])
                ->postJson('/api/v1/auth/login', [
                    'email' => $account.'@example.test',
                    'password' => 'WrongPassword!',
                    'totp_code' => '000000',
                    'installation_id' => (string) Str::uuid(),
                    'platform' => UserDevice::PLATFORM_ANDROID,
                    'device_name' => 'Attack Test Phone',
                ])
                ->assertUnauthorized();
        }

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'API_LOGIN_MULTI_ACCOUNT_ATTACK',
            'module' => 'AUTH',
            'ip_address' => $ip,
        ]);
        $this->assertSame(
            1,
            AuditLog::query()
                ->where('action', 'API_LOGIN_MULTI_ACCOUNT_ATTACK')
                ->where('ip_address', $ip)
                ->count()
        );

        $attack = AuditLog::query()
            ->where('action', 'API_LOGIN_MULTI_ACCOUNT_ATTACK')
            ->firstOrFail();

        $this->assertSame(3, $attack->new_values['distinct_account_count']);
        $this->assertStringNotContainsString('@example.test', json_encode($attack->new_values));

        $this
            ->withServerVariables(['REMOTE_ADDR' => $ip])
            ->postJson('/api/v1/auth/login', [
                'email' => 'four@example.test',
                'password' => 'WrongPassword!',
                'totp_code' => '000000',
                'installation_id' => (string) Str::uuid(),
                'platform' => UserDevice::PLATFORM_ANDROID,
                'device_name' => 'Attack Test Phone',
            ])
            ->assertStatus(429)
            ->assertJsonPath('error.code', 'IP_LOGIN_BLOCKED');

        $this->artisan('tradex:security:incidents')->assertSuccessful();

        $this->assertDatabaseHas('security_incidents', [
            'event_type' => 'API_LOGIN_MULTI_ACCOUNT_ATTACK',
            'severity' => 'CRITICAL',
            'status' => 'OPEN',
            'ip_address' => $ip,
        ]);

        $admin = AdminUser::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Security Alert Admin',
            'email' => 'security-alert-admin@example.test',
            'email_verified_at' => now(),
            'password' => 'SecurityAlertAdminPassword2026!',
            'is_active' => true,
            'failed_login_attempts' => 0,
        ]);
        $role = AdminRole::query()->create([
            'code' => 'SUPER_ADMIN',
            'name' => 'Super Admin',
            'is_system' => true,
            'is_active' => true,
        ]);
        $admin->roles()->attach($role);

        Mail::fake();
        $this->artisan('tradex:security:alerts')->assertSuccessful();

        $this->assertNotNull(
            SecurityIncident::query()
                ->where('event_type', 'API_LOGIN_MULTI_ACCOUNT_ATTACK')
                ->firstOrFail()
                ->alert_sent_at
        );

        RateLimiter::clear('api-login-hostile-ip|'.hash('sha256', $ip));
        RateLimiter::clear('api-login-hostile-ip-incident|'.hash('sha256', $ip));
        RateLimiter::clear('api-login-hostile-ip-blocked-event|'.hash('sha256', $ip));
    }

    public function test_refresh_token_cannot_move_to_another_installation(): void
    {
        [
            $user,
            $payload,
        ] = $this->userAndPayload();

        $login = $this
            ->postJson(
                '/api/v1/auth/login',
                $payload
            )
            ->assertOk()
            ->json('data');

        $this
            ->postJson(
                '/api/v1/auth/refresh',
                [
                    'refresh_token' => $login[
                            'refresh_token'
                        ],
                    'installation_id' => (string) Str::uuid(),
                ]
            )
            ->assertUnauthorized()
            ->assertJsonPath(
                'error.code',
                'DEVICE_BINDING_MISMATCH'
            );
    }

    public function test_logout_all_revokes_sessions_but_preserves_trusted_device(): void
    {
        [
            $user,
            $payload,
        ] = $this->userAndPayload();

        $login = $this
            ->postJson(
                '/api/v1/auth/login',
                $payload
            )
            ->assertOk()
            ->json('data');

        $this
            ->withToken(
                $login['access_token']
            )
            ->postJson(
                '/api/v1/auth/logout-all'
            )
            ->assertOk();

        $device = $user
            ->devices()
            ->firstOrFail();

        $this->assertTrue(
            (bool) $device->is_active
        );

        $this->assertTrue(
            (bool) $device->is_trusted
        );

        $this->assertNull(
            $device->revoked_at
        );

        $this
            ->withToken(
                $login['access_token']
            )
            ->getJson(
                '/api/v1/auth/me'
            )
            ->assertUnauthorized();
    }

    private function userAndPayload(): array
    {
        $user = User::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Security Test User',
            'email' => 'security-'
                .Str::lower(
                    Str::random(8)
                )
                .'@example.test',
            'email_verified_at' => now(),
            'password' => Hash::make(
                'StrongPassword123!'
            ),
            'referral_code' => 'REF'
                .Str::upper(
                    Str::random(8)
                ),
            'country_code' => 'LK',
            'language_code' => 'en',
            'account_type' => 'PREMIUM',
            'status' => 'ACTIVE',
            'premium_activated_at' => now(),
        ]);

        $user->forceFill([
            'totp_secret' => 'JBSWY3DPEHPK3PXP',
            'totp_confirmed_at' => now(),
        ])->save();

        $installationId =
            (string) Str::uuid();

        return [
            $user,
            [
                'email' => $user->email,
                'password' => 'StrongPassword123!',
                'totp_code' => app(
                    TotpService::class
                )->codeAt(
                    (string) $user
                        ->fresh()
                        ->totp_secret,
                    time()
                ),
                'installation_id' => $installationId,
                'platform' => UserDevice::PLATFORM_ANDROID,
                'device_name' => 'Security Test Phone',
            ],
        ];
    }
}
