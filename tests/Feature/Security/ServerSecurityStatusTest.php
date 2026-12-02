<?php

namespace Tests\Feature\Security;

use Tests\TestCase;

class ServerSecurityStatusTest extends TestCase
{
    public function test_api_hostname_exposes_minimal_health_response(): void
    {
        $this->withServerVariables(['HTTP_HOST' => 'api.tradex.lk'])
            ->get('/health')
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
}
