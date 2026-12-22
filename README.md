<h1 align="center">Fleetbase QuickBooks Online</h1>

<p align="center">
    QuickBooks Online accounting sync for Fleetbase Ledger: invoices, their customers and their payments.
</p>

<p align="center">
    <a href="https://github.com/fleetbase/quickbooks/blob/main/LICENSE.md"><img src="https://img.shields.io/badge/license-AGPL--3.0--or--later-blue.svg" alt="License: AGPL-3.0-or-later" /></a>
    <a href="https://github.com/fleetbase/quickbooks/actions/workflows/server.yml"><img src="https://github.com/fleetbase/quickbooks/actions/workflows/server.yml/badge.svg" alt="PHP CI" /></a>
    <a href="https://github.com/fleetbase/quickbooks/actions/workflows/ember.yml"><img src="https://github.com/fleetbase/quickbooks/actions/workflows/ember.yml/badge.svg" alt="Ember CI" /></a>
</p>

## Overview

QuickBooks Online is an accounting sync extension for Fleetbase. It adds [QuickBooks Online](https://quickbooks.intuit.com) as a provider to the accounting sync built into Fleetbase Ledger. A company connects its QuickBooks company from Ledger, and from then on each invoice it sends in Fleetbase arrives in QuickBooks with its customer and its payments.

Ledger owns everything that is the same for every accounting system: the connection and its tokens, the queue and its retries, and the mapping, options and log screens. This extension adds the part that talks to QuickBooks, and a few console components. It ships as a Laravel package and an Ember engine, and uses no Intuit SDK: it calls the QuickBooks Online Accounting API directly.

This is version 1. It sends records to QuickBooks and reads nothing back except the lists the mapping screens need.

## Contents

- [What it does](#what-it-does)
- [What is not synced](#what-is-not-synced)
- [Requirements](#requirements)
- [Installation](#installation)
- [Setup on Fleetbase Cloud](#setup-on-fleetbase-cloud)
- [Setup on a self-hosted instance](#setup-on-a-self-hosted-instance)
- [Using it](#using-it)
- [Limits](#limits)
- [What is sent to QuickBooks](#what-is-sent-to-quickbooks)
- [Architecture](#architecture)
- [Configuration](#configuration)
- [Development](#development)
- [Contributing](#contributing)
- [Security](#security)
- [License](#license)

## What it does

| Record | Direction | When |
| --- | --- | --- |
| Customer | Fleetbase to QuickBooks | Before the customer's first invoice. Linked to an existing QuickBooks customer when one matches, otherwise created. Not changed afterwards unless "Update contacts" is on. |
| Invoice | Fleetbase to QuickBooks | When it is sent in Ledger, or when someone clicks Sync. Updated while it has no payment in QuickBooks. Voided in QuickBooks when voided in Ledger. |
| Payment recorded in Ledger | Fleetbase to QuickBooks | When recorded, against the invoice in QuickBooks, deposited to the QuickBooks account mapped to its payment method. |
| Accounts, tax codes, currencies, company details | QuickBooks to Fleetbase, read only | Cached for the mapping screens. Refreshed daily and on demand. |

### Customers

- A customer already linked is left alone. With "Update contacts" on, its name, email, phone and address are sent again when they change, as a sparse update that leaves everything else on the customer as it is.
- A customer not yet linked is looked for among the active customers in QuickBooks, by email address and then by exact display name.
- When several customers share the email address, the one that also has the customer's name is used. When that does not settle it, nothing is guessed: the invoice fails in the log with the names that matched, until the duplicates are merged in QuickBooks.
- QuickBooks keeps display names unique across customers, vendors and employees, inactive ones included. A name that is taken by one of those fails with a message saying so.
- QuickBooks fixes a customer's currency when the customer is created. In a company with multi-currency, a customer created for a foreign-currency invoice is opened in that currency. An invoice in another currency than its customer's is not sent.

### Invoices

- Each Ledger line becomes a line for one product or service (see below), with its description, quantity, price and amount.
- QuickBooks numbers the invoice itself unless **Custom transaction numbers** is on in the QuickBooks company. When it is on, Ledger's invoice number is sent (QuickBooks takes 21 characters). Either way the memo on the invoice names the Ledger invoice.
- An invoice that was edited in QuickBooks after the last sync is not overwritten. It is flagged in the log, where you choose whether Fleetbase's version should replace QuickBooks's.
- An invoice that has a payment or credit applied in QuickBooks, or that falls in a closed period, is not updated. It is marked with the reason.
- Voiding in Ledger voids the invoice in QuickBooks. An invoice with a payment in QuickBooks is left for a person.
- A retry does not create a second invoice. Each write carries a request id QuickBooks recognises, and when QuickBooks reports that the invoice number exists already the extension finds the invoice from the earlier attempt by its memo and links it.
- After every push the totals of the two systems are compared. A difference is flagged in the log for a person to look at.

### The product or service on invoice lines

QuickBooks does not take an income account on an invoice line. A line names a product or service, and that names the account. The extension therefore keeps one service item per connection, named "Fleetbase services" unless you choose another name under Options. It finds the item by name or creates it, and keeps its income account equal to the sales account chosen under Mapping. If you point it at an item you already have, that item's income account is changed to the mapped sales account.

### Tax

How tax is sent depends on the QuickBooks company, which the extension reads from its settings:

| Company | What is sent | Mapping needed |
| --- | --- | --- |
| United States, automated sales tax | Each line is marked taxable or not, and the invoice carries Ledger's tax total, which replaces the amount QuickBooks would calculate. | None |
| United States, manual sales tax | The same, plus the QuickBooks sales tax rate mapped for the invoice's tax percentage. QuickBooks takes one rate per invoice, so an invoice with two different tax percentages is not sent. | One per tax percentage |
| Outside the United States | Each line names the QuickBooks tax code mapped for its tax percentage. Amounts are sent before tax and QuickBooks calculates the tax. | One per tax percentage, including 0% |
| Sales tax not set up | No tax. An invoice that has tax is not sent until sales tax is set up in QuickBooks. | None |

### Payments

- A Ledger payment is sent against its invoice in QuickBooks and deposited to the account mapped to its payment method.
- A payment larger than what is still owed in QuickBooks is skipped with the reason, never forced.
- A payment whose invoice was voided or deleted in QuickBooks is skipped.
- A retry does not create a second payment: the payment's memo names the Ledger payment, and the payments already on the invoice are checked for it first.
- On a Ledger that takes webhooks, with the Intuit app's webhook verifier token set, payments recorded in QuickBooks against a synced invoice are read back into Ledger. Intuit's webhook says which company changed; the payments themselves are read with one change data capture call, and every connection is read once a day besides, in case a webhook was lost. A payment that pays several invoices is recorded on each; one that also applies a credit or journal entry is left for a person. A payment voided or deleted in QuickBooks, or edited so that it no longer pays an invoice, is flagged in the sync log, and Ledger is not changed by itself. A change to the amount of a payment already recorded is not followed.
- The first pull after the token is set reads back payments recorded in the last 30 days, as Intuit keeps changes no longer. A payment that was also entered by hand in Ledger is then recorded a second time if its invoice still shows a balance in Ledger. Check recent payments before setting the token, or turn **Read payments** off in the connection's options in Ledger for a company that should not read them back.

### Errors

Every failure in the sync log carries what to do about it, and QuickBooks's own words. Missing mappings block the record until the mapping is saved. QuickBooks's call limit pauses the whole connection for a minute. A revoked or expired authorisation marks the connection as needing a reconnect and holds its records until someone reconnects.

## What is not synced

- Payments recorded in QuickBooks, unless Ledger takes webhooks and the verifier token is set (see Payments). Without them an invoice paid in QuickBooks stays unpaid in Fleetbase until the payment is recorded there too.
- Credit memos and refunds. A refund on a synced invoice has to be entered in QuickBooks by hand.
- Bills, expenses and purchase orders.
- Products, classes and locations. Every line uses the one service item described above.
- Invoice PDFs and other attachments.
- Changes made to invoices or customers in QuickBooks.
- Invoices in currencies with three decimal places (for example BHD or KWD). QuickBooks keeps two.
- More than one QuickBooks company per Fleetbase company.
- QuickBooks Desktop. This extension is for QuickBooks Online only.

## Requirements

- Fleetbase `0.9.7` or newer, with Ledger `0.1.2` or newer (the release that includes accounting sync)
- PHP `^8.2`, `fleetbase/core-api` `^2.0`
- A QuickBooks Online company, and a user who is an admin of it
- On a self-hosted instance: an API address Intuit can redirect a browser to over `https`, and an app in the Intuit developer portal
- The Ledger scheduler and queue running, as for any Fleetbase instance

## Installation

Install the extension from the Fleetbase extensions registry in the console, or add both packages to a Fleetbase installation:

```bash
composer require fleetbase/quickbooks-api
```

```bash
pnpm install @fleetbase/quickbooks-engine
```

The extension has no migrations and no scheduled commands of its own. Ledger stores the connection, the links, the mappings and the log, and runs the schedule.

## Setup on Fleetbase Cloud

There is nothing to configure. Open Ledger, then Settings, then Accounting sync, and click **Connect to QuickBooks**. Continue with [Using it](#using-it).

## Setup on a self-hosted instance

A self-hosted instance connects through its own Intuit app, which you create once in the [Intuit developer portal](https://developer.intuit.com). Intuit then knows the instance by that app's client ID and secret.

1. Create an app in the Intuit developer portal with the accounting scope (`com.intuit.quickbooks.accounting`). Intuit does not allow "QuickBooks", "QB" or "Intuit" in the app's name.
2. In Fleetbase, open Admin, then QuickBooks Online. Copy the addresses shown there into the app's settings at Intuit: the **Redirect URI** (it looks like `https://<your api host>/ledger/accounting/quickbooks/callback`), and the launch, disconnect and reconnect addresses.
3. Intuit gives an app two pairs of keys. The development pair reaches sandbox companies only; the production pair reaches real companies and is available once Intuit has accepted the app's production questionnaire. Copy the **Client ID** and **Client secret** of the pair you want.
4. Enter both in Fleetbase, choose the matching environment (Sandbox for the development keys), and save. They are stored encrypted. Click **Test**: Intuit is asked whether it accepts them.
5. Optional, on a Ledger that takes webhooks: on the app's Webhooks page at Intuit, enter the **Webhook endpoint URL** shown in Fleetbase, subscribe it to Payment, and copy the **Verifier token** into Fleetbase. Payments recorded in QuickBooks are then read back into Ledger.
6. Open Ledger, then Settings, then Accounting sync, and click **Connect to QuickBooks**.

Instead of step 4 you can set `QUICKBOOKS_CLIENT_ID`, `QUICKBOOKS_CLIENT_SECRET`, `QUICKBOOKS_ENVIRONMENT` and `QUICKBOOKS_WEBHOOK_VERIFIER_TOKEN` in the API's environment. The environment wins, and the screen then shows the fields read only.

Intuit only redirects to `https` addresses, except `http://localhost` with the development keys. If the instance sits behind a proxy and builds the wrong address, set the public one: `OAUTH_REDIRECT_BASE` for every OAuth callback Ledger serves, or `QUICKBOOKS_REDIRECT_URI` for this one only.

## Using it

1. **Connect.** Click Connect to QuickBooks, sign in to Intuit, and choose the company to connect. One connection covers one company.
2. **Map.** On the Mapping tab choose an Income account as the sales account, and a Bank or Other Current Asset account for each payment method you use (with a default). If the company needs it (see [Tax](#tax)), choose a QuickBooks tax code for each tax percentage you charge. Sync does not start until these are saved.
3. **Options.** Choose whether invoices sync when sent or only by hand, a start date so older invoices are left alone, and the name of the product or service used on invoice lines. The tab also says how the connected company numbers invoices and handles tax.
4. **Send an invoice.** It appears in the Log, and on the invoice with its status and a "View in QuickBooks" link.

To send invoices from before the connection, use the backfill on the Accounting sync page. It shows a count first.

Disconnecting stops the sync and revokes the connection at Intuit. Nothing is deleted in QuickBooks. Links, mappings and the log are kept, so reconnecting the same company carries on where it stopped. Use Reset to connect a different company.

## Limits

- **Call limit.** Intuit allows 500 calls a minute for each QuickBooks company. When QuickBooks says the limit is reached, the connection pauses for a minute and carries on by itself.
- **One company per connection.** A Fleetbase company's invoices all go to the QuickBooks company it connected.
- **100 days and five years.** Intuit ends an authorisation that is not used for 100 days; Ledger refreshes tokens daily so this does not happen while the instance is running. Intuit also ends every authorisation five years after it was given, whatever happens in between. The Options tab says so 30 days ahead, and reconnecting starts a new five years.
- **Invoices with a payment or credit in QuickBooks, or in a closed period,** are not updated from Fleetbase.
- **US manual sales tax:** one tax rate per invoice.

## What is sent to QuickBooks

- For a customer: name, email address, phone number, address and the customer's Fleetbase ID (in the customer's notes).
- For an invoice: number (when custom transaction numbers is on), dates, currency, line descriptions, quantities, amounts and tax, and a memo naming the invoice in Fleetbase with a link back to it.
- For a payment: amount, date, a reference and a memo naming the payment in Fleetbase.
- One service item, and changes to its income account.

Nothing else leaves Fleetbase, and nothing is sent anywhere but Intuit. Access and refresh tokens are stored encrypted by Ledger and are never returned by the API.

## Architecture

| Package | Runtime | Description |
| --- | --- | --- |
| `fleetbase/quickbooks-api` | Laravel / PHP | The QuickBooks provider, its registration with Ledger, configuration, and four routes. |
| `@fleetbase/quickbooks-engine` | Ember | The Connect to QuickBooks button, the QuickBooks part of the Options tab, and the admin setup screen. |

`Fleetbase\QuickBooks\Providers\QuickBooksServiceProvider` merges `server/config/quickbooks.php` and registers `Fleetbase\QuickBooks\QuickBooksProvider` under the key `quickbooks` with every `AccountingProviderRegistry` Ledger builds. On a Ledger that takes webhooks (it has `ReceivesWebhooks`) it registers `QuickBooksWebhookProvider` instead, which also reads payments back. On a Ledger without accounting sync it registers nothing and the instance runs as before.

| Class | Does |
| --- | --- |
| `QuickBooksProvider` | Implements Ledger's `AccountingProvider` contract and hands each call to the class below that knows how. Also tells Ledger which mappings a connection needs. |
| `Auth\QuickBooksOAuth`, `Auth\AppCredentials` | The authorisation code flow, token refresh and revocation, and where the app's keys come from (and whether they are sandbox keys). |
| `Client\QuickBooksClient` | Every call to the Accounting API: the token, the company id, the minor version, a request id on writes, and pausing when the call limit is reached. |
| `Push\CustomerPusher`, `Push\InvoicePusher`, `Push\PaymentPusher` | Matching and creating customers; creating, updating and voiding invoices; recording payments. |
| `QuickBooksWebhookProvider`, `Pull\PaymentReader`, `Support\IntuitWebhook` | On a Ledger that takes webhooks: checking Intuit's webhook signature, naming the companies whose payments changed, and reading those payments with change data capture. |
| `Push\ServiceItem` | The one product or service invoice lines name. |
| `Mappers\*` | Ledger records to QuickBooks payloads, including the tax rules above. |
| `Reference\ProfileReader` | The company's country, home currency and the settings that change what an invoice may carry. Kept on the connection for a day. |
| `Reference\ReferenceFetcher` | Accounts, tax codes, currencies and the company, for Ledger's mapping screens. |
| `Support\QuickBooksErrorClassifier` | Turns QuickBooks's errors into what Ledger's queue should do next and what the user should read. |

| Route | Authentication | Purpose |
| --- | --- | --- |
| `GET /quickbooks/int/v1/app` | Instance administrator | The addresses to register at Intuit, and where the app keys come from. Never returns a secret. |
| `POST /quickbooks/int/v1/app/test` | Instance administrator | Asks Intuit whether it accepts the client ID and secret. |
| `GET /quickbooks/int/v1/profile` | Fleetbase session | What the Options tab says about the connected company. |
| `GET /quickbooks/disconnected` | Public | The page Intuit sends a user to after they disconnect the app inside QuickBooks. It changes nothing. |
| `GET /ledger/accounting/quickbooks/callback` (Ledger) | Public, one-time state token | Where Intuit sends the browser back after consent. |
| `POST /ledger/accounting/quickbooks/webhook` (Ledger, when it takes webhooks) | Public, Intuit's signature | Where Intuit says payments changed. |
| `/ledger/int/v1/accounting/*` (Ledger) | Fleetbase session | Everything else: connecting, mapping, options, the log. |

The engine mounts at the extension route `quickbooks` and has no pages of its own. Its `addon/extension.js` registers the provider card with Ledger (`ledger:accounting-sync`, `providers`, `quickbooks`) and the QuickBooks Online screen in the admin area. Ledger's side of the contract is described in Ledger's `docs/accounting-sync.md`.

## Configuration

Server settings in `server/config/quickbooks.php`:

| Key | Environment variable | Default | Purpose |
| --- | --- | --- | --- |
| `quickbooks.client_id` | `QUICKBOOKS_CLIENT_ID` | | The Intuit app's client ID. Wins over what is saved in the console. |
| `quickbooks.client_secret` | `QUICKBOOKS_CLIENT_SECRET` | | The Intuit app's client secret. |
| `quickbooks.environment` | `QUICKBOOKS_ENVIRONMENT` | `production` | `production` or `sandbox`: which of Intuit's two pairs of keys the two above are. |
| `quickbooks.webhook_verifier_token` | `QUICKBOOKS_WEBHOOK_VERIFIER_TOKEN` | | The Intuit app's webhook verifier token. With it, on a Ledger that takes webhooks, payments are read back. Only read when the keys come from the environment. |
| `quickbooks.redirect_uri` | `QUICKBOOKS_REDIRECT_URI` | Built by Ledger | The redirect URI, when the one Ledger builds is not the public one. |
| `quickbooks.minor_version` | `QUICKBOOKS_MINOR_VERSION` | `75` | The minor version of the Accounting API every call asks for. |
| `quickbooks.timeout` | `QUICKBOOKS_TIMEOUT` | `45` | Seconds to wait for QuickBooks. |
| `quickbooks.throttle_wait` | `QUICKBOOKS_THROTTLE_WAIT` | `60` | Seconds a connection pauses after QuickBooks says its call limit is reached. |
| `quickbooks.item_name` | `QUICKBOOKS_ITEM_NAME` | `Fleetbase services` | The product or service on invoice lines, unless a connection names its own under Options. |
| `quickbooks.scopes` | | `com.intuit.quickbooks.accounting` | What the user is asked to allow. |
| `quickbooks.api.routing.prefix` | | `quickbooks` | Prefix of the extension's routes. |

## Development

### Fleetbase workspace linking

When working on QuickBooks inside a full Fleetbase checkout, use Fleetbase's package linker from the repository root:

```bash
flb-package-linker enable quickbooks --install
```

See the [Fleetbase development setup guide](https://www.fleetbase.io/docs/platform/quickstart/development-setup) for Docker mounts, the local Ember dev server and unlinking.

### Package-level development

```bash
composer install
pnpm install
```

Frontend checks:

```bash
pnpm lint
pnpm test:ember
pnpm build
```

Backend checks:

```bash
composer test:lint
composer test:types
composer test:unit
composer audit
```

Coverage needs Xdebug or PCOV:

```bash
XDEBUG_MODE=coverage composer coverage:baseline
```

The PHP tests need PHP 8.4 when they borrow a Ledger checkout's dependencies (set `LEDGER_PATH` to it). They never call QuickBooks: every request goes to a faked HTTP client that fails the test on a call it did not expect. They run against Ledger's real models and migrations on an in-memory SQLite database, without `laravel/framework`; `scripts/pest-bootstrap.php` provides the container, config, cache and router the extension uses. To run them against a Ledger checkout instead of the installed package, set `LEDGER_PATH` to it.

## Contributing

Contributions are welcome. Please read the [contributing guide](CONTRIBUTING.md) before opening a pull request.

## Security

Please do not report security issues in public GitHub issues. Contact Fleetbase at [hello@fleetbase.io](mailto:hello@fleetbase.io) with details so the team can coordinate a responsible fix.

## License

Fleetbase QuickBooks Online is open-source software licensed under the [AGPL-3.0-or-later](LICENSE.md).

QuickBooks and Intuit are trademarks of Intuit Inc. This extension is not made or endorsed by Intuit.
