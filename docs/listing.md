QuickBooks Online adds [QuickBooks Online](https://quickbooks.intuit.com) to the accounting sync in Fleetbase Ledger. Connect your QuickBooks company once, and each invoice you send in Fleetbase arrives in QuickBooks with its customer and its payments. No exports, no typing invoices twice.

## What it does

- **Invoices.** When you send an invoice in Ledger it is created in QuickBooks with its lines, tax, dates and currency. Changes are sent while the invoice has no payment in QuickBooks, and a void in Ledger voids it there.
- **Customers.** The customer on the invoice is linked to the matching QuickBooks customer by email or name. If there is none, it is created. If several match, nothing is guessed and the log tells you which ones.
- **Payments.** A payment recorded in Ledger is recorded against the invoice in QuickBooks, deposited to the account you chose for its payment method.
- **Tax that follows your company.** US companies with automated sales tax need no tax mapping: Fleetbase sends its tax total so both systems show the same amount. Companies elsewhere match each tax rate to a QuickBooks tax code once.
- **Your numbering.** QuickBooks numbers the invoices, or uses Fleetbase's numbers when Custom transaction numbers is on in QuickBooks.
- **A log you can act on.** Every failure says what to do about it, with a retry button.

## What it does not do

- It does not read payments recorded in QuickBooks back into Fleetbase. That is planned.
- It does not sync credit memos, refunds, bills or expenses.
- It works with QuickBooks Online, not QuickBooks Desktop.

## What you need

- Fleetbase 0.9.7 or newer, with the Ledger extension, version 0.1.2 or newer
- A QuickBooks Online company, and a user who is an admin of it
- On a self-hosted instance: your own app in the Intuit developer portal (the README has the steps)

## Setting up

1. Open Ledger, then Settings, then Accounting sync, and click Connect to QuickBooks.
2. Sign in to Intuit and choose the company to connect.
3. On the Mapping tab choose an income account for sales and an account for each payment method. Match tax rates to tax codes if your company needs it.
4. Send an invoice, then check it under Accounting sync, Log.

## Good to know

- Every invoice line uses one service item in QuickBooks, named "Fleetbase services" unless you choose another name. Its income account follows the sales account you mapped.
- Intuit allows 500 calls a minute for each QuickBooks company. Sync pauses for a minute if that is reached and carries on by itself.
- Intuit ends every connection five years after it was made. Fleetbase tells you 30 days ahead, and reconnecting takes a minute.
- One QuickBooks company per Fleetbase company.

## Disconnecting

Disconnect from Ledger's Accounting sync page. Sync stops and the connection is revoked at Intuit. Nothing is deleted in QuickBooks. In Fleetbase the links, mappings and log are kept, so reconnecting the same company carries on where it stopped.

QuickBooks and Intuit are trademarks of Intuit Inc. This extension is not made or endorsed by Intuit.
