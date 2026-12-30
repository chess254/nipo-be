<?php

namespace App\Http\Requests\Api;

use App\Enums\PaymentProvider;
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
            'provider' => ['required', Rule::enum(PaymentProvider::class)],
            'phone' => ['required', 'string', 'regex:/^\+?[0-9\s-]{9,15}$/'],
            'attendee_names' => ['nullable', 'array', 'min:1', 'max:10'],
            'attendee_names.*' => ['string', 'max:120'],
        ];
    }
}
