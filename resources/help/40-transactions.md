---
title: Recording transactions
category: Accounting
summary: Enter income and expenses, split payments and handle GST.
keywords: expense, income, bill, gst, split, allocation, edit, locked, paid, unpaid, draft
routes: transactions.*, business-entities.transactions.*, business-entities.bank-accounts.transactions.*
tabs: business-entities.show#tab_transactions, business-entities.assets.show#tab_transactions
link: dashboard?open_add_transaction=1
link_label: Add a transaction
---

The transactions list follows the entity chosen in the top bar. Choose **All entities** to see every transaction again.

## Add a transaction

1. Select **Add Transaction** on the dashboard, or **Add transaction** under **Accounting → Transactions**.
2. Choose the **Business Entity**, an optional **Asset** and the **Transaction Date**.
3. Fill in the allocation: **Expense (−)** or **Income (+)**, the amount, a description, the **Chart of Account** and the GST treatment.
4. Attach the invoice or bill if you have it.
5. Under **Payment & Settlement**, choose **Paid**, **Unpaid**, or **Draft**. Draft and Unpaid can take a **Due Date**. Paid needs the payment details, including **Payment Channel** and **Paid By**.
6. Select **Save transaction**.

**Draft** is a bill that is still being checked. It stays on the **Drafts** tab in [Bills & tasks](help:bills-and-tasks). **Unpaid** is an approved bill waiting to be paid. Unpaid transactions appear in **Bills & tasks** and [Aged payables](help:aged-payables). They reach the Profit & Loss and Balance Sheet only once they are marked paid.

## Split one payment

Select **Add allocation line** for each part of the payment. Check that **Net to bank** equals the amount on your statement.

## GST options

| Option | Use when |
| --- | --- |
| No GST | There is no GST. |
| Inclusive | The amount already includes 10% GST. |
| Exclusive | 10% GST should be added on top of the amount. |
| Manual | Only part of the bill has GST. Enter the total GST shown on the bill. |

## Edit a transaction

Open **Accounting → Transactions** and select **Edit**. The list starts on the current financial year, so select **Show all dates** to find older entries.

If the entity has a [ledger lock](help:business-entities), a paid transaction whose payment date is on or before that lock cannot change amount, GST, account, date, or payment details. When there is no payment date, the transaction date is used. Comments can still be saved. Drafts can still be saved.

If the transaction is matched to a bank statement line, its date, amount and bank account are locked. You can still change the chart account, GST, vendor and attachments. GST on a matched line can be **No GST**, **Inclusive**, or **Manual**. To change a locked field, use **Unmatch**.

On the bank account **Transactions** list, a reconciled line can also be recoded in place: change **Account / GST** and select **Save coding**. That keeps the bank match. Invoice payments keep the invoice GST.

## When to use something else

- For money a customer pays against an invoice, use [Record Payment](help:invoices).
- For a deposit or capital paid outside the bank, see [Director funds and payments outside the bank](help:director-funds).
- For cash received when a car or other depreciable asset is sold, record an **Asset Sales** income transaction and link the asset. Then mark the asset Sold. See [Assets, tenants and leases](help:assets-and-leases).
