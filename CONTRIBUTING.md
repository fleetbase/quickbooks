# How To Contribute

## Installation

* `git clone https://github.com/fleetbase/quickbooks.git`
* `cd quickbooks`
* `composer install`
* `pnpm install`

## Linting

* `pnpm lint` and `composer test:lint`
* `pnpm lint:fix` and `composer lint`

## Running tests

* `pnpm test:ember` – Runs the Ember tests
* `composer test:unit` – Runs the Pest tests, each test file in its own process as in CI
* `composer test:types` – Runs PHPStan

The Pest tests use Ledger's real models and migrations. They find Ledger in `server_vendor` after
`composer install`. To run them against a Ledger checkout instead (one that has its own
`server_vendor`), point `LEDGER_PATH` at it:

* `LEDGER_PATH=../ledger composer test:unit`

## Running the dummy application

* `pnpm start`
* Visit the dummy application at [http://localhost:4200](http://localhost:4200).

For more information on using ember-cli, visit [https://cli.emberjs.com/release/](https://cli.emberjs.com/release/).
