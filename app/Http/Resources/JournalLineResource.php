<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class JournalLineResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'account' => $this->whenLoaded('account', fn () => [
                'code' => $this->account->code,
                'name' => $this->account->name,
                'type' => $this->account->type->value,
            ]),
            'account_code' => $this->account?->code,
            'account_name' => $this->account?->name,
            'debit' => (float) $this->debit,
            'credit' => (float) $this->credit,
            'currency' => $this->currency,
            'session_id' => $this->session_id,
            'memo' => $this->memo,
        ];
    }
}
