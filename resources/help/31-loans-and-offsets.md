---
title: Loans and offset accounts
category: Banking
summary: Which account to use for interest, fees, repayments and redraws.
keywords: mortgage, loan, offset, interest, repayment, redraw, internal transfer, 4000, pairing
routes: bank-accounts.transactions.*, bank-accounts.unmatched-lines.*
---

## Set up

1. Add the bank accounts under **Accounting → Bank accounts**. New accounts start as **General**.
2. Open **Edit account** and set **Purpose** to **Loan**, and set the other account to **Offset** if you have one. Choose the **Business Entity**. You can also open the entity's **Bank Accounts** tab, select **Add Account**, then **Link existing**, and set **Purpose on this entity**.
3. Open the property and, under **Linked Accounts** on the **Details** tab, select **Manage links** and choose both accounts.

## Where each item goes

| What happened | Account | Type |
| --- | --- | --- |
| Interest charged | Loan | Loan Interest |
| Loan fee charged | Loan | Loan Fees |
| Repayment shown on the loan statement | Loan | Loan Repayment |
| Money sent from your offset or general account to the loan | Offset or general | Internal Transfer |
| Money redrawn from the loan into your offset | Offset | Internal Transfer |
| Purchase cost added to the loan | Loan | Asset Purchase |
| Director pays into the loan directly | Loan | Director Loan In |
| Director redraws from the loan | Loan | Director Loan Out |

An offset account holds cash, so loan interest, fees and repayments cannot be recorded on it.

## Repayments need both sides

A **Loan Repayment** on the loan account is a record of the statement line only. It does not change your reports. The loan balance goes down when you record the matching **Internal Transfer** on the offset or general account that paid it.

If the loan account warns that repayments are missing their cash side, import the paying account's statement and record those payments as Internal Transfer. After one side is accepted, Reconcile suggests the matching line on the other account:

- On the offset or general account: **Create · Internal Transfer**, often with **Paired with Loan repayment**.
- On the loan account: **Create · Loan Repayment**, often with **Paired with Internal transfer**.

Select **OK** on that suggestion. Nothing posts until you accept it, and accepting one side does not create the other. Loan interest and fees are not paired with a cash transfer of the same amount.

A [transfer bank rule](help:bank-rules) can also suggest the regular offset-to-loan movement when no paired line is waiting. On the offset or general account that suggestion is **Internal Transfer**. On the loan account it is **Loan Repayment**. Pairing still wins when the other side is already imported or booked.

## Importing a loan statement

On a loan account the import is called **Update loan activity**, and waiting lines are counted as **to apply**. **Apply** on **Bank overview** opens those waiting lines. The steps are the same as for [other statements](help:bank-reconciliation), with these differences:

- **Match invoice(s)** is not available.
- **Cash coding** is not shown. Waiting lines stay on the loan activity list.
- Anything you create from a chart account is charged to the loan (account 4000) and does not touch Bank/Cash.
- You can still filter waiting lines, add a **Note**, or tick **Discuss with accountant**.

Interest and fees charged to a loan appear as expenses and increase the loan balance, even though no cash left your bank.
