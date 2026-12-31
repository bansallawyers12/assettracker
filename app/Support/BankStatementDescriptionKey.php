<?php

namespace App\Support;

use Illuminate\Support\Str;

class BankStatementDescriptionKey
{
    /**
     * Normalise a statement description so the same payee matches next month.
     */
    public static function from(?string $description): string
    {
        $text = Str::upper(trim((string) $description));
        $text = preg_replace('/\s+/', ' ', $text) ?? $text;
        $text = preg_replace(
            '/^(DIRECT DEBIT|PAYMENT TO|TRANSFER TO|EFTPOS|BPAY|VISA PURCHASE|DEBIT CARD PURCHASE)\s+/',
            '',
            $text
        ) ?? $text;
        $text = preg_replace('/\s+\d{4,}$/', '', $text) ?? $text;

        return trim($text);
    }
}
