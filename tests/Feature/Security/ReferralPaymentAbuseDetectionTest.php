<?php

namespace Tests\Feature\Security;

use App\Models\AuditLog;
use App\Models\User;
use App\Services\Security\AbuseDetectionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

class ReferralPaymentAbuseDetectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_distinct_invalid_referral_probes_create_one_secret_free_critical_incident(): void
    {
        config()->set('tradex_security.abuse_detection.threshold', 5);
        $detector = app(AbuseDetectionService::class);
        $request = Request::create('/api/v1/auth/register/referral/validate', 'POST', [], [], [], [
            'REMOTE_ADDR' => '192.0.2.55',
            'HTTP_USER_AGENT' => 'Abuse regression test',
        ]);

        foreach (range(1, 6) as $number) {
            $detector->recordRejectedReferral('RAW-SECRET-CODE-'.$number, $request);
        }

        $this->assertSame(6, AuditLog::query()->where('action', 'REFERRAL_CODE_REJECTED')->count());
        $this->assertSame(1, AuditLog::query()->where('action', 'REFERRAL_CODE_PROBING')->count());
        $this->assertStringNotContainsString(
            'RAW-SECRET-CODE',
            AuditLog::query()->where('action', 'REFERRAL_CODE_REJECTED')->get()->toJson()
        );

        $this->artisan('tradex:security:incidents')->assertSuccessful();
        $this->assertDatabaseHas('security_incidents', [
            'event_type' => 'REFERRAL_CODE_PROBING',
            'severity' => 'CRITICAL',
            'status' => 'OPEN',
            'ip_address' => '192.0.2.55',
        ]);
    }

    public function test_repeated_rejected_payment_requests_create_one_critical_incident_without_payloads(): void
    {
        config()->set('tradex_security.abuse_detection.threshold', 5);
        $user = User::factory()->create();
        $detector = app(AbuseDetectionService::class);
        $request = Request::create('/api/v1/payments/manual-orders', 'POST', [], [], [], [
            'REMOTE_ADDR' => '192.0.2.77',
            'HTTP_USER_AGENT' => 'Payment abuse regression test',
        ]);

        foreach (range(1, 6) as $attempt) {
            $detector->recordRejectedPayment($user, $request, 422);
        }

        $this->assertSame(6, AuditLog::query()->where('action', 'PAYMENT_REQUEST_REJECTED')->count());
        $this->assertSame(1, AuditLog::query()->where('action', 'PAYMENT_ABUSE_ATTEMPT')->count());
        $this->assertDatabaseMissing('audit_logs', [
            'action' => 'PAYMENT_REQUEST_REJECTED',
            'old_values' => json_encode(['payment_payload' => 'secret']),
        ]);

        $this->artisan('tradex:security:incidents')->assertSuccessful();
        $this->assertDatabaseHas('security_incidents', [
            'event_type' => 'PAYMENT_ABUSE_ATTEMPT',
            'severity' => 'CRITICAL',
            'status' => 'OPEN',
            'ip_address' => '192.0.2.77',
        ]);
    }
}
