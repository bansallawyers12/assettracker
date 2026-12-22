<?php

namespace App\Support;

use App\Models\BankAccount;
use App\Models\BusinessEntity;
use App\Models\BusinessEntityBankAccount;
use App\Models\Invoice;
use Illuminate\Support\Collection;

class InvoicePaymentDetails
{
    /**
     * Bank details the payer should use for this invoice.
     *
     * @return array{account_name: string, bank_name: string, bsb: string, account_number: string, reference: string}|null
     */
    public static function forInvoice(Invoice $invoice, BusinessEntity $businessEntity): ?array
    {
        $account = self::resolveAccount($invoice, $businessEntity);

        if ($account === null) {
            return null;
        }

        $accountNumber = trim((string) $account->account_number);
        $bsb = BankAccount::formatBsb($account->bsb);

        if ($accountNumber === '' || $bsb === null || $bsb === '') {
            return null;
        }

        $accountName = trim((string) ($account->account_name ?: $businessEntity->legal_name));

        return [
            'account_name' => $accountName !== '' ? $accountName : $businessEntity->legal_name,
            'bank_name' => trim((string) $account->bank_name),
            'bsb' => $bsb,
            'account_number' => $accountNumber,
            'reference' => (string) $invoice->invoice_number,
        ];
    }

    public static function resolveAccount(Invoice $invoice, BusinessEntity $businessEntity): ?BankAccount
    {
        $invoice->loadMissing(['asset.bankAccounts']);

        $collectionAccount = $invoice->asset?->bankAccountForRole(BankAccount::ROLE_RENT_COLLECTION);

        if ($collectionAccount instanceof BankAccount && self::isPayableOnEntity($collectionAccount, $businessEntity)) {
            return $collectionAccount;
        }

        $rentReceiving = self::entityAccountsForPurposes($businessEntity, [BankAccount::PURPOSE_RENT_RECEIVING]);

        if ($rentReceiving->count() === 1) {
            return $rentReceiving->first();
        }

        if ($rentReceiving->count() > 1) {
            return null;
        }

        $general = self::entityAccountsForPurposes($businessEntity, [BankAccount::PURPOSE_GENERAL]);

        if ($general->count() === 1) {
            return $general->first();
        }

        return null;
    }

    /**
     * @param  list<string>  $purposes
     * @return Collection<int, BankAccount>
     */
    private static function entityAccountsForPurposes(BusinessEntity $businessEntity, array $purposes): Collection
    {
        return $businessEntity->bankAccountLinksForDisplay()
            ->filter(fn (BusinessEntityBankAccount $link): bool => in_array($link->purpose, $purposes, true))
            ->map(fn (BusinessEntityBankAccount $link): ?BankAccount => $link->bankAccount)
            ->filter(fn (?BankAccount $account): bool => $account instanceof BankAccount && self::hasPayableNumbers($account))
            ->unique('id')
            ->values();
    }

    private static function isPayableOnEntity(BankAccount $account, BusinessEntity $businessEntity): bool
    {
        if (! self::hasPayableNumbers($account)) {
            return false;
        }

        return $account->hasLinkOnEntity($businessEntity, BankAccount::PURPOSE_RENT_RECEIVING)
            || $account->hasLinkOnEntity($businessEntity, BankAccount::PURPOSE_GENERAL);
    }

    private static function hasPayableNumbers(BankAccount $account): bool
    {
        return filled($account->bsb) && filled($account->account_number);
    }
}
