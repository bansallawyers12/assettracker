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

        $fallbackName = $businessEntity->invoiceSellerName();
        $accountName = trim((string) ($account->account_name ?: $fallbackName));

        return [
            'account_name' => $accountName !== '' ? $accountName : $fallbackName,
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

        if ($collectionAccount instanceof BankAccount && self::isCollectionAccountForInvoice($collectionAccount, $businessEntity)) {
            return $collectionAccount;
        }

        $ownAccount = self::uniquePayableAccount($businessEntity);

        if ($ownAccount instanceof BankAccount) {
            return $ownAccount;
        }

        if (self::hasAmbiguousPayableAccounts($businessEntity) || ! $businessEntity->isTrust()) {
            return null;
        }

        $trustees = $businessEntity->corporateTrusteeCompanies();

        if ($trustees->count() !== 1) {
            return null;
        }

        return self::uniquePayableAccount($trustees->first());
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

    /**
     * @return Collection<int, BankAccount>
     */
    private static function payableCandidates(BusinessEntity $businessEntity): Collection
    {
        $rentReceiving = self::entityAccountsForPurposes($businessEntity, [BankAccount::PURPOSE_RENT_RECEIVING]);

        if ($rentReceiving->isNotEmpty()) {
            return $rentReceiving;
        }

        return self::entityAccountsForPurposes($businessEntity, [BankAccount::PURPOSE_GENERAL]);
    }

    private static function uniquePayableAccount(BusinessEntity $businessEntity): ?BankAccount
    {
        $candidates = self::payableCandidates($businessEntity);

        return $candidates->count() === 1 ? $candidates->first() : null;
    }

    private static function hasAmbiguousPayableAccounts(BusinessEntity $businessEntity): bool
    {
        return self::payableCandidates($businessEntity)->count() > 1;
    }

    private static function isCollectionAccountForInvoice(BankAccount $account, BusinessEntity $businessEntity): bool
    {
        if (! self::hasPayableNumbers($account) || ! self::isPayablePurpose($account)) {
            return false;
        }

        if (self::isPayableOnEntity($account, $businessEntity)) {
            return true;
        }

        return $businessEntity->corporateTrusteeCompanies()
            ->contains(fn (BusinessEntity $trustee): bool => self::isPayableOnEntity($account, $trustee));
    }

    private static function isPayableOnEntity(BankAccount $account, BusinessEntity $businessEntity): bool
    {
        if (! self::hasPayableNumbers($account)) {
            return false;
        }

        return $account->hasLinkOnEntity($businessEntity, BankAccount::PURPOSE_RENT_RECEIVING)
            || $account->hasLinkOnEntity($businessEntity, BankAccount::PURPOSE_GENERAL);
    }

    private static function isPayablePurpose(BankAccount $account): bool
    {
        return in_array($account->account_purpose, [
            BankAccount::PURPOSE_RENT_RECEIVING,
            BankAccount::PURPOSE_GENERAL,
        ], true);
    }

    private static function hasPayableNumbers(BankAccount $account): bool
    {
        return filled($account->bsb) && filled($account->account_number);
    }
}
