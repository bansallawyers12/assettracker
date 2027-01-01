---
title: GST report
category: Reports
summary: Prepare BAS figures by quarter or financial year.
keywords: gst, bas, tax, 1a, 1b, g1, worksheet, checklist, clearing
routes: financial-reports.gst
link: financial-reports.gst
link_label: Open GST report
---

The GST report is a worksheet for preparing a BAS. Open it from **Tax → GST**. It does not lodge anything with the ATO. It follows the entity chosen in the top bar. You can still pick several entities on the report.

1. Choose the **Financial year** and select **Update**.
2. Choose **Quarterly** or **Annual** under **Columns**. That changes the layout only.
3. Tick **Include entities not registered for GST** if you want those entities listed. They stay out of the GST totals.
4. Select **Export CSV** to share the figures.

## How the figures are worked out

- Figures are on a cash basis, using the payment date.
- A positive net amount is payable and a negative one is a refund.
- A part payment of an invoice includes a matching share of that invoice's GST.
- Director loans, equity, loan drawdowns, principal, interest, fees and transfers are left out.

Only GST-registered entities count towards the totals. If an entity is missing, check **GST registered** in its company profile.

## Copying the BAS

**G1 Total sales** is the GST-inclusive sales figure. It sits with **GST collected (1A)** and **GST credits (1B)** so those amounts can be copied onto the BAS. **G1 Total sales** is sales plus the GST collected. An entity that is not GST registered keeps its sales without adding GST.

## Pre-lodge checklist

Each entity has a checklist for the quarters on the page, or for the financial year when **Annual** is selected. It lists:

- unmatched statement lines on operating and offset accounts
- draft invoices issued in the period
- draft bills dated in the period
- unpaid bills dated or due in the period

Those items can still change the BAS after the quarter looks finished. **Ready to lodge for this period** means every count is zero. Select a count to open the matching list.

## GST account check

For a GST-registered entity, the worksheet compares **Worksheet 1A − 1B** with the movement on **GST clearing (2100)**.

Invoice GST is posted on the invoice issue date, while this worksheet uses the payment date. BAS payments also move **2100**, and older purchase GST can still sit on **1140**. The check lists those timing items. **After timing items** is the leftover difference. When that difference remains, a journal or payment has usually hit **2100** by mistake. Select the **GST clearing (2100)** amount to open the account transactions for that period.
