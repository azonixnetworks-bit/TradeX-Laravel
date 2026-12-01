<?php

namespace App\Http\Controllers\Api\Profile;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Profile\ConfirmProfileContactChangeRequest;
use App\Models\User;
use App\Services\Profile\ProfileContactChangeService;
use Illuminate\Http\JsonResponse;

class ConfirmWhatsAppChangeController extends Controller
{
    public function __invoke(
        ConfirmProfileContactChangeRequest $request,
        ProfileContactChangeService $contacts
    ): JsonResponse {
        $user = $request->user();

        abort_unless(
            $user instanceof User,
            401,
            'Unauthenticated.'
        );

        $next = $contacts->confirmWhatsApp(
            $user,
            $request->validated(),
            $request
        );

        return response()->json([
            'success' => true,
            'message' => 'Registered email verified. A code was sent to the new mobile number.',
            'data' => $next,
        ]);
    }
}
