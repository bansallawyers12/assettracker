---
title: New updates
category: New updates
summary: Recent changes to how the app works, newest first.
keywords: new, updates, what's new, changelog, disposal, sold, gst, ledger lock, journal files, paperclip, used on
routes: help.index
link: help.index
link_label: Open Help
---

Recent changes are listed here, newest first. Open the linked guide for the full steps.

## 1 January 2027

### Cash flow income and PAYG

**Cash flow** now counts every invoice income account, including **Rental Income** and **Reimbursement of Expenses**, only when the money is received. An unpaid invoice stays on the Profit & Loss and Aged receivables until it is paid. **PAYG Payable** appears under operating activities with **GST Clearing** and **Income Tax Payable**. New unpaid and draft bills still need a **Due Date**. Older bills without a due date can be updated by hand.

### Cash flow, bill due dates, and the dashboard

**Cash flow** now shows **Rental Income** only when rent is received, including invoice payments. An unpaid rent invoice stays on the Profit & Loss and Aged receivables until it is paid. **GST Clearing** and **Income Tax Payable** appear under operating activities. Unpaid and draft bills need a **Due Date**. The dashboard no longer repeats bank **Needs attention** chips; each bank card still shows statement and reconcile status.

### Files on journals, reconcile, and Documents

You can attach up to 10 files to a manual journal under **Files**, then add or remove them later with **Save files**. They stay on that journal after **Reverse** or **Void**. The journal list shows a **Files** count. On **Reconcile**, use the paperclip **Attach files** on an unmatched or cash coding line to attach a receipt before you accept it. After accept, the file moves onto the transaction. On **Documents**, a stored file shows **Used on** links to the invoice, bill, receipt, journal, or unmatched bank line that uses it. If a file cannot be stored, the journal still posts and the statement line stays without that file.

### Sell a car or other depreciable asset

Marking a car, or another asset with **Depreciable asset** ticked, as **Sold** now posts a disposal journal. Enter **Sale Date** and **Sale Proceeds**. The journal clears the purchase price and accumulated depreciation, then posts **Gain on Disposal of Assets** or **Loss on Disposal of Assets**. Cash stays on the bank **Asset Sales** transaction or invoice.

On [Journal report](help:journal-report), set **Source** to **Disposals**. The reference starts with **DISP-**. Changing the asset back from Sold reverses that journal and restores the book value. Full steps are in [Assets, tenants and leases](help:assets-and-leases).

### Add an asset

After **Add Asset** saves on the full page, you return to that entity's **Assets** tab.

### Close an entity

**Close entity** records the date and reason, sets the entity to Inactive and hides it from active lists. It does not mark assets as Sold and does not post a disposal journal. See [Business entities](help:business-entities).

### Reports and GST

- [Journal report](help:journal-report) lists posted journals, including asset disposals, and can filter by source.
- On the Profit & Loss, **Columns → By month** shows each month in the date range. On the Balance sheet, **Compare** can be **Prior month**. See [Financial reports](help:financial-reports).
- [GST report](help:gst-report) shows **G1 Total sales** and a pre-lodge checklist for unmatched lines, drafts and unpaid bills.
- After a BAS or year is lodged, set **Ledger lock** on the entity. Changes on or before that date are blocked. See [Business entities](help:business-entities).

## 31 December 2026

- [Bills & tasks](help:bills-and-tasks) has a **Drafts** tab. Draft bills stay out of reports until they are approved.
- [Aged payables](help:aged-payables) shows unpaid approved bills by vendor. [Aged receivables](help:aged-receivables) shows who still owes you.
- **Contacts** in the top bar holds Persons, Tenants and Vendors. Open a vendor to see its bills.
- Bank reconciliation can filter unmatched lines, save coding, and apply [bank rules](help:bank-rules), including transfer rules. See [Importing and reconciling bank statements](help:bank-reconciliation).
