import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';

const QUICKBOOKS_NAMESPACE = 'quickbooks/int/v1';
const DAY = 24 * 60 * 60 * 1000;

/** The product or service the server uses on invoice lines when none was named. */
export const DEFAULT_ITEM_NAME = 'Fleetbase services';

/** How long before the authorisation runs out the user is told to reconnect. */
export const RECONNECT_NOTICE_DAYS = 30;

const TAX_NOTICES = {
    automated_sales_tax: { key: 'quickbooks.notices.tax-automated', warning: false },
    no_sales_tax: { key: 'quickbooks.notices.tax-off', warning: true },
    tax_codes: { key: 'quickbooks.notices.tax-codes', warning: false },
};

/**
 * QuickBooks's own options, drawn under Ledger's on the Options tab and saved by that tab's button.
 *
 * Nothing is kept here: each change is reported to Ledger with `@onChange(key, value)`, and
 * what is shown is read back from `@providerOptions`. An option nobody set yet is left empty
 * and shows the server's default as its placeholder.
 *
 * Under the option come notices about the connected company. They are read from this
 * extension's own API and only say what the company's settings mean for sync; nothing in
 * them can be changed here. A company that is not connected, or a request that fails,
 * shows none.
 */
export default class QuickBooksOptionsFormComponent extends Component {
    @service fetch;
    @service intl;

    @tracked profile = null;

    defaultItemName = DEFAULT_ITEM_NAME;

    constructor() {
        super(...arguments);
        this.loadProfile.perform();
    }

    get itemName() {
        const value = this.args.providerOptions?.item_name;

        return typeof value === 'string' ? value : '';
    }

    /** The company's profile, once it is known to be connected. */
    get company() {
        return this.profile?.connected === true ? this.profile : null;
    }

    get isSandbox() {
        return this.company?.sandbox === true;
    }

    /** The day the authorisation runs out, when that is near and still ahead. */
    get reconnectBefore() {
        const value = this.company?.refresh_token_hard_expires_at;

        if (!value) {
            return null;
        }

        const expires = new Date(value);
        const remaining = expires.getTime() - Date.now();

        if (Number.isNaN(remaining) || remaining <= 0 || remaining > RECONNECT_NOTICE_DAYS * DAY) {
            return null;
        }

        return this.intl.formatDate(expires, { year: 'numeric', month: 'long', day: 'numeric' });
    }

    get notices() {
        const company = this.company;

        if (!company) {
            return [];
        }

        const notices = [];
        const tax = TAX_NOTICES[company.tax_mode];
        const reconnectBefore = this.reconnectBefore;

        if (reconnectBefore) {
            notices.push({ id: 'reconnect', warning: true, text: this.intl.t('quickbooks.notices.reconnect', { date: reconnectBefore }) });
        }

        if (company.custom_transaction_numbers === false) {
            notices.push({ id: 'invoice-numbers', warning: false, text: this.intl.t('quickbooks.notices.invoice-numbers') });
        }

        if (tax) {
            notices.push({ id: 'tax', warning: tax.warning, text: this.intl.t(tax.key) });
        }

        if (company.multi_currency === false) {
            notices.push({ id: 'multi-currency', warning: false, text: this.intl.t('quickbooks.notices.multi-currency-off') });
        }

        return notices;
    }

    @task *loadProfile() {
        try {
            this.profile = yield this.fetch.get('profile', {}, { namespace: QUICKBOOKS_NAMESPACE });
        } catch (error) {
            // The notices are a help, not a need: without them the option still works.
            this.profile = null;
        }
    }

    change(key, value) {
        if (this.args.disabled || typeof this.args.onChange !== 'function') {
            return;
        }

        this.args.onChange(key, value);
    }

    @action setItemName(event) {
        this.change('item_name', event.target.value);
    }
}
