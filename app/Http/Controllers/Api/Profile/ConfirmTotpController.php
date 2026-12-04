<?php

namespace App\Http\Controllers\Api\Profile;

use App\Exceptions\AuthApiException;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\AuditLog;
use Throwable;
use App\Services\Auth\TotpService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ConfirmTotpController extends Controller
{
    public function __invoke(Request $request, TotpService $totp): JsonResponse
    {
        $data = $request->validate(['totp_code' => ['required', 'string', 'regex:/^\d{6}$/']]);
        /** @var User $user */
        $user = $request->user();

        try {
            DB::transaction(function () use ($user, $data, $totp): void {
                /** @var User $locked */
                $locked = User::query()->lockForUpdate()->findOrFail($user->getKey());
                if ($locked->hasConfirmedTotp()) {
                    throw new AuthApiException(409, 'TOTP_ALREADY_CONFIGURED', 'Authenticator security is already configured.');
                }
                if (blank($locked->totp_secret)) {
                    throw new AuthApiException(409, 'TOTP_SETUP_REQUIRED', 'Start authenticator setup first.');
                }
                $step = $totp->matchingStep((string) $locked->totp_secret, (string) $data['totp_code']);
                if ($step === null) {
                    throw new AuthApiException(422, 'INVALID_TOTP', 'The authenticator code is invalid or expired.');
                }
                $locked->forceFill(['totp_confirmed_at' => now(), 'totp_last_used_step' => $step])->save();
            });
        } catch (Throwable $exception) {
            if ($exception instanceof AuthApiException && $exception->apiCode === 'INVALID_TOTP') {
                AuditLog::record('USER', $user->getKey(), 'USER_TOTP_ENABLE_FAILED', 'SECURITY', 'USER', $user->getKey(), null, ['reason' => 'INVALID_TOTP'], $request->ip(), $request->userAgent());
            }
            throw $exception;
        }

        AuditLog::record('USER', $user->getKey(), 'USER_TOTP_ENABLED', 'SECURITY', 'USER', $user->getKey(), null, ['method' => 'AUTHENTICATOR_APP'], $request->ip(), $request->userAgent());

        return response()->json(['data' => ['totp_confirmed' => true]]);
    }
}
