<?php

namespace App\Http\Controllers\Api\Profile;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Auth\Registration\TotpProvisioningService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SetupTotpController extends Controller
{
    public function __invoke(Request $request, TotpProvisioningService $totp): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        return response()->json(['data' => $totp->setupForUser($user)]);
    }
}
