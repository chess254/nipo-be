<?php

namespace App\Http\Requests\Api;

use App\Enums\UserRole;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class RegisterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:190', 'unique:users,email'],
            'phone' => ['nullable', 'string', 'regex:/^\+?[0-9\s-]{9,15}$/', 'unique:users,phone'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
            // Public sign-up is attendee/host only — admin is provisioned
            // out-of-band (seeder / tinker), never self-registered.
            'role' => ['nullable', Rule::in([UserRole::Attendee->value, UserRole::Host->value])],
            'bio' => ['nullable', 'string', 'max:500'],
            'venue_name' => ['nullable', 'string', 'max:120', 'required_if:role,'.UserRole::Host->value],
        ];
    }
}
