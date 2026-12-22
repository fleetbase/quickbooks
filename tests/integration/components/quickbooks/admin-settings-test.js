import { module, test } from 'qunit';
import { setupRenderingTest } from 'dummy/tests/helpers';
import { render, click, fillIn, findAll, settled } from '@ember/test-helpers';
import { hbs } from 'ember-cli-htmlbars';
import Service from '@ember/service';

const REDIRECT_URI = 'https://api.example.test/ledger/accounting/quickbooks/callback';
const LAUNCH_URL = 'https://api.example.test/quickbooks/launch';
const DISCONNECT_URL = 'https://api.example.test/quickbooks/disconnect';
const RECONNECT_URL = 'https://api.example.test/quickbooks/reconnect';
const MASK = '••••••••';
const CREDENTIALS_PATH = 'accounting/providers/quickbooks/app-credentials';

module('Integration | Component | quickbooks/admin-settings', function (hooks) {
    setupRenderingTest(hooks);

    hooks.beforeEach(function () {
        const calls = (this.calls = { requests: [], success: [], error: [], serverError: [] });
        const answers = (this.answers = {
            app: {
                redirect_uri: REDIRECT_URI,
                redirect_uri_allowed: true,
                launch_url: LAUNCH_URL,
                disconnect_url: DISCONNECT_URL,
                reconnect_url: RECONNECT_URL,
                configured: false,
                source: 'none',
                environment: 'production',
            },
            credentials: { fields: [], values: {}, source: 'none' },
            test: { ok: true, message: 'Intuit accepted the client ID and secret.' },
        });

        const answer = (method, path, data, options) => {
            calls.requests.push({ method, path, data, namespace: options.namespace });

            const value = path === 'app' ? answers.app : path === 'app/test' ? answers.test : answers.credentials;

            return value instanceof Error ? Promise.reject(value) : Promise.resolve(value);
        };

        this.owner.register(
            'service:fetch',
            class extends Service {
                get(path, query, options) {
                    return answer('GET', path, query, options);
                }
                put(path, data, options) {
                    return answer('PUT', path, data, options);
                }
                post(path, data, options) {
                    return answer('POST', path, data, options);
                }
            }
        );
        this.owner.register(
            'service:notifications',
            class extends Service {
                success(message) {
                    calls.success.push(message);
                }
                error(message) {
                    calls.error.push(message);
                }
                serverError(error) {
                    calls.serverError.push(error);
                }
            }
        );

        this.t = (key, options) => this.owner.lookup('service:intl').t(key, options);

        // The window's settings bar: what this page reports to it, and its Save.
        this.draft = () => this.owner.lookup('service:settings-draft').sources[0];
        this.saveFromBar = async () => {
            await this.draft().save();
            await settled();
        };
        this.chooseEnvironment = (value) => click(`[data-test-quickbooks-environment] [role="radio"]:nth-child(${value === 'sandbox' ? 2 : 1})`);
    });

    test('it loads the addresses from QuickBooks and the keys from Ledger', async function (assert) {
        await render(hbs`<Quickbooks::AdminSettings />`);

        assert.deepEqual(this.calls.requests, [
            { method: 'GET', path: 'app', data: {}, namespace: 'quickbooks/int/v1' },
            { method: 'GET', path: CREDENTIALS_PATH, data: {}, namespace: 'ledger/int/v1' },
        ]);
        assert.deepEqual(
            findAll('[data-test-quickbooks-url]').map((row) => [
                row.getAttribute('data-test-quickbooks-url'),
                row.querySelector('[data-settings-label]').textContent.trim(),
                row.querySelector('code').textContent.trim(),
            ]),
            [
                ['redirect-uri', 'Redirect URI', REDIRECT_URI],
                ['launch-url', 'Launch URL', LAUNCH_URL],
                ['disconnect-url', 'Disconnect URL', DISCONNECT_URL],
                ['reconnect-url', 'Connect/Reconnect URL', RECONNECT_URL],
            ]
        );
        assert.dom('[data-test-quickbooks-redirect-refused]').doesNotExist();
        assert.dom('[data-test-quickbooks-client-id]').hasValue('');
        assert.dom('[data-test-quickbooks-client-secret]').hasValue('');
        assert.dom('[data-test-quickbooks-client-id]').hasAttribute('placeholder', this.t('quickbooks.admin.client-id-placeholder'));
        assert.dom('[data-test-quickbooks-client-secret]').hasAttribute('placeholder', this.t('quickbooks.admin.client-secret-placeholder'));
        assert.dom('[data-test-quickbooks-environment] [aria-checked="true"]').hasText('Production');
        assert.deepEqual(
            findAll('[data-test-quickbooks-environment] [role="radio"]').map((option) => option.textContent.trim()),
            ['Production', 'Sandbox']
        );
        assert.deepEqual(this.draft().fields, [], 'nothing changed yet');
    });

    test('before anything is saved the environment is the one the server would use', async function (assert) {
        this.answers.app = { ...this.answers.app, environment: 'sandbox' };

        await render(hbs`<Quickbooks::AdminSettings />`);

        assert.dom('[data-test-quickbooks-environment] [aria-checked="true"]').hasText('Sandbox');
    });

    test('a stored secret is shown as its mask and never as a value', async function (assert) {
        this.answers.app = { ...this.answers.app, configured: true, source: 'saved', environment: 'sandbox' };
        this.answers.credentials = { fields: [], values: { client_id: 'saved-id', client_secret: MASK, environment: 'sandbox' }, source: 'saved' };

        await render(hbs`<Quickbooks::AdminSettings />`);

        assert.dom('[data-test-quickbooks-client-id]').hasValue('saved-id');
        assert.dom('[data-test-quickbooks-client-secret]').hasValue('');
        assert.dom('[data-test-quickbooks-client-secret]').hasAttribute('placeholder', MASK);
        assert.dom('[data-test-quickbooks-environment] [aria-checked="true"]').hasText('Sandbox');
    });

    test('the settings bar saves the values to Ledger, and the app is read again', async function (assert) {
        await render(hbs`<Quickbooks::AdminSettings />`);

        await fillIn('[data-test-quickbooks-client-id]', '  new-id ');
        await fillIn('[data-test-quickbooks-client-secret]', 'new-secret');
        await this.chooseEnvironment('sandbox');

        assert.deepEqual(this.draft().fields, ['Client ID', 'Client secret', 'Environment'], 'the bar names what changed');
        assert.dom('[data-test-quickbooks-test-unsaved]').exists('Test uses the saved keys, and says so');

        this.answers.app = { ...this.answers.app, configured: true, source: 'saved', environment: 'sandbox' };
        this.answers.credentials = { fields: [], values: { client_id: 'new-id', client_secret: MASK, environment: 'sandbox' }, source: 'saved' };
        await this.saveFromBar();

        assert.deepEqual(this.calls.requests.slice(2), [
            { method: 'PUT', path: CREDENTIALS_PATH, data: { values: { client_id: 'new-id', client_secret: 'new-secret', environment: 'sandbox' } }, namespace: 'ledger/int/v1' },
            { method: 'GET', path: 'app', data: {}, namespace: 'quickbooks/int/v1' },
        ]);
        assert.deepEqual(this.calls.success, [this.t('quickbooks.admin.saved')]);
        assert.dom('[data-test-quickbooks-client-id]').hasValue('new-id');
        assert.dom('[data-test-quickbooks-client-secret]').hasValue('', 'the secret typed is not kept on screen');
        assert.dom('[data-test-quickbooks-environment] [aria-checked="true"]').hasText('Sandbox');
        assert.deepEqual(this.draft().fields, [], 'nothing left to save');
    });

    test('the settings bar discards back to what was loaded', async function (assert) {
        this.answers.credentials = { fields: [], values: { client_id: 'saved-id', client_secret: MASK, environment: 'production' }, source: 'saved' };

        await render(hbs`<Quickbooks::AdminSettings />`);
        await fillIn('[data-test-quickbooks-client-id]', 'other-id');
        await fillIn('[data-test-quickbooks-client-secret]', 'other-secret');
        await this.chooseEnvironment('sandbox');

        this.draft().discard();
        await settled();

        assert.dom('[data-test-quickbooks-client-id]').hasValue('saved-id');
        assert.dom('[data-test-quickbooks-client-secret]').hasValue('');
        assert.dom('[data-test-quickbooks-environment] [aria-checked="true"]').hasText('Production');
        assert.deepEqual(this.draft().fields, []);
        assert.strictEqual(this.calls.requests.length, 2, 'nothing is sent');
    });

    test('a refused save is reported and nothing is lost', async function (assert) {
        await render(hbs`<Quickbooks::AdminSettings />`);
        await fillIn('[data-test-quickbooks-client-id]', 'new-id');
        await this.chooseEnvironment('sandbox');

        this.answers.credentials = new Error('Not allowed.');
        await this.saveFromBar();

        assert.strictEqual(this.calls.serverError.length, 1);
        assert.deepEqual(this.calls.success, []);
        assert.dom('[data-test-quickbooks-client-id]').hasValue('new-id');
        assert.dom('[data-test-quickbooks-environment] [aria-checked="true"]').hasText('Sandbox');
        assert.deepEqual(this.draft().fields, ['Client ID', 'Environment'], 'the changes stay in the bar');
    });

    test('the test button shows what Intuit made of the saved keys', async function (assert) {
        this.answers.app = { ...this.answers.app, configured: true, source: 'saved' };

        await render(hbs`<Quickbooks::AdminSettings />`);
        await click('[data-test-quickbooks-test]');

        assert.deepEqual(this.calls.requests.at(-1), { method: 'POST', path: 'app/test', data: {}, namespace: 'quickbooks/int/v1' });
        assert.dom('[data-test-quickbooks-test-result]').hasText('Intuit accepted the client ID and secret.');
        assert.dom('[data-test-quickbooks-test-result]').hasClass('is-success');

        this.answers.test = { ok: false, message: 'Intuit does not recognise this client ID and secret.' };
        await click('[data-test-quickbooks-test]');

        assert.dom('[data-test-quickbooks-test-result]').hasText('Intuit does not recognise this client ID and secret.');
        assert.dom('[data-test-quickbooks-test-result]').hasClass('is-danger');

        this.answers.test = new Error('Network down.');
        await click('[data-test-quickbooks-test]');

        assert.dom('[data-test-quickbooks-test-result]').hasText('Network down.');
    });

    test('there is nothing to test before keys exist', async function (assert) {
        await render(hbs`<Quickbooks::AdminSettings />`);

        assert.dom('[data-test-quickbooks-test]').isDisabled();
    });

    test('keys from the environment make the fields read-only but keep the addresses and the test', async function (assert) {
        this.answers.app = { ...this.answers.app, configured: true, source: 'env', environment: 'sandbox' };
        // Keys saved here earlier are not the ones in use, so they are not shown.
        this.answers.credentials = { fields: [], values: { client_id: 'saved-id', client_secret: MASK, environment: 'production' }, source: 'env' };

        await render(hbs`<Quickbooks::AdminSettings />`);

        assert.dom('[data-test-quickbooks-from-environment]').exists();
        assert.dom('[data-test-quickbooks-client-id]').isDisabled();
        assert.dom('[data-test-quickbooks-client-id]').hasValue('');
        assert.dom('[data-test-quickbooks-client-secret]').isDisabled();
        assert.dom('[data-test-quickbooks-client-secret]').hasAttribute('placeholder', this.t('quickbooks.admin.set-in-environment'));
        assert.dom('[data-test-quickbooks-environment] [role="radio"]').isDisabled();
        assert.dom('[data-test-quickbooks-environment] [aria-checked="true"]').hasText('Sandbox', 'the environment in use');
        assert.deepEqual(this.draft().fields, [], 'nothing to save');
        assert.dom('[data-test-quickbooks-url]').exists({ count: 4 });
        assert.dom('[data-test-quickbooks-test]').isNotDisabled();
    });

    test('a redirect URI Intuit would refuse carries a warning', async function (assert) {
        this.answers.app = { ...this.answers.app, redirect_uri: 'http://fleetbase.internal/ledger/accounting/quickbooks/callback', redirect_uri_allowed: false };

        await render(hbs`<Quickbooks::AdminSettings />`);

        assert.dom('[data-test-quickbooks-redirect-refused]').hasText('Intuit only redirects to https addresses (http://localhost is allowed with sandbox keys).');
    });

    test('a failed load says why', async function (assert) {
        const app = this.answers.app;
        this.answers.app = new Error('You are not an administrator.');

        await render(hbs`<Quickbooks::AdminSettings />`);

        assert.dom('[data-test-quickbooks-admin-error] .fb-settings-notice-text').hasText('You are not an administrator.');
        assert.dom('[data-test-quickbooks-url]').doesNotExist();

        this.answers.app = app;
        await click('[data-test-quickbooks-admin-retry]');

        assert.dom('[data-test-quickbooks-admin-error]').doesNotExist('Try again loads the page');
        assert.dom('[data-test-quickbooks-url]').exists({ count: 4 });
    });

    test('each address can be copied', async function (assert) {
        const copied = [];
        const original = Object.getOwnPropertyDescriptor(navigator, 'clipboard');
        Object.defineProperty(navigator, 'clipboard', { configurable: true, value: { writeText: (text) => (copied.push(text), Promise.resolve()) } });

        try {
            await render(hbs`<Quickbooks::AdminSettings />`);
            await click('[data-test-quickbooks-url="redirect-uri"] [data-test-quickbooks-copy]');
            await click('[data-test-quickbooks-url="launch-url"] [data-test-quickbooks-copy]');
            await click('[data-test-quickbooks-url="disconnect-url"] [data-test-quickbooks-copy]');
            await click('[data-test-quickbooks-url="reconnect-url"] [data-test-quickbooks-copy]');

            assert.deepEqual(copied, [REDIRECT_URI, LAUNCH_URL, DISCONNECT_URL, RECONNECT_URL]);
            assert.strictEqual(this.calls.success.length, 4);
            assert.strictEqual(this.calls.success[0], this.t('quickbooks.admin.copied', { label: 'Redirect URI' }));

            Object.defineProperty(navigator, 'clipboard', { configurable: true, value: { writeText: () => Promise.reject(new Error('denied')) } });
            await click('[data-test-quickbooks-url="redirect-uri"] [data-test-quickbooks-copy]');

            assert.deepEqual(this.calls.error, [this.t('quickbooks.admin.copy-failed')]);
        } finally {
            if (original) {
                Object.defineProperty(navigator, 'clipboard', original);
            } else {
                delete navigator.clipboard;
            }
        }
    });
});
