<?php

namespace App\Http\Requests\Api;

use Illuminate\Foundation\Http\FormRequest;

class StoreEventRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // role/ownership enforced in EventService
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'min:3', 'max:120'],
            'city' => ['required', 'string'],
            'neighborhood' => ['required', 'string'],
            'genre' => ['required', 'string'],
            'description' => ['nullable', 'string'],
            'venue' => ['required', 'string'],
            'address' => ['nullable', 'string'],
            'doors_open' => ['nullable', 'string'],
            'age_limit' => ['nullable', 'string'],
            'lineup' => ['nullable', 'array'],
            'lineup.*' => ['string'],
            'theme' => ['required', 'in:pattern-coral,pattern-teal,pattern-brass'],
            'currency' => ['required', 'string', 'size:3'],
            'starts_at' => ['required', 'date'],
            'tiers' => ['required', 'array', 'min:1', 'max:4'],
            'tiers.*.name' => ['required', 'string'],
            'tiers.*.price' => ['required', 'integer', 'min:1'],
            'tiers.*.perks' => ['nullable', 'array'],
            'tiers.*.perks.*' => ['string'],
        ];
    }
}
