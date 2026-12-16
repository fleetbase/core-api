<?php

namespace Fleetbase\Http\Requests;

class LoginRequest extends FleetbaseRequest
{
    /**
     * Determine if the user is authorized to make this request.
     *
     * @return bool
     */
    public function authorize()
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules()
    {
        return [
            // Intentionally no 'exists:users,email' rule here — exposing whether
            // an identity exists in the database enables user enumeration attacks.
            // Validation of identity existence is handled in the controller with
            // a generic error message to prevent information leakage.
            // A string only: MySQL compares anything else with these columns by numeric cast,
            // so 0 would match every email address that doesn't start with a digit.
            'identity'  => ['required', 'string'],
            // Two-factor sign-in finishes with the token its verification returned instead of
            // a password; the controller only accepts it for the identity it belongs to.
            'password'  => ['required_without:authToken', 'nullable', 'string'],
            'authToken' => ['nullable', 'string'],
        ];
    }

    /**
     * Get the error messages for the defined validation rules.
     *
     * @return array
     */
    public function messages()
    {
        return [
            'identity.required'         => 'An email address or phone number is required.',
            'identity.string'           => 'Enter your email address or phone number as text.',
            'password.required_without' => 'A password is required.',
            'password.string'           => 'A password is required.',
        ];
    }
}
