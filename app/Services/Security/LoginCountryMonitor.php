<?php

namespace App\Services\Security;

use App\Models\AuditLog;

class LoginCountryMonitor
{
    public function __construct(private readonly GeoIpCountryResolver $geoIp) {}

    public function observe(AuditLog $login): void
    {
        if (! in_array($login->action, ['API_LOGIN_SUCCESS', 'ADMIN_LOGIN'], true) || ! $login->actor_id) {
            return;
        }

        $country = $this->geoIp->resolve($login->ip_address);
        if ($country === null) {
            return;
        }

        $previous = AuditLog::query()
            ->where('action', 'LOGIN_COUNTRY_OBSERVED')
            ->where('actor_type', $login->actor_type)
            ->where('actor_id', $login->actor_id)
            ->latest('id')
            ->first();
        $previousCountry = strtoupper((string) ($previous?->new_values['country_code'] ?? ''));

        AuditLog::record(
            $login->actor_type, $login->actor_id, 'LOGIN_COUNTRY_OBSERVED', 'SECURITY',
            $login->actor_type, $login->actor_id, null,
            ['country_code' => $country], $login->ip_address, $login->user_agent
        );

        if ($previousCountry !== '' && $previousCountry !== $country) {
            AuditLog::record(
                $login->actor_type,
                $login->actor_id,
                $login->actor_type === 'ADMIN' ? 'ADMIN_NEW_COUNTRY_LOGIN' : 'USER_NEW_COUNTRY_LOGIN',
                'SECURITY',
                $login->actor_type,
                $login->actor_id,
                ['country_code' => $previousCountry],
                ['country_code' => $country],
                $login->ip_address,
                $login->user_agent
            );
        }
    }
}
