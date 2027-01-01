<?php

namespace Database\Seeders;

use App\Models\ChartOfAccount;
use Illuminate\Database\Seeder;

/**
 * Seeds the canonical global chart of accounts drawn from public/Charts of Accounts.xlsx.
 *
 * Safe to re-run on live:
 *   - Existing accounts: only metadata (name, type, category, description, is_active) is updated.
 *     Financial fields (opening_balance, current_balance) are NEVER touched on update.
 *   - New accounts: created with zero balances.
 *
 *   php artisan db:seed --class=ChartOfAccountSeeder
 *
 * The optional `php artisan xero:chart-of-accounts` command uses overlapping account codes;
 * run it with `--force` only if you intend to replace metadata on those codes.
 */
class ChartOfAccountSeeder extends Seeder
{
    public function run(): void
    {
        foreach ($this->chartOfAccountRows() as [$code, $name, $type, $category, $description]) {
            $existing = ChartOfAccount::where('account_code', $code)
                ->first();

            if ($existing) {
                $existing->update([
                    'account_name' => $name,
                    'account_type' => $type,
                    'account_category' => $category,
                    'description' => $description,
                    'is_active' => true,
                ]);
            } else {
                ChartOfAccount::create([
                    'account_code' => $code,
                    'account_name' => $name,
                    'account_type' => $type,
                    'account_category' => $category,
                    'description' => $description,
                    'is_active' => true,
                    'opening_balance' => 0,
                    'current_balance' => 0,
                ]);
            }
        }
    }

    /**
     * Each row: [code, name, type, category, description]
     *
     * @return list<array{0:string, 1:string, 2:string, 3:string, 4:string}>
     */
    private function chartOfAccountRows(): array
    {
        return [
            // ── ASSETS ──────────────────────────────────────────────────────────
            ['1100', 'Bank / Cash Account', 'asset', 'current_asset', 'Operating bank and cash accounts'],
            ['1130', 'Accounts Receivable', 'asset', 'current_asset', 'Amounts owed by customers for invoiced sales'],
            ['1140', 'GST Receivable', 'asset', 'current_asset', 'GST credits on purchases awaiting BAS refund or offset'],
            ['1150', 'Deposits Paid', 'asset', 'current_asset', 'Manual-journal only for committed-but-unsettled deposits (Dr 1150 / Cr 2500 on exchange; Dr 1500 / Cr 1150 at settlement). Property deposits on transactions use Asset Purchase → 1500 — not this account.'],
            ['1500', 'Property & Assets (Capital)', 'asset', 'fixed_asset', 'Investment properties and capital assets held by the entity'],
            ['1590', 'Accumulated Depreciation', 'asset', 'fixed_asset', 'Contra-asset — accumulated depreciation on capital assets'],

            // ── LIABILITIES ─────────────────────────────────────────────────────
            ['0510', 'Income Tax Payable', 'liability', 'current_liability', 'Income tax payable to the ATO'],
            ['2100', 'GST Clearing', 'liability', 'current_liability', 'Net GST payable or refundable — cleared each BAS period'],
            ['2120', 'PAYG Payable', 'liability', 'current_liability', 'Pay As You Go withholding payable to the ATO'],
            ['2130', 'Super Payable', 'liability', 'current_liability', 'Superannuation contributions accrued but not yet paid'],
            ['2500', 'Director / Entity Loan', 'liability', 'long_term_liability', 'Loans from directors or related entities'],
            ['4000', 'Long Term Loans', 'liability', 'long_term_liability', 'Mortgage and other long-term borrowings'],

            // ── EQUITY ──────────────────────────────────────────────────────────
            ['3100', 'Owner Drawings (Personal)', 'equity', 'equity', 'Withdrawals made by the owner for personal use'],
            ['3120', 'Retained Earnings', 'equity', 'equity', 'Accumulated profits from prior periods — use for manual year-end closing entries if required'],
            ['3190', 'Opening Balance Equity', 'equity', 'equity', 'Offset for entity opening balance journals — do not use for day-to-day transactions'],
            ['3200', 'Share Capital / Contributed Equity', 'equity', 'equity', 'Capital contributed by owners or shareholders'],

            // ── INCOME ──────────────────────────────────────────────────────────
            ['4100', 'Rental Income', 'income', 'operating_income', 'Rent received from tenants for leased properties'],
            ['4150', 'Reimbursement of Expenses', 'income', 'operating_income', 'Expenses recharged to and reimbursed by tenants or third parties'],
            ['4200', 'Interest Income', 'income', 'other_income', 'Interest earned on bank deposits and loans receivable'],
            ['4900', 'Other Income', 'income', 'other_income', 'Miscellaneous income not classified elsewhere'],
            ['4910', 'Gain on Disposal of Assets', 'income', 'other_income', 'Gain when a depreciable asset is sold for more than its book value'],

            // ── EXPENSES ────────────────────────────────────────────────────────
            ['5100', 'Water Service Expenses', 'expense', 'operating_expense', 'Water usage and sewerage charges for investment properties'],
            ['5110', 'Management Fees', 'expense', 'operating_expense', 'Property management fees paid to managing agents'],
            ['5120', 'Legal Expenses', 'expense', 'operating_expense', 'Legal and conveyancing costs related to property or entity matters'],
            ['5125', 'ASIC Fees', 'expense', 'operating_expense', 'ASIC annual review fees and other regulatory filing charges'],
            ['5130', 'Land Tax', 'expense', 'operating_expense', 'State land tax assessed on investment property holdings'],
            ['5140', 'Valuation & Rates', 'expense', 'operating_expense', 'Council rates, water rates, and independent property valuations'],
            ['5150', 'OC Fees', 'expense', 'operating_expense', "Owners' corporation / body corporate levies"],
            ['5160', 'Repairs & Maintenance', 'expense', 'operating_expense', 'Routine repairs and maintenance costs for investment properties'],
            ['5170', 'Wages & Salaries', 'expense', 'operating_expense', 'Employee wages and salaries (excludes super)'],
            ['5180', 'Superannuation', 'expense', 'operating_expense', 'Superannuation contributions paid or accrued'],
            ['5195', 'Depreciation Expense', 'expense', 'operating_expense', 'Depreciation on capital assets'],
            ['5200', 'Marketing & Advertising', 'expense', 'operating_expense', 'Marketing, advertising, and listing promotion costs'],
            ['5210', 'Travel Expenses', 'expense', 'operating_expense', 'Travel and accommodation related to the business'],
            ['5220', 'Rent & Office Utilities', 'expense', 'operating_expense', 'Office rent and non-property utilities (property water uses 5100)'],
            ['5230', 'Cost of Goods Sold', 'expense', 'operating_expense', 'Direct costs of goods or services sold'],
            ['5240', 'Related Party Expenses', 'expense', 'operating_expense', 'Rent paid to or purchases from related parties'],
            ['7500', 'Interest Expense', 'expense', 'operating_expense', 'Interest on mortgages and other borrowings'],
            ['7510', 'Loan Fees', 'expense', 'operating_expense', 'Loan establishment, package, and other borrowing fees (cash path); on a loan ledger these still capitalise vs 4000'],
            ['5900', 'Other Expenses', 'expense', 'other_expense', 'Miscellaneous expenses not classified elsewhere'],
            ['5910', 'Loss on Disposal of Assets', 'expense', 'other_expense', 'Loss when a depreciable asset is sold for less than its book value'],
        ];
    }
}
