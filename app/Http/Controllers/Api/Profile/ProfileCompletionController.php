<?php

namespace App\Http\Controllers\Api\Profile;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Profile\ProfileCompletionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProfileCompletionController extends Controller
{
    public function show(Request $request, ProfileCompletionService $service): JsonResponse
    {
        return response()->json(['data' => $service->overview($this->user($request))]);
    }

    public function update(Request $request, ProfileCompletionService $service): JsonResponse
    {
        $data = $request->validate([
            'full_name' => ['sometimes', 'string', 'min:2', 'max:150'],
            'confirm_full_name' => ['required_with:full_name', 'boolean'],
            'country_code' => ['sometimes', 'string', 'size:2', 'alpha'],
            'date_of_birth' => ['sometimes', 'nullable', 'date', 'before:today'],
            'address' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ]);

        return response()->json(['data' => $service->updateDetails($this->user($request), $data)]);
    }

    public function requestEmail(Request $request, ProfileCompletionService $service): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'email:rfc', 'max:254']]);

        return response()->json(['data' => $service->requestEmail($this->user($request), $data['email'])]);
    }

    public function confirmEmail(Request $request, ProfileCompletionService $service): JsonResponse
    {
        return response()->json(['data' => $service->confirmEmail($this->user($request), $this->challenge($request))]);
    }

    public function requestPasswordOtp(Request $request, ProfileCompletionService $service): JsonResponse
    {
        return response()->json(['data' => $service->requestPasswordOtp($this->user($request))]);
    }

    public function updatePassword(Request $request, ProfileCompletionService $service): JsonResponse
    {
        $challenge = $this->challenge($request);
        $data = $request->validate([
            'current_password' => ['nullable', 'string', 'max:255'],
            'password' => ['required', 'string', 'min:8', 'max:255', 'confirmed'],
        ]);

        return response()->json(['data' => $service->updatePassword($this->user($request), [...$challenge, ...$data])]);
    }

    public function recovery(Request $request, ProfileCompletionService $service): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'email:rfc', 'max:254']]);

        return response()->json(['data' => $service->requestRecovery($this->user($request), $data['email'], $request)], 201);
    }

    private function challenge(Request $request): array
    {
        return $request->validate([
            'challenge_id' => ['required', 'uuid'],
            'challenge_token' => ['required', 'string', 'size:64'],
            'otp_code' => ['required', 'digits:6'],
        ]);
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
