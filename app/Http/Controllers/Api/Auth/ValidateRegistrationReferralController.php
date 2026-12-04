<?php

namespace App\Http\Controllers\Api\Auth;

use App\Http\Controllers\Controller;
use App\Services\Auth\Registration\RegistrationReferralValidator;
use App\Services\Security\AbuseDetectionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ValidateRegistrationReferralController extends Controller
{
    public function __invoke(
        Request $request,
        RegistrationReferralValidator $referrals,
        AbuseDetectionService $abuse
    ): JsonResponse {
        $validated = $request->validate([
            'referral_code' => [
                'required',
                'string',
                'max:30',
                'regex:/^[A-Za-z0-9_-]+$/',
            ],
        ]);

        $valid = $referrals->findEligible($validated['referral_code']) !== null;

        if (! $valid) {
            $abuse->recordRejectedReferral($validated['referral_code'], $request);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'valid' => $valid,
            ],
        ])->header('Cache-Control', 'private, no-store');
    }
}
