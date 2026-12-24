<?php

namespace App\Http\Requests\Api;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // auth enforced by route middleware
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'event_id' => ['required', 'integer', 'exists:events,id'],
            'tier_id' => ['required', 'integer', 'exists:ticket_tiers,id'],
            'quantity' => ['required', 'integer', 'min:1', 'max:10'],
            'provider' => ['required', Rule::in(['mpesa', 'airtel_money'])],
            'phone' => ['required', 'string', 'regex:/^\+?[0-9\s-]{9,15}$/'],
        ];
    }
}
