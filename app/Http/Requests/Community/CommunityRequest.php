<?php

namespace App\Http\Requests\Community;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * Shared base for the Share-your-place endpoints.
 *
 * Not Trip\CartRequest: that base answers a validation failure with HTTP
 * 200, and here only *refusals* are 200 (`data.reason`, which the app says in
 * the reader's language). A malformed request — a missing latitude, a PDF
 * where a photo goes — is a 422 with the same `{success, message}` envelope.
 *
 * `$membersOnly` refuses the app's throwaway guest accounts (User::isGuest)
 * before anything is validated, so a guest is told to sign in rather than
 * shown field errors for a form they cannot send.
 */
abstract class CommunityRequest extends FormRequest
{
    protected bool $membersOnly = false;

    public function authorize(): bool
    {
        return !$this->membersOnly || !(auth()->user()?->isGuest() ?? true);
    }

    protected function failedAuthorization()
    {
        throw new HttpResponseException(response()->json([
            'success' => false,
            'message' => 'Sign in to share places on Tourkokan.',
            'data'    => ['reason' => 'sign_in_required'],
        ], 200));
    }

    protected function failedValidation(Validator $validator)
    {
        throw new HttpResponseException(
            response()->json(['success' => false, 'message' => $validator->errors()], 422)
        );
    }

    /** A GPS position, as the phone reports it. */
    protected function positionRules(bool $required = true): array
    {
        $presence = $required ? 'required' : 'nullable';

        return [
            'latitude'  => "{$presence}|numeric|between:-90,90" . ($required ? '' : '|required_with:longitude'),
            'longitude' => "{$presence}|numeric|between:-180,180" . ($required ? '' : '|required_with:latitude'),
        ];
    }
}
