---
title: Financial reports
category: Reports
summary: Run reports and understand why a figure looks the way it does.
keywords: profit, loss, p&l, balance sheet, trial balance, cash flow, journal report, aged receivables, aged payables, consolidated, export, csv, pdf, by month
routes: financial-reports.*, business-entities.financial-reports.*, business-entities.tracking-categories.*
tabs: business-entities.show#tab_financial_reports
link: financial-reports.index
link_label: Open Reports
---

## Run a report

1. Open **Reports**, then choose a report such as **Profit & loss**, **Aged payables** or **All reports**. Reports follow the entity chosen in the top bar.
2. Under **Entity scope**, keep all entities or pick specific ones. A report with several entities keeps that selection. The header stays on **All entities** or the one entity you chose.
3. Open a report, set the dates and select **Update**.

Most reports offer **Export CSV** or **Print / PDF**. **Compare → Prior year** puts the same period last year alongside. On the Profit & Loss, **Columns → By month** shows each month in the date range plus a total. Month columns are available for ranges of up to 12 months. On the Balance sheet, **Compare** can be **Prior month** or **Prior year**. Prior month uses the same day in the previous month.

## What feeds the reports

Reports add up posted ledger entries from paid transactions, posted invoices, manual journals, depreciation and asset disposals.

- **Draft and unpaid bills are left out** until they are marked paid.
- **Invoices count when posted**, even before the customer pays. Draft invoices are left out.
- Income and expenses on the Profit & Loss exclude GST.

## Why is something missing?

1. Check the date range and entity scope.
2. Check whether the transaction is still a draft or unpaid in [Bills & tasks](route:bills-tasks.index).
3. Check whether the invoice is still a draft.
4. Check whether the statement line is still waiting to be [reconciled](help:bank-reconciliation).

## Aged receivables

**Aged receivables** shows who still owes you. Each row is a tenant, or the customer name when the invoice has no lease. Amounts are remaining balances after any partial payment, split into Current, 1–30, 31–60, 61–90, and Older by due date. Open a customer to see the invoices behind the total.

## Aged payables

**Aged payables** shows who you still owe. Each row is a vendor. Amounts are unpaid approved bills, split into Current, 1–30, 31–60, 61–90, and Older by due date. Drafts are left out. A bill split across several lines is counted under each line's vendor, using that vendor's share. Open a vendor to see the bills behind the total.

## See what makes up a figure

Select an amount or account line to open the transactions behind it. **Account transactions** shows the same detail for any accounts you choose. [Journal report](help:journal-report) lists every posted journal for a period, including invoices, payments, paid bills, depreciation, asset disposals, and manual journals.

## Reporting on several entities

A combined report simply adds the entities together. Loans between your entities are not removed, so totals can look larger than expected. Use **Entity summary** to compare entities side by side.

## Trial balance

**Trial balance** lists every account’s debit and credit at a date. Use it to check the ledger before BAS or year end. Profit & Loss and the Balance sheet do not replace it.

Income and expenses are for the current financial year. Earlier years appear as **Prior years' earnings**. Select an account to open the transactions behind it.

## Balance sheet notes

- The lines under **Bank / Cash** are a guide to which account holds the money. The parent row is the official total.
- **Unallocated / reconciliation difference** holds manual journals and cash that cannot be tied to one bank account. This is expected.
- For **Director / Entity Loan (2500)**, rely on the Balance sheet figure if Account transactions differs.

## Cash flow notes

Cash flow is built from movements in each account category, so it will not match a bank statement exactly. Interest added to a loan can appear even though no cash moved, and transfers between two cash accounts do not appear.

Invoice income on cash flow is counted only when it is received. That includes **Rental Income** and **Reimbursement of Expenses**. A paid bank receipt counts on the payment date. An invoice payment counts on the payment date, including a partial payment. Approving an invoice does not put that unpaid income on cash flow. The Profit & Loss still includes unpaid invoices.

**GST Clearing**, **PAYG Payable**, and **Income Tax Payable** appear under operating activities, including BAS, PAYG, and income tax payments.
