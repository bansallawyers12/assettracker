---
title: Rent invoices
category: Invoicing
summary: Generate rent invoices from leases and automate sending them.
keywords: rent, rental, lease, tenant, workflow, automatic, commission, management fee, reminder
routes: business-entities.rent-invoices.*
tabs: business-entities.assets.show#tab_leases, business-entities.assets.show#tab_invoices, business-entities.assets.show#tab_tenants
link: invoices.create
link_label: Start from New Invoice
---

Rent invoices take their amount and GST from the lease. Each lease gets one invoice per calendar month.

## Open Rent Invoices

If you are already on the entity's invoice list, select **Rent Invoices**. Otherwise:

1. Open **Invoices** and select **New Invoice**.
2. Choose the entity that owns the property.
3. Select **Rent Invoices** at the top of the form.

## Create invoices yourself

- **One month, one lease:** select **Preview** or **Generate** beside the lease. You can also use **Create Rent Invoice** on the property's **Invoices** tab.
- **Several months or properties:** select **Generate All Invoices**, choose the months, select **Preview**, then **Create Drafts**. Months that already have an invoice are skipped.

These invoices start as drafts. Open each one and select **Post to Ledger**.

## Management commission

On **Generate All Invoices**, enter **Management Commission %** and **Agent Name** to record the agent's fee. The fee becomes a separate unpaid bill, including GST, and the tenant's invoice stays at the full rent. That bill appears on [Aged payables](help:aged-payables) until it is paid.

## Automate monthly rent

Select **Edit** beside a lease on the Rent Invoices page, or use **Rent invoice workflow** on the lease form.

1. Tick **Active**.
2. Tick **Auto-post** if invoices should be approved without review. Leave it off to check each draft yourself.
3. Set the **Issue day**, **Due day** and **Send day**.
4. Save.

Every morning at 7:00am Melbourne time, the app creates that month's invoice once the issue day arrives and emails it on the send day. This works for monthly leases only.

## Automatic emails

- Invoices from a workflow are emailed on their send day.
- Other lease invoices are emailed once, two days before the due date, at 8:00am Melbourne time.
- If a morning is missed, sending is retried up to the due date.

## Why an invoice was not emailed

- It is still a draft. Post it, or turn on **Auto-post**.
- The tenant has no email address.
- It has already been emailed or fully paid.
- The due date has passed. Use **Email Invoice** or **Send Reminder Email** on the invoice.
