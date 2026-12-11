import { module, test } from 'qunit';
import { setupRenderingTest } from 'dummy/tests/helpers';
import { render, fillIn } from '@ember/test-helpers';
import { hbs } from 'ember-cli-htmlbars';
import Service from '@ember/service';

const DAY = 24 * 60 * 60 * 1000;
const PROFILE = {
    connected: true,
    sandbox: false,
    country: 'US',
    home_currency: 'USD',
    tax_mode: null,
    custom_transaction_numbers: true,
    multi_currency: true,
    refresh_token_hard_expires_at: null,
};

module('Integration | Component | quickbooks/options-form', function (hooks) {
    setupRenderingTest(hooks);

    hooks.beforeEach(function () {
        const requests = (this.requests = []);
        const answers = (this.answers = { profile: { ...PROFILE } });

        this.owner.register(
            'service:fetch',
            class extends Service {
                get(path, query, options) {
                    requests.push({ method: 'GET', path, data: query, namespace: options.namespace });

                    return answers.profile instanceof Error ? Promise.reject(answers.profile) : Promise.resolve(answers.profile);
                }
            }
        );

        this.changes = [];
        this.onChange = (key, value) => this.changes.push([key, value]);
        this.options = {};
        this.disabled = false;
        this.t = (key, options) => this.owner.lookup('service:intl').t(key, options);
        this.day = (date) => this.owner.lookup('service:intl').formatDate(date, { year: 'numeric', month: 'long', day: 'numeric' });
    });

    test('an option nobody set is empty and shows the default the server uses', async function (assert) {
        await render(hbs`<Quickbooks::OptionsForm @providerOptions={{this.options}} @onChange={{this.onChange}} />`);

        assert.dom('[data-test-quickbooks-item-name]').hasValue('');
        assert.dom('[data-test-quickbooks-item-name]').hasAttribute('placeholder', 'Fleetbase services');
        assert.deepEqual(this.changes, [], 'showing a default does not change anything');
    });

    test('it shows what was saved', async function (assert) {
        this.options = { item_name: 'Delivery' };

        await render(hbs`<Quickbooks::OptionsForm @providerOptions={{this.options}} @onChange={{this.onChange}} />`);

        assert.dom('[data-test-quickbooks-item-name]').hasValue('Delivery');
    });

    test('it reports each change to Ledger by key and value', async function (assert) {
        await render(hbs`<Quickbooks::OptionsForm @providerOptions={{this.options}} @onChange={{this.onChange}} />`);

        await fillIn('[data-test-quickbooks-item-name]', 'Delivery');
        await fillIn('[data-test-quickbooks-item-name]', '');

        assert.deepEqual(this.changes, [
            ['item_name', 'Delivery'],
            ['item_name', ''],
        ]);
    });

    test('a user who may not manage accounting sync cannot change anything', async function (assert) {
        this.disabled = true;

        await render(hbs`<Quickbooks::OptionsForm @providerOptions={{this.options}} @onChange={{this.onChange}} @disabled={{this.disabled}} />`);

        assert.dom('[data-test-quickbooks-item-name]').isDisabled();
        assert.deepEqual(this.changes, []);
    });

    test('it asks QuickBooks for the company profile, and a company with nothing to say shows no notice', async function (assert) {
        await render(hbs`<Quickbooks::OptionsForm @providerOptions={{this.options}} @onChange={{this.onChange}} />`);

        assert.deepEqual(this.requests, [{ method: 'GET', path: 'profile', data: {}, namespace: 'quickbooks/int/v1' }]);
        assert.dom('[data-test-quickbooks-sandbox]').doesNotExist();
        assert.dom('[data-test-quickbooks-notices]').doesNotExist();
    });

    test('a sandbox company is marked', async function (assert) {
        this.answers.profile = { ...PROFILE, sandbox: true };

        await render(hbs`<Quickbooks::OptionsForm @providerOptions={{this.options}} @onChange={{this.onChange}} />`);

        assert.dom('[data-test-quickbooks-sandbox]').hasText('Sandbox company');
    });

    test('it says what the company settings mean for sync', async function (assert) {
        this.answers.profile = { ...PROFILE, custom_transaction_numbers: false, multi_currency: false, tax_mode: 'no_sales_tax' };

        await render(hbs`<Quickbooks::OptionsForm @providerOptions={{this.options}} @onChange={{this.onChange}} />`);

        assert.dom('[data-test-quickbooks-notice]').exists({ count: 3 });
        assert.dom('[data-test-quickbooks-notice="invoice-numbers"]').hasText(this.t('quickbooks.notices.invoice-numbers'));
        assert.dom('[data-test-quickbooks-notice="multi-currency"]').hasText(this.t('quickbooks.notices.multi-currency-off'));
        assert.dom('[data-test-quickbooks-notice="tax"]').hasText(this.t('quickbooks.notices.tax-off'));
        assert.dom('[data-test-quickbooks-notice="tax"]').hasClass('is-warning', 'invoices with tax are held back');
    });

    test('settings QuickBooks did not report are not guessed at', async function (assert) {
        this.answers.profile = { ...PROFILE, custom_transaction_numbers: null, multi_currency: null, tax_mode: null };

        await render(hbs`<Quickbooks::OptionsForm @providerOptions={{this.options}} @onChange={{this.onChange}} />`);

        assert.dom('[data-test-quickbooks-notice]').doesNotExist();
    });

    for (const [mode, key] of [
        ['automated_sales_tax', 'quickbooks.notices.tax-automated'],
        ['tax_codes', 'quickbooks.notices.tax-codes'],
    ]) {
        test(`it explains the ${mode} tax mode`, async function (assert) {
            this.answers.profile = { ...PROFILE, tax_mode: mode };

            await render(hbs`<Quickbooks::OptionsForm @providerOptions={{this.options}} @onChange={{this.onChange}} />`);

            assert.dom('[data-test-quickbooks-notice]').exists({ count: 1 });
            assert.dom('[data-test-quickbooks-notice="tax"]').hasText(this.t(key));
            assert.dom('[data-test-quickbooks-notice="tax"]').doesNotHaveClass('is-warning');
        });
    }

    test('an authorisation that runs out within 30 days asks for a reconnect', async function (assert) {
        const expires = new Date(Date.now() + 10 * DAY);
        this.answers.profile = { ...PROFILE, refresh_token_hard_expires_at: expires.toISOString() };

        await render(hbs`<Quickbooks::OptionsForm @providerOptions={{this.options}} @onChange={{this.onChange}} />`);

        assert.dom('[data-test-quickbooks-notice="reconnect"]').hasText(this.t('quickbooks.notices.reconnect', { date: this.day(expires) }));
        assert.dom('[data-test-quickbooks-notice="reconnect"]').hasClass('is-warning');
    });

    test('an authorisation that lasts longer, or a date that cannot be read, asks for nothing', async function (assert) {
        this.answers.profile = { ...PROFILE, refresh_token_hard_expires_at: new Date(Date.now() + 45 * DAY).toISOString() };

        await render(hbs`<Quickbooks::OptionsForm @providerOptions={{this.options}} @onChange={{this.onChange}} />`);

        assert.dom('[data-test-quickbooks-notice="reconnect"]').doesNotExist();

        this.answers.profile = { ...PROFILE, refresh_token_hard_expires_at: 'soon' };

        await render(hbs`<Quickbooks::OptionsForm @providerOptions={{this.options}} @onChange={{this.onChange}} />`);

        assert.dom('[data-test-quickbooks-notice="reconnect"]').doesNotExist();
    });

    test('a company that is not connected shows no notice', async function (assert) {
        this.answers.profile = { ...PROFILE, connected: false, sandbox: true, custom_transaction_numbers: false, multi_currency: false, tax_mode: 'no_sales_tax' };

        await render(hbs`<Quickbooks::OptionsForm @providerOptions={{this.options}} @onChange={{this.onChange}} />`);

        assert.dom('[data-test-quickbooks-sandbox]').doesNotExist();
        assert.dom('[data-test-quickbooks-notices]').doesNotExist();
        assert.dom('[data-test-quickbooks-item-name]').exists('the option is still offered');
    });

    test('a profile that cannot be loaded shows no notice and no error', async function (assert) {
        this.answers.profile = new Error('Network down.');

        await render(hbs`<Quickbooks::OptionsForm @providerOptions={{this.options}} @onChange={{this.onChange}} />`);

        assert.dom('[data-test-quickbooks-sandbox]').doesNotExist();
        assert.dom('[data-test-quickbooks-notices]').doesNotExist();
        assert.dom('[data-test-quickbooks-item-name]').exists('the option is still offered');
    });
});
