---
title: Bank rules
category: Banking
summary: Save coding or a transfer that Reconcile can suggest when a statement line matches.
keywords: bank rules, last coding, cash coding, reconcile, chart account, transfer, amount, payee, reference, rule order
routes: bank-accounts.rules.*
link: bank-accounts.rules.index
link_label: Open Bank rules
---

## What a bank rule does

A bank rule looks at a statement line. If the line matches the rule's conditions, Reconcile suggests the chart account, type, or transfer saved on the rule. Nothing posts until you select **OK** or **Accept selected**.

Rules belong to one business entity. You can limit a rule to one bank account, or leave the account blank so it applies to every account for that entity.

The first matching rule in the list wins. Put a specific rule above a broad one.

## Add a spend or receive rule

1. Open **Bank rules** from Reconcile, or go to [Bank rules](route:bank-accounts.rules.index).
2. Choose the **Business entity**.
3. Enter a **Name**.
4. Leave **Rule type** as **Spend or receive**.
5. Enter at least one of **Description contains**, **Payee contains**, or **Reference contains**. For example, `SOUTH EAST WATER`.
6. Choose **Match all conditions** or **Match any condition**.
7. Optionally set **Money** to **Money out** or **Money in**, and set **Amount equals**, or **Amount from** and **Amount to**.
8. Choose a **Chart account**, such as 5100 Water Service Expenses, or a transaction type.
9. Optionally choose one bank account.
10. Select **Save rule**.

Use **Amount equals** `12.00` with **Money out** when a bank fee is always $12.00. That stops the rule matching a $1,200.00 payment with similar text.

**Payee contains** and **Reference contains** work only when those columns were mapped on import. See [Importing and reconciling bank statements](help:bank-reconciliation).

On a cash coding line you can also tick **Save as bank rule** before you accept it. That saves the description and whether the line was money in or money out. It does not save the amount, because bills can change from month to month.

## Add a transfer rule

Use a transfer rule for a regular movement, such as offset to loan or rent account to offset.

1. Set **Rule type** to **Transfer**.
2. Enter the match conditions, the same way as a spend or receive rule.
3. Choose the **Other bank account**.
4. Optionally limit the rule to one bank account.
5. Select **Save rule**.

On a cash or offset account, Reconcile suggests **Internal Transfer** to that other account. On a loan account, it suggests **Loan Repayment**. A paired line on the other account still wins over the rule. Accept each side separately. See [Loans and offset accounts](help:loans-and-offsets).

## Change the order

Use **Up** and **Down** on the rules list. Reconcile tries rules from the top. The first active rule that matches the line is the one it suggests.

Select **Edit** to change a rule, or **Delete** to remove it.

## Last coding

When you create a transaction from a statement line, Reconcile remembers that coding for the same description on that account. The next matching line is suggested from **Last coding** if no bank rule applies.

Invoice matches and matches to an existing transaction still win over a rule or last coding.

## Order of suggestions

1. Match an existing transaction
2. Match an invoice
3. A paired transfer on the other account
4. Loan or offset account suggestions
5. A saved bank rule
6. Last coding
7. Built-in keywords

Loan and offset accounts still keep their own guards. See [Loans and offset accounts](help:loans-and-offsets).
