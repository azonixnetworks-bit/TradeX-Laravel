<?php

namespace App\Http\Requests\Admin\Security;

use Illuminate\Foundation\Http\FormRequest;

class CreateManualBackupRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'confirmation' => ['required', 'accepted'],
            'totp_code' => ['required', 'digits:6'],
        ];
    }

    public function messages(): array
    {
        return [
            'confirmation.accepted' => 'Confirm that you want to create a new verified backup.',
            'totp_code.digits' => 'Enter the current 6-digit authenticator code.',
        ];
    }
}
