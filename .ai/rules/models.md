---
paths:
  - app/Models/Transaction.php
  - app/Models/BankAccount.php
---

# Models

## Purchase GST cutover flag is set on create only
`expense_gst_on_clearing` is not fillable. `TransactionObserver::creating` sets it true for a new row unless the caller already set it. Posting reads `postsExpenseGstToClearing()`: true debits 2100, false debits 1140. The only backfill is `PurchaseGstJournalMover`, and it marks only transactions whose purchase-GST line was on 1140.

## Director loan pickers are in vs out only
New-entry pickers show only director_loan_in and director_loan_out. director_loan_repayment stays in allTypes / posting / related-party lists as a hidden alias (same GL as out). Statement keywords for repayments map to director_loan_out. Edit screens keep the old type under the Current group.

## Income tax on a loan ledger
`income_tax_payment` and `income_tax_refund` are allowed on a loan-purpose account so a 0510 chart selection can post against 4000. Do not add them to loan activity pickers.

## Loan ledger pickers include director loan in/out
Loan-purpose accounts use loanActivityTypeSelectGroups(): Loan Interest / Fees / Repayment, Asset Purchase, plus Director Loan In and Out. The statement Change panel also offers the full chart via ChartOfAccount::activeForStatementCreate(true), excluding 1100 and 4000. Validate explicit type creates with Transaction::isAllowedOnBankAccount() (loanLedgerAllowedTypes, plus the existing type on edit). Chart-account creates may resolve to other types and still post against 4000. Asset Purchase on a loan ledger posts Dr 1500 / Cr 4000 (property value, funded by the loan). Director money received on the loan account is director_loan_in (posts 4000↔2500, never 1100). Create/edit type pickers must pass the bank account into transaction-type-select.

## Offset cash pickers exclude loan economics
Offset-purpose accounts use typeSelectGroupsForBankAccount() without the Loan group. isAllowedOnBankAccount() rejects loan_interest / loan_fees / loan_repayments on offset (legacy type kept on edit). LoanOffsetTransactionGuard still enforces the same rule when the account is linked as offset on an entity.

## Person-held bank accounts follow linked entity permissions
`BankAccount::isAccessibleBy` / `isEditableBy` grant access for `holder_type=person` when any linked `Person::businessEntities` passes the view/update callback (firm-shared portfolio). Owner `user_id` still wins. Do not 403 person workspace bank edit solely because `user_id` differs from the current user.
