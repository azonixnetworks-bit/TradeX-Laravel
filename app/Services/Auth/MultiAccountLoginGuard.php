<?php

namespace App\Services\Auth;

use App\Exceptions\AuthApiException;
use App\Models\AuditLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

class MultiAccountLoginGuard
{
    public function ensureAllowed(Request $request): void
    {
        if (! $this->enabled() || ! RateLimiter::tooManyAttempts($this->blockKey($request), 1)) {
            return;
        }

        $eventKey = $this->blockedEventKey($request);

        if (! RateLimiter::tooManyAttempts($eventKey, 1)) {
            AuditLog::record(
                'SYSTEM',
                null,
                'API_LOGIN_IP_BLOCKED',
                'AUTH',
                null,
                null,
                null,
                ['reason' => 'MULTI_ACCOUNT_LOGIN_ATTACK'],
                $request->ip(),
                $request->userAgent()
            );

            RateLimiter::hit($eventKey, 60);
        }

        throw new AuthApiException(
            429,
            'IP_LOGIN_BLOCKED',
            'Too many failed login attempts. Try again later.'
        );
    }

    public function inspectFailure(Request $request): void
    {
        if (! $this->enabled()) {
            return;
        }

        $windowMinutes = max(1, (int) config(
            'tradex_auth.multi_account_ip.window_minutes',
            10
        ));
        $threshold = max(2, (int) config(
            'tradex_auth.multi_account_ip.distinct_accounts',
            5
        ));

        $references = AuditLog::query()
            ->where('action', 'API_LOGIN_FAILED')
            ->where('ip_address', $request->ip())
            ->where('created_at', '>=', now()->subMinutes($windowMinutes))
            ->orderByDesc('id')
            ->limit(max(50, $threshold * 10))
            ->get(['new_values'])
            ->pluck('new_values')
            ->map(fn ($values) => is_array($values) ? ($values['account_reference'] ?? null) : null)
            ->filter(fn ($reference) => is_string($reference) && $reference !== '')
            ->unique()
            ->values();

        if ($references->count() < $threshold) {
            return;
        }

        $blockSeconds = max(60, (int) config(
            'tradex_auth.multi_account_ip.block_seconds',
            3600
        ));
        RateLimiter::hit($this->blockKey($request), $blockSeconds);

        $incidentKey = $this->incidentKey($request);
        if (RateLimiter::tooManyAttempts($incidentKey, 1)) {
            return;
        }

        AuditLog::record(
            'SYSTEM',
            null,
            'API_LOGIN_MULTI_ACCOUNT_ATTACK',
            'AUTH',
            null,
            null,
            null,
            [
                'distinct_account_count' => $references->count(),
                'threshold' => $threshold,
                'window_minutes' => $windowMinutes,
                'block_seconds' => $blockSeconds,
            ],
            $request->ip(),
            $request->userAgent()
        );

        RateLimiter::hit($incidentKey, $blockSeconds);
    }

    private function enabled(): bool
    {
        return (bool) config('tradex_auth.multi_account_ip.enabled', true);
    }

    private function blockKey(Request $request): string
    {
        return 'api-login-hostile-ip|'.$this->ipHash($request);
    }

    private function incidentKey(Request $request): string
    {
        return 'api-login-hostile-ip-incident|'.$this->ipHash($request);
    }

    private function blockedEventKey(Request $request): string
    {
        return 'api-login-hostile-ip-blocked-event|'.$this->ipHash($request);
    }

    private function ipHash(Request $request): string
    {
        return hash('sha256', (string) $request->ip());
    }
}
