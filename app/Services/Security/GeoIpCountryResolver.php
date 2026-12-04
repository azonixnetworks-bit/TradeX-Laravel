<?php

namespace App\Services\Security;

use GeoIp2\Database\Reader;
use Throwable;

class GeoIpCountryResolver
{
    public function resolve(?string $ipAddress): ?string
    {
        if (! is_string($ipAddress) || filter_var($ipAddress, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return null;
        }

        $database = (string) config('tradex_security.geoip.database', '/var/lib/GeoIP/GeoLite2-Country.mmdb');

        if (! is_readable($database)) {
            return null;
        }

        try {
            $reader = new Reader($database);
            $country = strtoupper((string) $reader->country($ipAddress)->country->isoCode);
            $reader->close();

            return preg_match('/^[A-Z]{2}$/', $country) === 1 ? $country : null;
        } catch (Throwable) {
            return null;
        }
    }
}
