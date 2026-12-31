---
title: Bank rules
category: Banking
summary: Save coding that Reconcile can suggest when a statement description matches.
keywords: bank rules, last coding, cash coding, reconcile, chart account
routes: bank-accounts.rules.*
link: bank-accounts.rules.index
link_label: Open Bank rules
---

## What a bank rule does

A bank rule looks at the statement description. If the description contains the match text, Reconcile suggests the chart account or type saved on the rule. Nothing posts until you select **OK** or **Accept selected**.

Rules belong to one business entity. You can limit a rule to one bank account, or leave the account blank so it applies to every account for that entity.

## Add a rule

1. Open **Bank rules** from Reconcile, or go to [Bank rules](route:bank-accounts.rules.index).
2. Choose the **Business entity**.
3. Enter a **Name** and the **Description contains** text, for example `SOUTH EAST WATER`.
4. Choose a **Chart account**, such as 5100 Water Service Expenses, or a transaction type.
5. Optionally choose one bank account.
6. Select **Save rule**.

On a cash coding line you can also tick **Save as bank rule** before you accept it.

## Last coding

When you create a transaction from a statement line, Reconcile remembers that coding for the same description on that account. The next matching line is suggested from **Last coding** if no bank rule applies.

Invoice matches and matches to an existing transaction still win over a rule or last coding.

## Order of suggestions

1. Match an existing transaction
2. Match an invoice
3. A saved bank rule
4. Last coding
5. Built-in keywords

Loan and offset accounts still keep their own guards. See [Loans and offset accounts](help:loans-and-offsets).
