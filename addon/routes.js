import buildRoutes from 'ember-engines/routes';

// QuickBooks Online has no pages of its own. Everything it shows is drawn inside Ledger's
// Accounting sync page and the console's admin area, from addon/extension.js.
export default buildRoutes(function () {});
