<?php

namespace App\Http\Controllers\Api\Payments;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Payments\PaymentMethodService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class PaymentMethodIndexController extends Controller
{
    public function __invoke(
        Request $request,
        PaymentMethodService $service
    ): JsonResponse {
        $user = $request->user();

        abort_unless(
            $user instanceof User,
            401,
            'Unauthenticated.'
        );

        $ttlSeconds = max(
            0,
            (int) config(
                'tradex.performance.payment_methods_cache_seconds',
                30
            )
        );

        $referralCode = strtoupper(trim((string) $request->query('referral_code', '')));
        $couponCode = $request->validate([
            'coupon_code' => ['nullable', 'string', 'max:30', 'regex:/^[A-Za-z0-9_-]+$/'],
        ])['coupon_code'] ?? null;
        $cacheKey = implode(':', [
            'tradex',
            'api',
            'payment-methods',
            'v2',
            (string) Cache::get('tradex:checkout-coupon:revision', '0'),
            (string) $user->getKey(),
            (string) ($user->updated_at?->getTimestamp() ?? 0),
            (string) $user->country_code,
            (string) $user->account_type,
            hash('sha256', $referralCode),
        ]);

        $data = $ttlSeconds === 0 || filled($couponCode)
            ? $service->methodsFor($user, $referralCode, $couponCode)
            : Cache::remember(
                $cacheKey,
                now()->addSeconds($ttlSeconds),
                fn (): array =>
                    $service->methodsFor($user, $referralCode)
            );

        return response()->json([
            'success' => true,
            'data' => $data,
        ]);
    }
}
