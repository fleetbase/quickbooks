import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';

const QUICKBOOKS_NAMESPACE = 'quickbooks/int/v1';
const LEDGER_NAMESPACE = 'ledger/int/v1';
const CREDENTIALS_PATH = 'accounting/providers/quickbooks/app-credentials';

export const ENVIRONMENT_PRODUCTION = 'production';
export const ENVIRONMENT_SANDBOX = 'sandbox';

/** The addresses an Intuit app is given, in the order the developer portal asks for them. */
const URLS = [
    { id: 'redirect-uri', key: 'redirect_uri', labelKey: 'quickbooks.admin.redirect-uri' },
    { id: 'launch-url', key: 'launch_url', labelKey: 'quickbooks.admin.launch-url' },
    { id: 'disconnect-url', key: 'disconnect_url', labelKey: 'quickbooks.admin.disconnect-url' },
    { id: 'reconnect-url', key: 'reconnect_url', labelKey: 'quickbooks.admin.reconnect-url' },
    // Only on a Ledger that takes webhooks.
    { id: 'webhook-url', key: 'webhook_url', labelKey: 'quickbooks.admin.webhook-url' },
];

function environmentOf(value) {
    return value === ENVIRONMENT_SANDBOX ? ENVIRONMENT_SANDBOX : ENVIRONMENT_PRODUCTION;
}

/**
 * Where a self-hosted instance's administrator sets up the Intuit app the instance connects with.
 *
 * Ledger keeps the keys (encrypted) and serves the secret masked, for every accounting provider
 * alike. This extension's own API adds what is particular to QuickBooks: the addresses to paste
 * into the Intuit app, and a test that asks Intuit whether it accepts the keys.
 *
 * When the server's environment provides the keys, the fields are shown but cannot be changed:
 * what is typed here would not be used.
 */
export default class QuickBooksAdminSettingsComponent extends Component {
    @service fetch;
    @service notifications;
    @service intl;

    @tracked app = null;
    @tracked clientId = '';
    @tracked clientSecret = '';
    /** The secret as Ledger shows it once one is stored: a mask, never the value. */
    @tracked secretMask = '';
    @tracked environment = ENVIRONMENT_PRODUCTION;
    @tracked webhookToken = '';
    /** The webhook verifier token as Ledger shows it once one is stored: a mask, never the value. */
    @tracked webhookTokenMask = '';
    @tracked error = null;
    @tracked testResult = null;

    constructor() {
        super(...arguments);
        this.load.perform();
    }

    get fromEnvironment() {
        return this.app?.source === 'env';
    }

    get urls() {
        return URLS.map(({ id, key, labelKey }) => ({ id, label: this.intl.t(labelKey), value: this.app?.[key] ?? '' })).filter((url) => url.value);
    }

    get redirectUriRefused() {
        return Boolean(this.app) && this.app.redirect_uri_allowed === false;
    }

    get environments() {
        return [
            { value: ENVIRONMENT_PRODUCTION, label: this.intl.t('quickbooks.admin.environment-production') },
            { value: ENVIRONMENT_SANDBOX, label: this.intl.t('quickbooks.admin.environment-sandbox') },
        ];
    }

    /** With keys from the server's environment, the fields show what is in use, not what was saved here. */
    get shownClientId() {
        return this.fromEnvironment ? '' : this.clientId;
    }

    get shownEnvironment() {
        return this.fromEnvironment ? environmentOf(this.app?.environment) : this.environment;
    }

    get clientIdPlaceholder() {
        return this.fromEnvironment ? this.intl.t('quickbooks.admin.set-in-environment') : this.intl.t('quickbooks.admin.client-id-placeholder');
    }

    get clientSecretPlaceholder() {
        return this.fromEnvironment ? this.intl.t('quickbooks.admin.set-in-environment') : this.secretMask || this.intl.t('quickbooks.admin.client-secret-placeholder');
    }

    /** The verifier token is only asked for where Ledger takes webhooks. */
    get takesWebhooks() {
        return Boolean(this.app?.webhooks);
    }

    get webhookTokenPlaceholder() {
        return this.fromEnvironment ? this.intl.t('quickbooks.admin.set-in-environment') : this.webhookTokenMask || this.intl.t('quickbooks.admin.webhook-token-placeholder');
    }

    get canTest() {
        return Boolean(this.app?.configured) && this.test.isIdle;
    }

    @task *load() {
        try {
            const [app, credentials] = yield Promise.all([
                this.fetch.get('app', {}, { namespace: QUICKBOOKS_NAMESPACE }),
                this.fetch.get(CREDENTIALS_PATH, {}, { namespace: LEDGER_NAMESPACE }),
            ]);

            this.app = app;
            this.accept(credentials);
            this.error = null;
        } catch (error) {
            this.error = error?.message ?? this.intl.t('quickbooks.admin.load-failed');
        }
    }

    @task *save() {
        try {
            // An empty secret keeps the stored one; that is Ledger's rule for every provider.
            const credentials = yield this.fetch.put(CREDENTIALS_PATH, { values: this.values() }, { namespace: LEDGER_NAMESPACE });

            this.accept(credentials);
            this.app = yield this.fetch.get('app', {}, { namespace: QUICKBOOKS_NAMESPACE });
            this.testResult = null;
            this.notifications.success(this.intl.t('quickbooks.admin.saved'));
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    @task *test() {
        try {
            this.testResult = yield this.fetch.post('app/test', {}, { namespace: QUICKBOOKS_NAMESPACE });
        } catch (error) {
            this.testResult = { ok: false, message: error?.message ?? this.intl.t('quickbooks.admin.test-failed') };
        }
    }

    /** What is saved. The verifier token only goes where Ledger takes webhooks; empty keeps the stored one. */
    values() {
        const values = { client_id: this.clientId.trim(), client_secret: this.clientSecret.trim(), environment: this.environment };

        if (this.takesWebhooks) {
            values.webhook_verifier_token = this.webhookToken.trim();
        }

        return values;
    }

    accept(credentials) {
        const values = credentials?.values ?? {};

        this.clientId = typeof values.client_id === 'string' ? values.client_id : '';
        this.secretMask = typeof values.client_secret === 'string' ? values.client_secret : '';
        this.clientSecret = '';
        this.webhookTokenMask = typeof values.webhook_verifier_token === 'string' ? values.webhook_verifier_token : '';
        this.webhookToken = '';
        // Nothing saved yet: start from the environment the server would use.
        this.environment = environmentOf(values.environment ?? this.app?.environment);
    }

    @action setClientId(event) {
        this.clientId = event.target.value;
    }

    @action setClientSecret(event) {
        this.clientSecret = event.target.value;
    }

    @action setWebhookToken(event) {
        this.webhookToken = event.target.value;
    }

    @action setEnvironment(event) {
        this.environment = environmentOf(event.target.value);
    }

    @action async copy(url) {
        try {
            await navigator.clipboard.writeText(url.value);
            this.notifications.success(this.intl.t('quickbooks.admin.copied', { label: url.label }));
        } catch (error) {
            this.notifications.error(this.intl.t('quickbooks.admin.copy-failed'));
        }
    }
}
