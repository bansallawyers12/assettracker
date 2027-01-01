---
paths:
  - app/Services/TransactionPostingService.php
  - app/Services/BankStatementApplyService.php
  - 'app/Services/**'
  - 'app/Services/{FinancialReportService,BankAccountBalanceSnapshotService}.php'
  - app/Services/ManualJournalEntryService.php
  - app/Services/FinancialReportService.php
  - app/Services/BankStatementParseService.php
  - app/Services/InvoicePaymentService.php
  - app/Services/BankStatementMatchSuggester.php
---

# Services

## Loan ledger never posts to Bank/Cash
Operating journals on a loan-purpose account fund from 4000, including chart-account creates (Dr selected account / Cr 4000, or the reverse when the line reduces the loan). loan_repayments on a loan-purpose account unpost only when no other chart account is chosen (no 1100). A different chart account on that type posts against 4000. Offset↔loan internal_transfer posts 1100↔4000 only on the cash/offset side. loan_interest/fees still capitalise to 4000. asset_purchase on a loan ledger debits 1500 and credits 4000. Do not offer 1100 or 4000 as the coded other side (`ChartOfAccount::loanStatementExcludedCodes`). After deploy, run journals:repost-paid-transactions --types=loan_repayments,internal_transfer.

## Explicit director loans always post to 2500
All explicit director-loan transaction types (`director_loan_in`, out, repayment, and legacy aliases) post to Director / Entity Loan account 2500. Ignore stale `chart_of_account_id` overrides for these types; re-post affected paid rows after deployment.

## Keep imported funding types distinct
When creating transactions from chart-account reconciliation: account 2500 maps to director_loan_in/out; other liability inflows map to loan_drawdown; equity inflows map to equity_contribution. Do not use director_loan_in as a generic positive liability/equity type. The Change panel must preview that resolved type (`data-bank-import-chart-type-preview`) so the mapping is not invisible.

## Income tax payable stays on 0510
Account code 0510 maps to `income_tax_payment` (money out) or `income_tax_refund` (money in) on both the dashboard chart picker and statement chart create. Both types post to 0510. Do not reuse `bas_payments`, `payg_payment`, or `loan_drawdown`, and do not rewrite 0510 to `other_expenses`. Other liability codes keep the existing statement mapping. These two types stay out of type pickers, out of the GST worksheet, and out of property operating profit. They are allowed on a loan ledger so the chart selection can post against 4000. Re-save an already-posted payment to move it off 5900.

## chart_of_account_id cannot flip P&L ↔ balance sheet
`TransactionPostingService` may refine the type→CoA map with `chart_of_account_id` only when the override stays in the same class as the mapped account (income/expense vs asset/liability/equity). Incompatible overrides are ignored and logged. Explicit director-loan types still always post to 2500.

## Journal posting invariants: every type maps, every GL account exists, no unbalanced entries
P&L and the balance sheet only read journals where is_posted is true AND total_debit = total_credit, so a journal that is short one line disappears from both reports instead of failing loudly.

- Any new `Transaction` type added to `$incomeTypes` / `$expenseTypes` MUST get an entry in `TransactionPostingService::counterAccountMapping()`, otherwise paid rows never post. `tests/Feature/JournalPostingIntegrityTest.php` fails if a type is unmapped.
- Prefer dedicated expense codes over dumping everything into 5900: marketing 5200, travel 5210, rent/office utilities 5220, COGS 5230, related-party 5240, loan fees 7510, ASIC 5125. Keep 5900 for `other_expenses` and as fallback when a code is missing.
- The GL accounts posting depends on (1100 cash, 1130 AR, 2500 director loan, 4000 long-term loans, 2100 GST payable, 1140 GST receivable) are created on demand by `ensure*Account()` helpers. Do not reintroduce nullable lookups for them or `if ($accounts['x'])` guards — the array shape is non-nullable.
- `persistJournalEntry()` returns false and saves nothing when debits and credits differ by more than half a cent. Callers must return null on false.

## New purchase GST debits 2100; historical 1140 lines are retargeted, not reposted
`TransactionObserver::creating` sets `expense_gst_on_clearing` true when the caller did not set it. Purchase GST on those rows debits 2100. Dashboard split headers are saved inside `Transaction::withoutEvents`, so that path must set the flag itself before `save()`. The flag is not fillable. Income GST still credits 2100 either way.
`PurchaseGstJournalMover` (migration and `journals:move-purchase-gst-to-clearing`) only changes the account on journal lines that a Transaction already posted to 1140, and sets the flag on those transactions so a later edit stays on 2100. It does not change amounts or other lines. Manual journals and non-transaction sources stay on 1140. Do not use `journals:repost-paid-transactions` to move this GST.

## Explicit director-loan types follow the payment channel, not always 1100
`director_loan_in` / `director_loan_out` (and the other explicit director-loan types) fund from Bank/Cash 1100 ONLY when the transaction has a non-loan bank account with the bank_account channel. On a loan-purpose account they fund from Long Term Loans 4000 (in reduces the bank loan; out is a redraw), including when paid_by is another entity — do not debit AR 1130 for money that hit the loan facility. Never debit 1100 for director_loan_* on a loan ledger.

Funded outside the bank (director_funds / cash channel, or bank_account with a null bank_account_id) both legs post to 2500: the entry is visible on the account listing but moves neither cash nor the loan balance. This is deliberate — such an entry has no real second side, and debiting 1100 used to inflate Bank/Cash for money that never entered the bank. Money the director actually paid on the entity's behalf should be booked with the real expense or `asset_purchase` type plus `director_funds`, which credits 2500 properly.

Do not add synthetic 2500 lines for these types in FinancialReportService — `buildDirectorEntityLoanAccountBlock` excludes them on purpose and reads their real GL.

## Bank/Cash stays one GL (1100); per-account detail is a memo, not a sub-ledger
Do not split 1100 into per-purpose GL codes. Offset money is cash, so splitting changes presentation only and costs a migration, a full repost, reallocating manual journals/opening balances, and a wider isBankOrCashChartAccount heuristic.
The balance sheet 1100 row instead carries an optional `bank_breakdown` key (see FinancialReportService::bankCashBreakdown), attached only to the `financial.report_accounts.bank_cash` code and rendered only when not comparing. Lines come from BankAccountBalanceSnapshotService::entityBankBalancesAsOf() — the same book balances as the bank panel, entity-scoped, excluding loan-purpose accounts, dated paid_at ?? date to match journal entry dates.
journal_lines has no bank_account_id, so this can never tie exactly: the remainder is shown as `unattributed` (director funds, cross-entity, GST-exclusive differences). Do not present it as a GL sub-total or try to reconcile it by re-deriving funding-side posting rules in the report.

## Bank/Cash memo allocation follows bank ownership and journal cash amounts
The 1100 memo is scoped by bank_account.business_entity_id, not transaction.business_entity_id, so cross-entity cash belongs to the bank owner. Allocate Transaction::cashParts()['cash'] (statement direction only for transfers), exclude loan-purpose accounts, and show both legs of cash-to-cash transfers without changing 1100. Unresolvable/manual differences remain explicitly labelled as reconciliation differences. Keep comparison and CSV breakdowns aligned; skip breakdown work in entity-summary generation.

## Supersedes the older Bank/Cash memo implementation note
The earlier memo note saying it is transaction-entity scoped, hidden in comparisons, and expects cross-entity/GST differences is obsolete. Follow “Bank/Cash memo allocation follows bank ownership and journal cash amounts”; comparative and CSV output must include the allocation.

## Edit in place; reverse and void offset
Manual journals (source_type null) are edited in place on the same id. Reverse posts a new posted journal with flipped D/C, user-chosen date, and reverses_journal_entry_id pointing at the original — do not set source_type to JournalEntry or the offset drops out of the manual register. Void is a reverse on the original date plus voided_at on the original; both stay posted so the GL nets to zero. Do not delete. Cannot edit/reverse/void if already reversed or voided; cannot void a reversal (void the original). Opening-balance OPEN- references stay on edit.

## Director loan account-transactions rebuild
Account transactions for 2500 still use `buildDirectorEntityLoanAccountBlock`: opening is explicit/manual 2500 GL as of the day before start plus synthetics before start; closing adds in-period explicit/manual 2500 journal lines (`directorLoanManualGlReportLines`). Do not add synthetics for explicit `director_loan_*` types. Do not synthesise bank-received operating income (rent in an offset/bank) onto 2500, even when the bank owner differs from the booking entity. Do not feed this rebuild into balance sheet totals. Keep UI notices that a balanced Bank/Cash after cross-entity omit/PAY does not imply a 2500 receivable was booked for bank-routed income.

## Cash flow is category GL movement
`generateCashFlow` sums period movements by CoA category — not bank cash. Do not present it as a statement cash roll-forward. Loan interest/fees capitalised to 4000 are non-cash; cash↔cash 1100 washes stay invisible. Keep the Cash Flow report banner that explains capitalisation and offset↔loan vs cash↔cash.

## Consolidated reports do not eliminate intercompany
Multi-entity (“All” / multi-select) reports sum journals across entities. Do not implement automatic 2500/intercompany elimination without a product decision. Keep `data-consolidated-no-elimination` copy on consolidated banners so users know totals can double-count related-party loans.

## Report entity scope Tom Select uses body dropdown parent
Report filter Tom Selects must set `data-tomselect-dropdown-parent="body"` (and `tomselect-init` falls back via `[data-report-entity-scope-picker]`). Report shell filter bars stay `overflow-visible` so the list is not clipped before body parenting applies.

## Director loan on loan ledger posts 4000
director_loan_in/out on a loan-purpose bank account post Long Term Loans 4000 ↔ Director Loan 2500. Do not use Bank/Cash 1100 — the money never hit an operating/offset account. In reduces 4000; out is a redraw that increases 4000.

## Balance sheet 2500 is posted GL
Balance sheet 2500 is posted GL (debit−credit as-of), same as 4000/1100. Do not strip 2500 or replace it with buildDirectorEntityLoanAccountBlock synthetics — that rebuild is only for the 2500 account-transactions listing. Entity-summary director loan figures also use getAccountBalanceAsOf. Keep UI notices on the BS and Account Transactions report so users trust the BS figure when the listing differs.

## Report CoA rows respect entity ownership
P&L, balance sheet, cash flow, account-transactions, and related helpers must iterate ChartOfAccount via `availableForEntities($ids)` (firm/shared plus accounts owned by the report entities). Do not load every active CoA by type/category or other entities’ private accounts leak onto reports at $0. Config code lookups (1100/2500/…) stay `firmWide()`.

## Bank/Cash memo Unallocated is expected for manuals
Do not try to eliminate Unallocated by inventing bank attribution for manual journals. Surface the remainder as Unallocated / reconciliation difference and keep the parent 1100 row as the posted GL total. Balance sheet copy must say manuals belong in that remainder.

## Move-to-trust blocks closed and contact-only entities with inline guidance
AssetMoveToTrustService::sourceBlockedMessage / targetBlockedMessage explain reopen vs convert. Hide Move to trust on closed/contact-only company asset pages and show data-move-to-trust-blocked; form endpoint returns the same message as JSON 422. Candidate trusts stay operationalEntities() only.

## Statement CSV duplicate key is exact
CSV/XLSX statement duplicates use date + amount + description + optional reference + optional balance_after. Matching must use that full key: missing reference/balance must not match stored rows that have them, and vice versa. Blank mapped balance cells must omit balance_after (do not store 0.0). Identical legitimate lines are allowed up to how many times they appear; re-uploading the same file must not create extras.

## Bank statement uploads accept CSV and XLSX
`BankAccountImportController` validates `mimes:csv,txt,xlsx`. `BankCsvStatementParser` reads CSV/TXT natively and `.xlsx` via `BankStatementXlsxReader` (first sheet, ZipArchive — no PhpSpreadsheet). Reject legacy `.xls` with a re-save message.

## Statement column auto-map covers AU bank aliases
`BankCsvStatementParser::suggestMapping` matches Date/Description/Amount (and Debit/Credit/Balance) via exact and contains aliases (Processed Date, Payment Details, Money In/Out, AUD Amount, etc.) plus content scoring. Inspect responses include `mapping_complete` so the UI can show an auto-match banner; users still confirm or adjust before import.

## Reconcile can match unpaid invoices including partials
Reconcile Match invoice is a separate picker from Match existing (transactions). Accepts credits ≤ remaining invoice balance (exact remaining or partial). Accept creates invoice_payment via InvoicePaymentService with an allocation (Dr 1100 / Cr 1130). Do not create rental_income for a statement credit that belongs on open AR. Hidden on loan ledgers.

## Invoice payments use allocations, not rental_income
Invoice receipts always create invoice_payment via invoice_payment_allocations (never rental_income). Bank receipts: Dr 1100 / Cr 1130. Director-funded Record payment (`payment_channel=director_funds`, no bank): Dr 2500 / Cr 1130. Never change invoice totals or GST on part-pay. Status: approved → partial → paid; match when credit ≤ remaining balance. Statement Match invoice stays bank-only.

## Partial invoice auto-suggest needs name match
Auto-suggest partial invoice matches only when customer name appears in the statement description. Exact remaining-balance matches still suggest without a name. suggestMany depletes remaining so multiple partials can target one invoice.

## Mixed invoice GST is stored on each line
InvoicePostingService splits each line into net and GST with `line_total / (1 + gst_rate)`. Mixed-rate invoices must persist `gst_rate` 0.10 or 0 on the line. A header `gst_amount` with every line rate at 0 credits the full cash amount to the P&L account and nothing to GST Clearing.

## GST worksheet splits a paid invoice between 1A and 1B
A paid invoice receipt with no GST of its own still takes a proportional share of the invoice GST. Positive GST on Income (the saved line choice, or the account when that choice is empty) stays in GST collected (1A). Positive GST on Expense goes to GST credits (1B). A negative GST line on that invoice is not netted off 1A; its absolute value is added to GST credits (1B) as well. Sales ex GST stays cash minus the net stored invoice GST, not cash minus the gross credit. Do not move that net into purchases, and do not change the invoice total or the journals. A receipt that already stores its own GST amount is left unchanged. An invoice with no negative GST line keeps the previous split, so 1A and 1B still add back to that share. The GST credits link lists only rows whose worksheet credit is not zero, including those invoice receipts, and its GST column shows that credit. The Purchases link stays the expense list. The income transactions list Gross Amount is Ex GST plus GST collected, except when that receipt’s invoice has a negative GST line: then Gross Amount is this payment’s share of the positive income line gross. When the receipt’s GST is the whole bank amount and that GST matches a positive income line, Gross Amount is that line’s gross. The GST worksheet CSV supporting transactions show that same Gross Amount immediately before Amount. On that CSV, Sales and Purchases include GST: Sales is ex-GST sales plus GST collected, and Purchases is ex-GST purchases plus GST credits. The worksheet row G1 Total sales is that same inclusive sales figure, stored as g1, and sits with 1A and 1B. Unregistered entities keep g1 equal to sales ex GST. An entity that is not GST registered keeps the ex-GST amounts. Ex GST, GST collected, GST credits, and the account-transactions report stay on the worksheet split.

## Bulk rent invoices stay gross; commission is a separate bill
`generateRentInvoiceBatch` writes one rent draft per lease per calendar month in the range (issue date the 1st, or the lease start date when the lease begins later that month; skip months that already have an invoice). An optional commission percent creates an unpaid `management_fees` transaction on that same date (5110 when later paid, GST 10% inclusive on the fee, vendor = agent name). Do not set subject_to_bas; that marker stays optional. Do not put that fee on the tenant invoice as a negative line. Match an existing fee by `(lease {id}) - {Month Year}` in the description so a re-run does not duplicate it. Cap the range at 36 months.

## Depreciable asset disposal clears cost and posts gain or loss
When a car or other depreciable asset is marked Sold with a sale date and proceeds, post a DISP journal that clears 1500 cost and 1590 accumulated depreciation, reclasses sale proceeds off the income account already credited by the bank Asset Sales transaction or non-lease invoice, and posts 4910 gain or 5910 loss. Do not debit 1100 or 1130 on that journal — cash and receivables stay on the bank transaction or invoice. Skip monthly depreciation after disposal. Reverse the disposal journal if the asset is no longer Sold, and restore book value to cost minus accumulated depreciation. Non-depreciable property sales do not post this journal.

## Reconcile Match invoice(s) supports multi-allocation splits
Credits can apply to N invoices via matches.*.allocations (sum must equal the statement credit; each amount ≤ remaining; same lease pool or else same customer name + entity). One invoice_payment TX for the full credit (Dr 1100 / Cr 1130); N allocation rows. Single invoice_id without allocations still means 100% of the credit to that bill. Leftover credit with incomplete selection stays unmatched — no unallocated credit liability. Suggest multi only for unique waterfill (name→one pool, depletes entire credit, no two invoices share the same remaining within 1¢); Accept still required. Keep this in InvoicePaymentService + InvoicePaymentAllocator; Record payment multi-apply is out of scope for now.
