---
title: Assets, tenants and leases
category: Entities
summary: Add properties and cars, then set up tenants and leases.
keywords: property, house, car, vehicle, tenant, lease, rent, move to trust, sold, disposal, depreciation
routes: assets.index, business-entities.assets.*
tabs: business-entities.show#tab_assets
link: assets.index
link_label: Open Assets
---

## Add an asset

Open the owning entity, go to the **Assets** tab and select **Add Asset**. **Entities → Assets** lists every asset, or only the assets for the entity chosen in the top bar.

After **Add Asset** saves, you return to the entity **Assets** tab.

The tabs on an asset depend on its type. Cars have Registration, Insurance and Service History. Properties have Tenants, Leases, Financials and Invoices.

Cars start as depreciable assets. Tick **Depreciable asset** for other assets that should be written down, and enter **Useful Life (years)** so monthly depreciation can post.

To find a tenant without opening each property, use [Tenants](help:tenants).

## Set up a tenancy

1. Open the property and select **Add Tenant**. Include an email address so invoices and reminders can be sent.
2. Select **Add Lease** and choose the tenant.
3. Enter the **Rental Amount**, **Payment Frequency** and dates.
4. Check **GST on rent**. It starts off for residential leases and on for warehouses, offices, shops and suites.

The lease **End Date** is the planned end of the term. A lease past that date still appears when you create a one-off invoice.

To bill the tenant, see [Rent invoices](help:rent-invoices).

## Link bank accounts

On the property's **Details** tab, use **Manage links** under **Linked Accounts** to choose the loan account, the offset account and the account rent is paid into. See [Loans and offset accounts](help:loans-and-offsets).

## Move an asset to a trust

**Move to trust** appears on assets held by a company when an open trust is available. It reassigns the asset and its history to correct a record. It does not record a sale, and bank links that are not valid for the trust are removed.

## Sell a car or other depreciable asset

1. Record the sale proceeds on a bank **Asset Sales** transaction, or on an invoice that is not a lease rent invoice. That receipt keeps the cash or the amount owed.
2. Edit the asset, set **Status** to **Sold**, and enter the **Sale Date** and **Sale Proceeds** excluding GST. Both sale fields are required.
3. Select **Update Asset**.

Saving posts a disposal journal. It clears the purchase price from **Property & Assets (Capital)** and clears accumulated depreciation, then posts **Gain on Disposal of Assets** or **Loss on Disposal of Assets**. The journal does not move Bank/Cash or Accounts Receivable. Those stay on the bank transaction or invoice.

On [Journal report](help:journal-report), filter **Source** to **Disposals** to see the journal. The reference starts with **DISP-**.

If you record the receipt after marking the asset Sold, save the bank transaction or post the invoice and the disposal journal updates. Changing the asset back from Sold reverses the disposal journal and restores the book value. Closing the entity does not sell its assets.
