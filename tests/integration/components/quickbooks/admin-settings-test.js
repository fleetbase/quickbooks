import { module, test } from 'qunit';
import { setupRenderingTest } from 'dummy/tests/helpers';
import { render, click, fillIn, select, findAll } from '@ember/test-helpers';
import { hbs } from 'ember-cli-htmlbars';
import Service from '@ember/service';

const REDIRECT_URI = 'https://api.example.test/ledger/accounting/quickbooks/callback';
const LAUNCH_URL = 'https://api.example.test/quickbooks/launch';
const DISCONNECT_URL = 'https://api.example.test/quickbooks/disconnect';
const RECONNECT_URL = 'https://api.example.test/quickbooks/reconnect';
const WEBHOOK_URL = 'https://api.example.test/ledger/accounting/quickbooks/webhook';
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
                row.querySelector('dt').textContent.trim(),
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
        assert.dom('[data-test-quickbooks-environment]').hasValue('production');
        assert.deepEqual(
            findAll('[data-test-quickbooks-environment] option').map((option) => [option.value, option.textContent.trim()]),
            [
                ['production', 'Production'],
                ['sandbox', 'Sandbox'],
            ]
        );
    });

    test('before anything is saved the environment is the one the server would use', async function (assert) {
        this.answers.app = { ...this.answers.app, environment: 'sandbox' };

        await render(hbs`<Quickbooks::AdminSettings />`);

        assert.dom('[data-test-quickbooks-environment]').hasValue('sandbox');
    });

    test('a stored secret is shown as its mask and never as a value', async function (assert) {
        this.answers.app = { ...this.answers.app, configured: true, source: 'saved', environment: 'sandbox' };
        this.answers.credentials = { fields: [], values: { client_id: 'saved-id', client_secret: MASK, environment: 'sandbox' }, source: 'saved' };

        await render(hbs`<Quickbooks::AdminSettings />`);

        assert.dom('[data-test-quickbooks-client-id]').hasValue('saved-id');
        assert.dom('[data-test-quickbooks-client-secret]').hasValue('');
        assert.dom('[data-test-quickbooks-client-secret]').hasAttribute('placeholder', MASK);
        assert.dom('[data-test-quickbooks-environment]').hasValue('sandbox');
    });

    test('saving sends the values to Ledger and reads the app again', async function (assert) {
        await render(hbs`<Quickbooks::AdminSettings />`);

        await fillIn('[data-test-quickbooks-client-id]', '  new-id ');
        await fillIn('[data-test-quickbooks-client-secret]', 'new-secret');
        await select('[data-test-quickbooks-environment]', 'sandbox');

        this.answers.app = { ...this.answers.app, configured: true, source: 'saved', environment: 'sandbox' };
        this.answers.credentials = { fields: [], values: { client_id: 'new-id', client_secret: MASK, environment: 'sandbox' }, source: 'saved' };
        await click('[data-test-quickbooks-save]');

        assert.deepEqual(this.calls.requests.slice(2), [
            { method: 'PUT', path: CREDENTIALS_PATH, data: { values: { client_id: 'new-id', client_secret: 'new-secret', environment: 'sandbox' } }, namespace: 'ledger/int/v1' },
            { method: 'GET', path: 'app', data: {}, namespace: 'quickbooks/int/v1' },
        ]);
        assert.deepEqual(this.calls.success, [this.t('quickbooks.admin.saved')]);
        assert.dom('[data-test-quickbooks-client-id]').hasValue('new-id');
        assert.dom('[data-test-quickbooks-client-secret]').hasValue('', 'the secret typed is not kept on screen');
        assert.dom('[data-test-quickbooks-environment]').hasValue('sandbox');
    });

    test('a refused save is reported and nothing is lost', async function (assert) {
        await render(hbs`<Quickbooks::AdminSettings />`);
        await fillIn('[data-test-quickbooks-client-id]', 'new-id');
        await select('[data-test-quickbooks-environment]', 'sandbox');

        this.answers.credentials = new Error('Not allowed.');
        await click('[data-test-quickbooks-save]');

        assert.strictEqual(this.calls.serverError.length, 1);
        assert.deepEqual(this.calls.success, []);
        assert.dom('[data-test-quickbooks-client-id]').hasValue('new-id');
        assert.dom('[data-test-quickbooks-environment]').hasValue('sandbox');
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
        assert.dom('[data-test-quickbooks-test-result]').hasClass('is-error');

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
        assert.dom('[data-test-quickbooks-environment]').isDisabled();
        assert.dom('[data-test-quickbooks-environment]').hasValue('sandbox', 'the environment in use');
        assert.dom('[data-test-quickbooks-save]').doesNotExist('nothing to save');
        assert.dom('[data-test-quickbooks-url]').exists({ count: 4 });
        assert.dom('[data-test-quickbooks-test]').isNotDisabled();
    });

    test('on a Ledger that takes webhooks, the webhook address is listed and its verifier token can be saved', async function (assert) {
        this.answers.app = { ...this.answers.app, webhooks: true, webhook_url: WEBHOOK_URL, webhook_ready: false };

        await render(hbs`<Quickbooks::AdminSettings />`);

        assert.deepEqual(
            findAll('[data-test-quickbooks-url]')
                .map((row) => [row.getAttribute('data-test-quickbooks-url'), row.querySelector('dt').textContent.trim(), row.querySelector('code').textContent.trim()])
                .at(-1),
            ['webhook-url', 'Webhook endpoint URL', WEBHOOK_URL]
        );
        assert.dom('[data-test-quickbooks-webhook-token]').hasValue('');
        assert.dom('[data-test-quickbooks-webhook-token]').hasAttribute('placeholder', this.t('quickbooks.admin.webhook-token-placeholder'));

        await fillIn('[data-test-quickbooks-client-id]', 'new-id');
        await fillIn('[data-test-quickbooks-webhook-token]', ' new-token ');
        this.answers.credentials = { fields: [], values: { client_id: 'new-id', client_secret: MASK, environment: 'production', webhook_verifier_token: MASK }, source: 'saved' };
        await click('[data-test-quickbooks-save]');

        assert.deepEqual(this.calls.requests[2].data, { values: { client_id: 'new-id', client_secret: '', environment: 'production', webhook_verifier_token: 'new-token' } });
        assert.dom('[data-test-quickbooks-webhook-token]').hasValue('', 'the token typed is not kept on screen');
        assert.dom('[data-test-quickbooks-webhook-token]').hasAttribute('placeholder', MASK);
    });

    test('the verifier token can be entered even when the webhook address is not known', async function (assert) {
        this.answers.app = { ...this.answers.app, webhooks: true, webhook_url: null };

        await render(hbs`<Quickbooks::AdminSettings />`);

        assert.dom('[data-test-quickbooks-webhook-token]').exists();
        assert.dom('[data-test-quickbooks-url="webhook-url"]').doesNotExist();
    });

    test('without webhooks in Ledger there is no verifier token to enter', async function (assert) {
        await render(hbs`<Quickbooks::AdminSettings />`);

        assert.dom('[data-test-quickbooks-webhook-token]').doesNotExist();
        assert.dom('[data-test-quickbooks-url="webhook-url"]').doesNotExist();
    });

    test('with keys from the environment, the verifier token comes from there too', async function (assert) {
        this.answers.app = { ...this.answers.app, configured: true, source: 'env', webhooks: true, webhook_url: WEBHOOK_URL };

        await render(hbs`<Quickbooks::AdminSettings />`);

        assert.dom('[data-test-quickbooks-webhook-token]').isDisabled();
        assert.dom('[data-test-quickbooks-webhook-token]').hasAttribute('placeholder', this.t('quickbooks.admin.set-in-environment'));
    });

    test('a redirect URI Intuit would refuse carries a warning', async function (assert) {
        this.answers.app = { ...this.answers.app, redirect_uri: 'http://fleetbase.internal/ledger/accounting/quickbooks/callback', redirect_uri_allowed: false };

        await render(hbs`<Quickbooks::AdminSettings />`);

        assert.dom('[data-test-quickbooks-redirect-refused]').hasText('Intuit only redirects to https addresses (http://localhost is allowed with sandbox keys).');
    });

    test('a failed load says why', async function (assert) {
        this.answers.app = new Error('You are not an administrator.');

        await render(hbs`<Quickbooks::AdminSettings />`);

        assert.dom('[data-test-quickbooks-admin-error]').hasText('You are not an administrator.');
        assert.dom('[data-test-quickbooks-url]').doesNotExist();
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
