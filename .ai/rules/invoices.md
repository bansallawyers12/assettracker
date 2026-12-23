---
paths:
  - 'resources/views/invoices/**'
---

# Invoices

## Invoice create/edit UI is simplified
Manual invoice form shows: issue/due dates, lease picker, customer, GST mode (10% inclusive / 10% exclusive / mixed rates / none), line description + unit price + account (full chart), totals. Hidden defaults: AUD currency, auto invoice number, auto reference from lease, qty=1. Mixed rates keep line prices as cash totals and add a Tax rate (GST 10% On Income, GST 10% On Expense, or GST Free) plus a calculated Tax amount on each line. Changing the account suggests the matching GST option until the user picks a rate. The summary and invoice page show that GST as two rows that always add back to the stored gst_amount. Tenant print and reminder show a single GST total when GST is charged. Do not post those rows to different GST accounts, and do not bring back a single invoice TOTAL GST field, or Currency, a free-form GST %, Asset picker, tenant pick dropdown, Notes, Qty, or Line total columns. Backend still accepts exclusive GST and other fields via POST.

## Lease picker shows past-expiry leases
Lease / tenant options include leases with past end_date. end_date is expiry/term, not closed. Do not re-add an end_date filter or "Include ended leases" toggle on this form.

## Invoice form qty fold and exclusive preserve
When simplifying invoice lines to qty=1, fold existing quantity into unit_price on edit so totals do not shrink. Preserve exclusive gst_basis on existing drafts (create UI still defaults inclusive). Always sync asset_id from selected lease_id. Keep static value= fallbacks on hidden fields for no-JS submit.

## Lease change must not wipe exclusive GST
Lease picker must not set gstBasisWhenApplicable=inclusive on change — that wiped exclusive drafts. Lease only toggles GST applicable yes/no; basis stays inclusive (create default) or exclusive (preserved draft).

## Invoice form account column uses full chart
Line item account column label is Account (not Income account). Options come from all active chart accounts.

## Record Payment supports director funds
Invoice show Record Payment offers Paid via: Bank account or Director funds (loan 2500, no bank). Director funds clears AR against 2500 (no statement match). Bank path unchanged. Do not hide the form when the entity has no operating bank — default to director funds instead.

## Tenant invoice print is a payment document
Print/PDF hides chart accounts, workflow status, GST income/expense split, phone numbers, the footer date, and the GST column when no GST is charged. Title is Tax invoice only when GST is charged; lease invoices without GST are Rental invoice. Show $, rental period, property address, and Pay To. Seller name on print, PDF, and payment emails is `{Trustee} as trustee for {Trust}` when the issuing entity is a trust with a corporate trustee. Tenant GST column shows `10%` (or GST Free / 0%), not bookkeeping labels such as GST 10% On Income. Inclusive invoices label Price and Amount as `(incl. GST)`; exclusive invoices label Price as `(excl. GST)` and Amount as `(incl. GST)`. Pay To uses the property rent-collection account, then a unique rent-receiving or general account on the entity, then the same lookup on a single corporate trustee when the trust has no payable account. Lease invoices cannot include negative lines or landlord fees (management, letting, advertising). New residential leases default GST off; commercial Warehouse/Office/Shop/Suite default GST on.

## Invoice index filters collapse behind a Filters button
Portfolio and entity invoice lists keep filters hidden by default. Toggle with a Filters control that shows the lucide-filter icon plus the word Filters (badge when active). Expand automatically when any filter query is present. When open, keep Status / Asset / Unpaid Invoices / Apply on one compact horizontal row (wrap on narrow screens). Do not restore a always-visible filter card above the table.
