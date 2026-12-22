---
paths:
  - app/Http/Controllers/BalanceSheetEntryController.php
  - app/Http/Controllers/InvoiceController.php
---

# Controllers

## Deposits post to 1500; 1150 Deposits Paid is manual-journal only
Confirmed decision (reaffirmed Aug 2026): property deposits use `asset_purchase` and post to Property & Assets (Capital) 1500. Do not add a deposit type, a deposit marker on the form, or automatic posting to 1150 — both were considered and rejected because they require a settlement reclass (Dr 1500 / Cr 1150) that understates the property whenever someone forgets it.
1150 Deposits Paid stays active on purpose for the occasional manual journal on deals where committed-but-unsettled funds must be visible (Dr 1150 / Cr 2500 on exchange, Dr 1500 / Cr 1150 at settlement). Do not deactivate or delete it, and do not wire it into TransactionPostingService — BalanceSheetEntryFlowTest asserts the service references neither TYPE_DEPOSIT_PAID nor findByName('Deposits Paid').

## Manual invoice create links asset/lease and GST
Manual Create Invoice must link optional asset_id/lease_id (lease must belong to asset/entity), require chart account_code from the full active chart (default 4100), accept gst_basis inclusive|exclusive|none|manual + gst_percent (default 10 inclusive; none forces 0% GST), and suggest invoice numbers as INV{entityId}-YYYYMM### with due_date default issue+7 (Invoice::PAYMENT_TERMS_DAYS). Rent invoices use the same 7-day term. Approved and partially paid rent invoices are emailed once, from two days before that due date through the due date (Australia/Melbourne), so a missed morning still sends. The sent copy is stored on the primary administrator mailbox, or on active staff when that account is absent. line_total is always the cash total for InvoicePostingService. Mixed rates (manual) require lines.*.tax_code of gst, gst_income, gst_expense, or free: store gst_rate 0.10 (inclusive of the cash line) or 0. gst_income and gst_expense also store gst_treatment so the display split can differ from the account; plain gst leaves gst_treatment null and the split follows the account. Set invoice gst_amount to the sum of line GST. Do not store gst_rate 0 on every mixed line or accept one invoice TOTAL GST instead of per-line rates — posting reads gst_rate, so a header-only total leaves GST inside the P&L account. Prefer Rent invoices UI for recurring rent. Persist gst_basis on invoices. Edit draft invoices with the same fields/validation as create; posted invoices stay read-only. Save & post persists and posts in one DB transaction. RentInvoiceService uses leases.rental_amount + payment_frequency; GST follows leases.gst_applicable (true = inclusive 10%, false = gst_basis none / 0% GST). New residential leases default gst_applicable false; Warehouse/Office/Shop/Suite default true. Lease-linked invoices cannot include negative lines or landlord fee deductions. Do not rewrite already-posted rent invoices.

## Invoice lease picker keeps past end_date leases
Lease end_date is planned term/expiry, not closed. invoiceFormContext must list all leases on Active assets (no end_date filter, no include_ended toggle). Drop a lease from the picker only by deleting the lease or setting the asset Inactive. Rent invoice generation may still skip past-end leases; that is separate from one-off Create Invoice. Do not reintroduce calendar-based hiding on this form.

## Invoice line unit_price may be negative
Manual invoice lines accept negative unit_price (fee/deduction lines that reduce the total). Do not re-add min:0 on lines.*.unit_price or min="0" on the unit price input. InvoicePostingService flips signed amounts to non-negative debit/credit sides (negative income/GST becomes a debit).

## Invoice line accounts use full chart
Manual invoice line account pickers and validation use ChartOfAccount::activeForSelect() (all active accounts), not income-only. Default remains 4100. UI label is Account. Do not re-restrict lines.*.account_code to income.

## Reactivate inactive 4100 for invoice defaults
ensureDefaultRentalIncomeAccount() must reactivate an existing inactive 4100 (firstOrCreate alone is not enough). Invoice form defaultAccountCode must stay 4100, never fall back to Bank/Cash just because 4100 was inactive.
