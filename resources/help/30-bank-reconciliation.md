---
title: Importing and reconciling bank statements
category: Banking
summary: Upload a statement and match or create a transaction for each line.
keywords: csv, xlsx, excel, import, upload, reconcile, match, unmatch, statement
routes: bank-accounts.transactions.*, bank-accounts.unmatched-lines.*, bank-accounts.import.*
tabs: business-entities.show#tab_bank_accounts
link: bank-accounts.overview
link_label: Open Bank overview
---

## Import a statement

1. Open **Accounting → Bank accounts** and select the **Transactions** icon on the account's row. For an account with no statement yet, you can also select **Import statement** on **Bank overview**.
2. Under **Reconcile statement**, choose the **Booking entity** if asked, then choose your file. CSV, TXT and Excel (.xlsx) files work. Re-save older .xls files first.
3. Select **Upload & preview**.
4. Check that Date, Description and Amount (or Debit and Credit) are mapped to the right columns. To fix one, click the file column and then the target field.
5. Select **Confirm import**.

Importing the same file again does not duplicate lines that are already there.

## Reconcile the lines

Each imported line waits under **Unmatched lines**. Nothing reaches your books until you accept it. To come back later, select **Reconcile** on **Bank overview**. That opens the unmatched lines, ready to accept. Choose the **Booking entity** if asked.

1. Review the suggestion on each line. If it is right, select **OK** to accept that line.
2. If the suggestion is wrong, select **Change ▾**. Use **Find & match** to search by invoice number, tenant, description, or amount, then pick **Match existing** or **Match invoice(s)**. Other close suggestions appear as chips under the line.
3. Simple lines that only need an account appear under **Cash coding**. Sort the list, apply one account to the ticked rows, pick the account if needed, then select **OK**. Rent receipts stay on **Match invoice(s)**.
4. To accept several lines at once, tick them. **Select suggestions** ticks every line that has one. Then select **Accept selected**.
5. Filter unmatched lines by date, amount, or money in/out. Add a note or tick **Discuss with accountant** on the statement line before you accept it.

Reconcile remembers the last coding for a description, and can suggest a saved [bank rule](help:bank-rules). Those suggestions still wait for **OK** or **Accept selected**. After you record an Internal transfer, the matching line on the other account is suggested; it still waits for **OK**.

## Match or create?

| Option | When to use it |
| --- | --- |
| **Match existing** | The transaction is already recorded, for example a draft or unpaid bill entered on the dashboard. Matching a draft or unpaid bill marks it Paid. |
| **Match invoice(s)** | The money received pays one or more open invoices. |
| **Or create as type** | Nothing is recorded yet and a standard type fits, such as Internal Transfer. |
| **Or create from chart account** | Nothing is recorded yet and you want to pick the ledger account. The type it will create is shown underneath. |
| **Cash coding** | A simple line that only needs an account. Prefills come from a bank rule or last coding. |

An empty **Match existing** list is normal when nothing has been recorded in advance. Create the transaction instead.

> If a customer is paying an invoice, always use **Match invoice(s)**. Creating new income would count that income twice and leave the invoice unpaid.

## Pay several invoices with one deposit

Tick each invoice under **Match invoice(s)**. The amounts fill in automatically and you can adjust them. The total allocated must equal the deposit, and the invoices must be for the same lease or, when there is no lease, the same customer.

## Fix a mistake

- **Unmatch** keeps the transaction and unlocks its date, amount and account.
- **Remove & Redo** deletes the transaction and puts the statement line back in the unmatched list.
- On a reconciled line, change **Account / GST** and select **Save coding**. Date and amount stay locked to the bank line. Invoice payments keep the invoice GST.

Loan accounts work differently. See [Loans and offset accounts](help:loans-and-offsets).
