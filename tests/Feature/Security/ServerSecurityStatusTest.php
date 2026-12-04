<?php

namespace Tests\Feature\Security;

use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\AuditLog;
use App\Services\Admin\Security\AdminTotpService;
use App\Services\Admin\Security\ManualBackupRequestService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use Tests\TestCase;

class ServerSecurityStatusTest extends TestCase
{
    use RefreshDatabase;

    public function test_api_hostname_exposes_minimal_health_response(): void
    {
        $this->get('https://api.tradex.lk/health')
            ->assertOk()
            ->assertExactJson([
                'service' => 'tradex-api',
                'status' => 'ok',
            ]);
    }

    public function test_server_status_requires_admin_authentication(): void
    {
        $this->get('/admin/security/server-status')
            ->assertRedirect('/admin/login');
    }

    public function test_manual_backup_requires_confirmation_and_six_digit_totp(): void
    {
        $admin = $this->superAdminWithTotp();

        $this->actingAs($admin, 'admin')
            ->post(route('admin.security.backups.create'), [
                'confirmation' => '0',
                'totp_code' => '123',
            ])
            ->assertSessionHasErrors(['confirmation', 'totp_code']);
    }

    public function test_super_admin_can_queue_audited_backup_after_fresh_totp(): void
    {
        $admin = $this->superAdminWithTotp();

        $this->mock(AdminTotpService::class, function (MockInterface $mock) use ($admin): void {
            $mock->shouldReceive('consumeLoginCode')
                ->once()
                ->withArgs(fn (AdminUser $actual, string $code): bool => $actual->is($admin) && $code === '123456'
                );
        });

        $this->mock(ManualBackupRequestService::class, function (MockInterface $mock) use ($admin): void {
            $mock->shouldReceive('queue')
                ->once()
                ->withArgs(fn (AdminUser $actual, ?string $ip): bool => $actual->is($admin) && is_string($ip)
                )
                ->andReturn('7e50b14c-73ba-4e25-b515-681ceff57d12');
        });

        $this->actingAs($admin, 'admin')
            ->post(route('admin.security.backups.create'), [
                'confirmation' => '1',
                'totp_code' => '123456',
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $audit = AuditLog::query()
            ->where('action', 'MANUAL_BACKUP_REQUESTED')
            ->firstOrFail();

        $this->assertSame($admin->id, $audit->actor_id);
        $this->assertSame('FRESH_TOTP', $audit->new_values['authorization']);
        $this->assertSame('7e50b14c-73ba-4e25-b515-681ceff57d12', $audit->new_values['request_id']);
    }

    private function superAdminWithTotp(): AdminUser
    {
        $admin = AdminUser::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Backup Security Admin',
            'email' => Str::lower(Str::random(12)).'@example.test',
            'email_verified_at' => now(),
            'password' => 'TestingPassword123!',
            'is_active' => true,
            'failed_login_attempts' => 0,
            'totp_secret' => 'JBSWY3DPEHPK3PXP',
            'totp_confirmed_at' => now(),
        ]);

        $role = AdminRole::query()->create([
            'code' => 'SUPER_ADMIN',
            'name' => 'Super Admin',
            'description' => 'Test super administrator.',
            'is_system' => true,
            'is_active' => true,
        ]);

        $admin->roles()->attach($role->id);

        return $admin->fresh();
    }
}
