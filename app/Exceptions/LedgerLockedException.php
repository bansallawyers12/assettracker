<?php

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;
use RuntimeException;

class LedgerLockedException extends RuntimeException implements ShouldntReport
{
    public static function forDate(string $entityName, string $lockDate, string $ledgerDate): self
    {
        return new self(
            $entityName.' is locked up to and including '.$lockDate
            .'. This change would affect the ledger on '.$ledgerDate
            .'. Save it as a draft, or ask the administrator to lift the lock.'
        );
    }
}
