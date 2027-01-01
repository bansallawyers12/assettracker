---
title: Importing and reconciling bank statements
category: Banking
summary: Upload a statement and match or create a transaction for each line.
keywords: csv, xlsx, excel, import, upload, reconcile, match, unmatch, statement, cash coding, pairing, transfer, notes, recode, gst, filters, paperclip, attach, receipt
routes: bank-accounts.transactions.*, bank-accounts.unmatched-lines.*, bank-accounts.import.*
tabs: business-entities.show#tab_bank_accounts
link: bank-accounts.overview
link_label: Open Bank overview
---

## Import a statement

1. Open **Accounting → Bank accounts** and select the **Transactions** icon on the account's row. For an account with no statement yet, you can also select **Import statement** on **Bank overview**.
2. Under **Reconcile statement**, choose the **Booking entity** if asked, then choose your file. CSV, TXT and Excel (.xlsx) files work. Re-save older .xls files first.
3. Select **Upload & preview**.
4. Check that Date, Description and Amount (or Debit and Credit) are mapped to the right columns. Payee, Reference and Balance are optional. To fix one, click the file column and then the target field.
5. Select **Confirm import**.

Importing the same file again does not duplicate lines that are already there.

## Reconcile the lines

Each imported line waits under **Unmatched lines**. Nothing reaches your books until you accept it. To come back later, select **Reconcile** on **Bank overview**. That opens the unmatched lines, ready to accept. Choose the **Booking entity** if asked.

1. Review the suggestion on each line. If it is right, select **OK** to accept that line.
2. If the suggestion is wrong, select **Change ▾**. Use **Find & match** to search by invoice number, tenant, description, or amount, then pick **Match existing** or **Match invoice(s)**. Other close suggestions appear as chips under the line.
3. Simple lines that only need an account appear under **Cash coding**. See the Cash coding section below.
4. To accept several lines at once, tick them. **Select suggestions** ticks every line that has one. Then select **Accept selected**.
5. Use the unmatched filters, add a note, or attach a file with the paperclip, before you accept a line.

Reconcile remembers the last coding for a description, and can suggest a saved [bank rule](help:bank-rules). A transfer rule can suggest **Internal Transfer** on a cash or offset account, or **Loan Repayment** on a loan account. A paired line on the other account still wins. Those suggestions still wait for **OK** or **Accept selected**.

When Payee or Reference was imported, the unmatched line shows **Payee** and **Ref** under the description.

## Find unmatched lines

Above the unmatched list you can search by description, date, amount, payee, or reference. You can also narrow the list with **From**, **To**, **Amount**, and **Money** (**In and out**, **Money in**, or **Money out**). Select **Clear filters** to show every waiting line again.

## Notes on a statement line

Each unmatched line has a **Note** field and a **Discuss with accountant** tick. The note stays on the statement line. When you accept the line, the note is copied onto the transaction, and **Discuss with accountant** flags that transaction.

## Files on a statement line

Each unmatched or cash coding line has a paperclip labelled **Attach files**. Choose the **Booking entity** if asked, then attach up to 10 files. The files stay on the statement line until you accept it. After **OK** or **Accept selected**, they move onto the transaction as a receipt or payment file. You can **Remove** a file from the line before accept. Clearing unmatched lines also removes files that are not used anywhere else. After the line is accepted, attach further files on the transaction.

If a file cannot be stored, it is not left on the line. Attach it again after the storage problem is fixed.

## Cash coding

**Cash coding** is a spreadsheet of simple lines that only need an account. Rent receipts stay on **Match invoice(s)**. Transfers stay on the unmatched match list.

1. Use **Sort** to order the list by **Date**, **Description**, or **Amount**.
2. Tick the lines that share an account.
3. Choose that account under **Bulk account**, then select **Apply to selected**.
4. Change a single row's **Account** if needed. You can also tick **Save as bank rule**. That saves the description and whether the line was money in or money out. It does not save the amount.
5. Select **OK** on a line, or **Accept selected**.

Cash coding does not set GST. After the line is matched, recode GST on the reconciled list. Prefills come from a bank rule or last coding. Nothing posts until you accept.

## Transfer pairing

When money moves between two of your accounts, Reconcile can suggest the missing side after the other side is booked, or when both statement lines are already imported.

- On a cash or offset account the suggestion is **Internal Transfer**, with a reason such as **Paired with Loan repayment**.
- On a loan account the suggestion is **Loan Repayment**, with a reason such as **Paired with Internal transfer**.
- If both statement lines are still unmatched, the reason is **Matching line on … — accept each side separately**. Accept each account on its own.

Pairing only suggests. It does not post the other side. Loan interest and fees are not treated as transfers.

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
- On a reconciled line, use **Account / GST** and select **Save coding**. Date and amount stay locked to the bank line. GST can be **No GST**, **Inclusive**, or **Manual**. Invoice payments keep the invoice GST. Splits, Internal Transfers, and Loan Repayments stay on **Edit** or **Unmatch**.

Loan accounts work differently. See [Loans and offset accounts](help:loans-and-offsets).
