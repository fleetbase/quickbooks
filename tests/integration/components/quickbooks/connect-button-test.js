import { module, test } from 'qunit';
import { setupRenderingTest } from 'dummy/tests/helpers';
import { render, click } from '@ember/test-helpers';
import { hbs } from 'ember-cli-htmlbars';

module('Integration | Component | quickbooks/connect-button', function (hooks) {
    setupRenderingTest(hooks);

    hooks.beforeEach(function () {
        this.clicks = 0;
        this.onConnect = () => this.clicks++;
        this.t = (key) => this.owner.lookup('service:intl').t(key);
    });

    test('it asks Ledger to connect when clicked', async function (assert) {
        await render(hbs`<Quickbooks::ConnectButton @connection={{null}} @onConnect={{this.onConnect}} />`);

        assert.dom('[data-test-quickbooks-connect]').hasText('Connect to QuickBooks');
        assert.dom('[data-test-quickbooks-connect]').isNotDisabled();
        assert.dom('[data-test-quickbooks-connect]').hasAttribute('aria-busy', 'false');

        await click('[data-test-quickbooks-connect]');

        assert.strictEqual(this.clicks, 1);
    });

    test('it offers to reconnect a connection that lost its authorisation', async function (assert) {
        this.connection = { status: 'needs_reconnect' };

        await render(hbs`<Quickbooks::ConnectButton @connection={{this.connection}} @onConnect={{this.onConnect}} />`);

        assert.dom('[data-test-quickbooks-connect]').hasText(this.t('quickbooks.connect.reconnect'));
    });

    test('it cannot be clicked while disabled or while Ledger is working', async function (assert) {
        this.disabled = true;
        this.isLoading = false;

        await render(hbs`<Quickbooks::ConnectButton @onConnect={{this.onConnect}} @disabled={{this.disabled}} @isLoading={{this.isLoading}} />`);

        assert.dom('[data-test-quickbooks-connect]').isDisabled();

        this.setProperties({ disabled: false, isLoading: true });
        await render(hbs`<Quickbooks::ConnectButton @onConnect={{this.onConnect}} @disabled={{this.disabled}} @isLoading={{this.isLoading}} />`);

        assert.dom('[data-test-quickbooks-connect]').isDisabled();
        assert.dom('[data-test-quickbooks-connect]').hasAttribute('aria-busy', 'true');
        assert.strictEqual(this.clicks, 0);
    });

    test('it does nothing without something to call', async function (assert) {
        await render(hbs`<Quickbooks::ConnectButton />`);
        await click('[data-test-quickbooks-connect]');

        assert.dom('[data-test-quickbooks-connect]').exists();
    });
});
