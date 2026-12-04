<?php

namespace Tests\Feature\Security;

use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\AuditLog;
use App\Models\SecurityIncident;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

class CriticalAdminChangeIncidentTest extends TestCase
{
    use RefreshDatabase;

    public function test_sensitive_payment_setting_and_permission_changes_become_critical_incidents(): void
    {
        $events = [
            'PAYMENT_RECEIVING_ACCOUNT_CREATED' => 'Payment receiving account created',
            'PAYMENT_RECEIVING_ACCOUNT_UPDATED' => 'Payment receiving account changed',
            'SYSTEM_SETTINGS_UPDATED' => 'System settings changed',
            'ADMIN_ACCOUNT_ROLES_CHANGED' => 'Administrator role assignments changed',
            'ADMIN_ROLE_CREATED' => 'Administrator role created',
            'ADMIN_ROLE_UPDATED' => 'Administrator role settings changed',
            'ADMIN_ROLE_ENABLED' => 'Administrator role enabled',
            'ADMIN_ROLE_DISABLED' => 'Administrator role disabled',
            'ADMIN_ROLE_PERMISSIONS_CHANGED' => 'Administrator role permissions changed',
        ];

        foreach (array_keys($events) as $action) {
            AuditLog::record(
                actorType: 'ADMIN',
                actorId: 1,
                action: $action,
                module: 'SECURITY',
                newValues: ['sanitized' => true],
                ipAddress: '192.0.2.44',
                userAgent: 'Security regression test'
            );
        }

        $this->artisan('tradex:security:incidents')->assertSuccessful();

        foreach ($events as $eventType => $summary) {
            $this->assertDatabaseHas('security_incidents', [
                'event_type' => $eventType,
                'severity' => 'CRITICAL',
                'status' => 'OPEN',
                'summary' => $summary,
                'ip_address' => '192.0.2.44',
            ]);
        }

        $this->assertSame(count($events), SecurityIncident::query()->count());

        $this->artisan('tradex:security:incidents')->assertSuccessful();
        $this->assertSame(count($events), SecurityIncident::query()->count());

        $admin = AdminUser::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Critical Alert Admin',
            'email' => 'critical-alert-admin@example.test',
            'email_verified_at' => now(),
            'password' => 'TestingPassword123!',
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

        $this->assertSame(
            count($events),
            SecurityIncident::query()->whereNotNull('alert_sent_at')->count()
        );
    }
}
