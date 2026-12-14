# v0.1.0

The first release of QuickBooks Online accounting sync for Fleetbase Ledger.

## What is in it

- **QuickBooks Online joins Ledger's accounting sync.** Connect a QuickBooks company from Ledger, then Settings, then Accounting sync. Each invoice sent in Fleetbase arrives in QuickBooks with its customer, and payments recorded in Ledger are recorded against it there.
- **Customers are matched, not duplicated.** By email, then by exact name, and created only when there is no match.
- **Tax follows the company.** US automated sales tax, US manual sales tax, tax codes outside the US, and companies without sales tax are each handled as QuickBooks expects.
- **Invoice numbers.** QuickBooks numbers the invoices, or takes Fleetbase's numbers when Custom transaction numbers is on.
- **Self-hosted instances** enter the keys of their own Intuit app under Admin, QuickBooks Online, with a sandbox setting for testing.

## Not in this release

- Payments recorded in QuickBooks are not read back into Fleetbase.
- Credit memos, refunds, bills and expenses are not synced.

## Requirements

- Fleetbase 0.9.7 or newer, with Ledger 0.1.2 or newer.
- A QuickBooks Online company. QuickBooks Desktop is not supported.
