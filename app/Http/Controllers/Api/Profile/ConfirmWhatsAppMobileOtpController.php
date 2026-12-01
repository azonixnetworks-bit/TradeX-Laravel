<?php

namespace App\Http\Controllers\Api\Profile;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Profile\ConfirmWhatsAppMobileOtpRequest;
use App\Models\User;
use App\Services\Profile\ProfileContactChangeService;
use Illuminate\Http\JsonResponse;

class ConfirmWhatsAppMobileOtpController extends Controller
{
    public function __invoke(ConfirmWhatsAppMobileOtpRequest $request, ProfileContactChangeService $contacts): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $contacts->confirmWhatsAppMobile($user, $request->validated(), $request);

        $fresh = $user->fresh();

        return response()->json([
            'success' => true,
            'message' => 'Mobile number updated.',
            'data' => [
                'whatsapp_number' => $fresh?->whatsapp_number,
                'whatsapp_verified' => $fresh?->whatsapp_verified_at !== null,
            ],
        ]);
    }
}
