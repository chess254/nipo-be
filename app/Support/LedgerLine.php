<?php

namespace App\Support;

/**
 * A single posting leg: account code + debit/credit amount.
 */
readonly class LedgerLine
{
    public function __construct(
        public string $accountCode,
        public string $side, // 'debit' | 'credit'
        public float $amount,
        public ?string $memo = null,
    ) {}

    public static function debit(string $accountCode, float $amount, ?string $memo = null): self
    {
        return new self($accountCode, 'debit', $amount, $memo);
    }

    public static function credit(string $accountCode, float $amount, ?string $memo = null): self
    {
        return new self($accountCode, 'credit', $amount, $memo);
    }
}
