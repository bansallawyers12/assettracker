---
title: Invoices and payments
category: Invoicing
summary: Create a one-off invoice, post it and record payment.
keywords: invoice, billing, draft, post, unpost, payment, partial, receivable, gst
routes: invoices.*, business-entities.invoices.*
tabs: business-entities.show#tab_invoices
link: invoices.index
link_label: Open Invoices
---

The invoice list follows the entity chosen in the top bar. Choose **All entities** to see every invoice again. The **Amount Due** column is the remaining balance after any payment, with the original total underneath once it differs. Paid and void invoices show 0.00. **Aged receivables** groups those remaining balances by tenant or customer.

## Create an invoice

1. Open **Invoices**, select **New Invoice** and choose the issuing entity.
2. Choose a **Lease / Tenant** to fill in the customer, or type the customer's name.
3. Check the dates. The due date defaults to seven days after the issue date.
4. Choose the **GST Treatment**. Use **Mixed rates — tax per line** when lines are taxed differently.
5. Add each line with a description, price and **Account**.
6. Select **Save Draft** to finish later, or **Save & Post**.

The invoice number is assigned for you. For regular rent, use [Rent invoices](help:rent-invoices).

To invoice a buyer for a car or other depreciable asset, link the asset and use an income account for the sale. After the asset is marked Sold, the disposal journal reclasses those proceeds and posts the gain or loss. The invoice still holds the amount owed. See [Assets, tenants and leases](help:assets-and-leases).

## Draft and posted invoices

Drafts can be edited and stay out of your reports. Posting an invoice records the income and the amount owed, and locks the invoice.

To change a posted invoice, select **Unpost**. This is only available while no payment has been recorded.

## Record a payment

1. Open the posted invoice and go to **Record Payment**.
2. Enter the amount and date. A smaller amount leaves the invoice partly paid.
3. Choose **Paid Via** and select **Record Payment**.

Recording a payment clears the amount owed without counting the income again. You can also match the payment while [reconciling a bank statement](help:bank-reconciliation).

## Send an invoice

Use **Download** for a PDF or **Email Invoice** to send it. **Send Reminder Email** follows up an unpaid invoice when the tenant has an email address.
