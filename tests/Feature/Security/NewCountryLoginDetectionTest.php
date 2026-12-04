<?php

namespace Tests\Feature\Security;

use App\Models\AuditLog;
use App\Services\Security\GeoIpCountryResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery\MockInterface;
use Tests\TestCase;

class NewCountryLoginDetectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_first_country_is_baseline_and_a_changed_country_creates_critical_incident(): void
    {
        $this->mock(GeoIpCountryResolver::class, function (MockInterface $mock): void {
            $mock->shouldReceive('resolve')->twice()->andReturn('LK', 'DE');
        });

        AuditLog::record('USER', 42, 'API_LOGIN_SUCCESS', 'AUTH', ipAddress: '192.0.2.10');
        $this->assertDatabaseMissing('audit_logs', ['action' => 'USER_NEW_COUNTRY_LOGIN']);

        AuditLog::record('USER', 42, 'API_LOGIN_SUCCESS', 'AUTH', ipAddress: '198.51.100.20');
        $event = AuditLog::query()->where('action', 'USER_NEW_COUNTRY_LOGIN')->firstOrFail();

        $this->assertSame(['country_code' => 'LK'], $event->old_values);
        $this->assertSame(['country_code' => 'DE'], $event->new_values);

        $this->artisan('tradex:security:incidents')->assertSuccessful();
        $this->assertDatabaseHas('security_incidents', [
            'event_type' => 'USER_NEW_COUNTRY_LOGIN',
            'severity' => 'CRITICAL',
            'status' => 'OPEN',
        ]);
    }

    public function test_geoip_failure_does_not_interrupt_login_audit(): void
    {
        $this->mock(GeoIpCountryResolver::class, function (MockInterface $mock): void {
            $mock->shouldReceive('resolve')->once()->andReturnNull();
        });

        $login = AuditLog::record('ADMIN', 7, 'ADMIN_LOGIN', 'AUTH', ipAddress: '203.0.113.8');

        $this->assertNotNull($login->id);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'ADMIN_NEW_COUNTRY_LOGIN']);
    }
}
