<?php

namespace App\Http\Controllers\Api\Auth;

use App\Http\Controllers\Controller;
use App\Models\UserDevice;
use App\Services\Auth\PhoneAuthService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PhoneAuthController extends Controller
{
    public function start(Request $request, PhoneAuthService $service): JsonResponse
    {
        $data = $request->validate([
            'phone' => ['required', 'string', 'max:30'],
            'country_code' => ['required', 'string', 'size:2'],
        ]);

        return response()->json(['success' => true, 'data' => $service->start($data['phone'], $data['country_code'])], 201);
    }

    public function verify(Request $request, PhoneAuthService $service): JsonResponse
    {
        $data = $request->validate([
            'challenge_id' => ['required', 'uuid'],
            'challenge_token' => ['required', 'string', 'size:64'],
            'otp_code' => ['required', 'digits:6'],
        ]);

        return response()->json(['success' => true, 'data' => $service->verify($data['challenge_id'], $data['challenge_token'], $data['otp_code'])]);
    }

    public function complete(Request $request, PhoneAuthService $service): JsonResponse
    {
        $data = $request->validate([
            'challenge_id' => ['required', 'uuid'],
            'challenge_token' => ['required', 'string', 'size:64'],
            'accept_risk' => ['accepted'],
            'accept_disclaimer' => ['accepted'],
            'accept_terms' => ['accepted'],
            'google_credential' => ['nullable', 'string', 'max:20000'],
            'password' => ['required_without:google_credential', 'nullable', 'string', 'min:8', 'max:1024', 'confirmed'],
            'installation_id' => ['required', 'uuid'],
            'platform' => ['required', Rule::in([
                UserDevice::PLATFORM_ANDROID,
                UserDevice::PLATFORM_IOS,
                UserDevice::PLATFORM_WINDOWS,
                UserDevice::PLATFORM_MACOS,
                UserDevice::PLATFORM_WEB,
            ])],
            'device_name' => ['nullable', 'string', 'max:150'],
            'device_model' => ['nullable', 'string', 'max:150'],
            'os_version' => ['nullable', 'string', 'max:100'],
            'app_version' => ['nullable', 'string', 'max:50'],
            'device_public_key' => ['nullable', 'string', 'max:10000'],
        ]);

        return response()->json(['success' => true, 'data' => $service->complete(
            $data['challenge_id'], $data['challenge_token'], $data, $request,
            $data['google_credential'] ?? null, $data['password'] ?? null
        )]);
    }

    public function login(Request $request, PhoneAuthService $service): JsonResponse
    {
        $data = $request->validate([
            'phone' => ['required', 'string', 'max:30'],
            'password' => ['required', 'string', 'max:1024'],
            'installation_id' => ['required', 'uuid'],
            'platform' => ['required', Rule::in([
                UserDevice::PLATFORM_ANDROID,
                UserDevice::PLATFORM_IOS,
                UserDevice::PLATFORM_WINDOWS,
                UserDevice::PLATFORM_MACOS,
                UserDevice::PLATFORM_WEB,
            ])],
            'device_name' => ['nullable', 'string', 'max:150'],
            'device_model' => ['nullable', 'string', 'max:150'],
            'os_version' => ['nullable', 'string', 'max:100'],
            'app_version' => ['nullable', 'string', 'max:50'],
            'device_public_key' => ['nullable', 'string', 'max:10000'],
        ]);

        return response()->json([
            'success' => true,
            'data' => $service->login($data['phone'], $data['password'], $data, $request),
        ]);
    }

    public function verifyLogin(Request $request, PhoneAuthService $service): JsonResponse
    {
        $data = $request->validate([
            'challenge_id' => ['required', 'uuid'],
            'challenge_token' => ['required', 'string', 'size:64'],
            'otp_code' => ['required', 'digits:6'],
            'replace_device_uuid' => ['required', 'uuid'],
            'installation_id' => ['required', 'uuid'],
            'platform' => ['required', Rule::in([
                UserDevice::PLATFORM_ANDROID,
                UserDevice::PLATFORM_IOS,
                UserDevice::PLATFORM_WINDOWS,
                UserDevice::PLATFORM_MACOS,
                UserDevice::PLATFORM_WEB,
            ])],
            'device_name' => ['nullable', 'string', 'max:150'],
            'device_model' => ['nullable', 'string', 'max:150'],
            'os_version' => ['nullable', 'string', 'max:100'],
            'app_version' => ['nullable', 'string', 'max:50'],
            'device_public_key' => ['nullable', 'string', 'max:10000'],
        ]);

        return response()->json([
            'success' => true,
            'data' => $service->verifyLogin(
                $data['challenge_id'],
                $data['challenge_token'],
                $data['otp_code'],
                $data['replace_device_uuid'],
                $data,
                $request,
            ),
        ]);
    }
}
