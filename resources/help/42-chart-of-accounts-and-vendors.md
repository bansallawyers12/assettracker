---
title: Chart of accounts and vendors
category: Accounting
summary: Manage ledger accounts and supplier records.
keywords: coa, ledger, gl, account code, supplier, payee, vendor, you owe, unpaid bills, contacts
routes: chart-of-accounts.*, business-entities.financial-reports.chart-of-accounts, vendors.*
link: chart-of-accounts.index
link_label: Open Chart of accounts
---

## Chart of accounts

**Accounting → Chart of accounts** holds the accounts shared by every entity. Select **Add account** to create one. An account added from the chart under an entity's **Financial Reports** tab belongs to that entity only. Every account code must be unique.

- System accounts, which the app posts to automatically, have a fixed code, type and category. You can still rename them.
- Making an account inactive hides it from pickers and from the Profit & Loss, Balance Sheet and Account transactions reports. The Trial balance still lists an inactive account that has a balance.
- To enter starting balances, use [opening balances](help:journal-entries).
- **Gain on Disposal of Assets** and **Loss on Disposal of Assets** are created when a depreciable asset is first sold. The disposal journal uses those accounts. See [Assets, tenants and leases](help:assets-and-leases).

## Vendors

[Vendors](route:vendors.index) are the suppliers you choose on expenses and bills. Open **Contacts → Vendors**. Editing a vendor updates every transaction linked to it.

**You owe** is the total of that vendor's unpaid approved bills. Drafts are left out. It follows the entity chosen in the top bar.

Select a vendor name to see its unpaid and paid bills. From there, **Aged payables** opens [that report](help:aged-payables) for this vendor only, and **Edit vendor** opens its details.

When a bill is split across several lines, each line counts under that line's vendor. The vendor page shows that vendor's share of the bill, not the whole payment.

If older transactions have a typed vendor name that is not linked, the Vendors page shows **Resolve unlinked vendor names**. **Auto-link and create** handles them in bulk, or you can link each one yourself. That section appears only when unlinked names exist.
