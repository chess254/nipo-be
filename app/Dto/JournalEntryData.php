<?php

namespace App\Dto;

use App\Support\LedgerLine;

readonly class JournalEntryData
{
    /**
     * @param  LedgerLine[]  $lines
     */
    public function __construct(
        public ?int $eventId,
        public ?string $entryDate,
        public string $memo,
        public ?string $currency,
        public array $lines,
    ) {}

    /** @param  array<string, mixed>  $data */
    public static function fromArray(array $data): self
    {
        return new self(
            eventId: isset($data['event_id']) ? (int) $data['event_id'] : null,
            entryDate: $data['entry_date'] ?? null,
            memo: $data['memo'],
            currency: isset($data['currency']) ? strtoupper($data['currency']) : null,
            lines: array_map(
                fn (array $l) => new LedgerLine(
                    accountCode: $l['account_code'],
                    side: $l['side'],
                    amount: (float) $l['amount'],
                    memo: $l['memo'] ?? null,
                ),
                $data['lines'],
            ),
        );
    }
}
