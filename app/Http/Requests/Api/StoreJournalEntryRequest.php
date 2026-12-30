<?php

namespace App\Http\Requests\Api;

use App\Support\ChartOfAccounts;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreJournalEntryRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Seed the chart before rules run so `exists:accounts,code` resolves.
        ChartOfAccounts::ensureSeeded();

        return true; // admin-only enforced in controller
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'event_id' => ['nullable', 'integer', 'exists:events,id'],
            'entry_date' => ['nullable', 'date'],
            'memo' => ['required', 'string', 'max:255'],
            'currency' => ['nullable', 'string', 'size:3'],
            'lines' => ['required', 'array', 'min:2'],
            'lines.*.account_code' => ['required', 'string', 'exists:accounts,code'],
            'lines.*.side' => ['required', Rule::in(['debit', 'credit'])],
            'lines.*.amount' => ['required', 'numeric', 'min:0.01'],
            'lines.*.memo' => ['nullable', 'string', 'max:255'],
        ];
    }
}
