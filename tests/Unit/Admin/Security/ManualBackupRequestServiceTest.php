<?php

namespace Tests\Unit\Admin\Security;

use App\Models\AdminUser;
use App\Services\Admin\Security\ManualBackupRequestService;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class ManualBackupRequestServiceTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'tradex-backup-request-'.bin2hex(random_bytes(6));
        mkdir($this->directory, 0700, true);
        config()->set('tradex_security.manual_backup_request_directory', $this->directory);
        Carbon::setTestNow('2026-12-04 10:00:00');
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory.DIRECTORY_SEPARATOR.'*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->directory);
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_it_writes_a_secret_free_exclusive_request_file(): void
    {
        $admin = new AdminUser;
        $admin->id = 42;

        $requestId = app(ManualBackupRequestService::class)->queue($admin, '192.0.2.10');
        $files = glob($this->directory.DIRECTORY_SEPARATOR.'*.json') ?: [];

        $this->assertCount(1, $files);
        $this->assertSame($requestId.'.json', basename($files[0]));

        $payload = json_decode((string) file_get_contents($files[0]), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(1, $payload['version']);
        $this->assertSame(42, $payload['admin_id']);
        $this->assertSame('192.0.2.10', $payload['ip_address']);
        $this->assertSame($requestId, $payload['request_id']);
        $this->assertArrayNotHasKey('totp_code', $payload);
    }
}
