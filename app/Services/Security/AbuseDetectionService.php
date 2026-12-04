<?php

namespace App\Services\Security;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Http\Request;

class AbuseDetectionService
{
    public function recordRejectedReferral(string $rawCode, Request $request): void
    {
        $windowStart = now()->subMinutes($this->windowMinutes());
        $fingerprint = substr(hash_hmac(
            'sha256',
            strtoupper(trim($rawCode)),
            (string) config('app.key')
        ), 0, 24);

        AuditLog::record(
            'GUEST', null, 'REFERRAL_CODE_REJECTED', 'SECURITY',
            null, null, null,
            ['code_fingerprint' => $fingerprint],
            $request->ip(), $request->userAgent()
        );

        $distinct = AuditLog::query()
            ->where('action', 'REFERRAL_CODE_REJECTED')
            ->where('ip_address', $request->ip())
            ->where('created_at', '>=', $windowStart)
            ->get(['new_values'])
            ->pluck('new_values')
            ->map(fn (?array $values): ?string => $values['code_fingerprint'] ?? null)
            ->filter()
            ->unique()
            ->count();

        if ($distinct >= $this->threshold()) {
            $this->recordOnce(
                'REFERRAL_CODE_PROBING',
                null,
                $request,
                ['distinct_code_count' => $distinct, 'window_minutes' => $this->windowMinutes()]
            );
        }
    }

    public function recordRejectedPayment(User $user, Request $request, int $status): void
    {
        AuditLog::record(
            'USER', $user->getKey(), 'PAYMENT_REQUEST_REJECTED', 'SECURITY',
            'USER', $user->getKey(), null,
            ['route' => $request->route()?->getName(), 'status' => $status],
            $request->ip(), $request->userAgent()
        );

        $count = AuditLog::query()
            ->where('action', 'PAYMENT_REQUEST_REJECTED')
            ->where('actor_type', 'USER')
            ->where('actor_id', $user->getKey())
            ->where('ip_address', $request->ip())
            ->where('created_at', '>=', now()->subMinutes($this->windowMinutes()))
            ->count();

        if ($count >= $this->threshold()) {
            $this->recordOnce(
                'PAYMENT_ABUSE_ATTEMPT',
                $user,
                $request,
                ['rejected_request_count' => $count, 'window_minutes' => $this->windowMinutes()]
            );
        }
    }

    private function recordOnce(string $action, ?User $user, Request $request, array $metadata): void
    {
        $exists = AuditLog::query()
            ->where('action', $action)
            ->where('ip_address', $request->ip())
            ->when($user, fn ($query) => $query->where('actor_id', $user->getKey()))
            ->where('created_at', '>=', now()->subMinutes($this->windowMinutes()))
            ->exists();

        if ($exists) {
            return;
        }

        AuditLog::record(
            $user ? 'USER' : 'GUEST', $user?->getKey(), $action, 'SECURITY',
            $user ? 'USER' : null, $user?->getKey(), null, $metadata,
            $request->ip(), $request->userAgent()
        );
    }

    private function threshold(): int
    {
        return max(3, (int) config('tradex_security.abuse_detection.threshold', 5));
    }

    private function windowMinutes(): int
    {
        return max(1, (int) config('tradex_security.abuse_detection.window_minutes', 10));
    }
}
