import { module, test } from 'qunit';
import extension from '@fleetbase/quickbooks-engine/extension';

module('Unit | extension', function (hooks) {
    hooks.beforeEach(function () {
        const calls = (this.calls = { services: [], registered: [], panels: [] });

        this.app = {
            lookup(name) {
                calls.services.push(name);
                // The key stands in for the text, so the test shows which key each string uses.
                return { t: (key) => key };
            },
        };
        this.universe = {
            getService(name) {
                calls.services.push(name);

                if (name === 'registry') {
                    return {
                        register(section, list, key, value) {
                            calls.registered.push({ section, list, key, value });
                        },
                    };
                }

                return {
                    registerAdminMenuPanel(title, items, options) {
                        calls.panels.push({ title, items, options });
                    },
                };
            },
        };
    });

    test("it registers the QuickBooks card with Ledger's accounting sync", function (assert) {
        extension.setupExtension(this.app, this.universe);

        assert.deepEqual(this.calls.services, ['registry', 'menu', 'service:intl']);
        assert.strictEqual(this.calls.registered.length, 1);

        const [{ section, list, key, value }] = this.calls.registered;
        assert.strictEqual(section, 'ledger:accounting-sync');
        assert.strictEqual(list, 'providers');
        assert.strictEqual(key, 'quickbooks');
        assert.strictEqual(value.key, 'quickbooks');
        assert.strictEqual(value.label, 'quickbooks.extension-name');
        assert.strictEqual(value.description, 'quickbooks.card.description');
        assert.true(value.logo.startsWith('data:image/png;base64,'), 'the logo is inlined');

        for (const [slot, name] of [
            ['connectButton', 'quickbooks/connect-button'],
            ['optionsForm', 'quickbooks/options-form'],
        ]) {
            assert.strictEqual(value[slot].engine, '@fleetbase/quickbooks-engine', `${slot} comes from this engine`);
            assert.strictEqual(value[slot].name, name);
        }

        // An Intuit authorisation covers exactly one company, so there is nothing to pick from.
        assert.deepEqual(Object.keys(value).sort(), ['connectButton', 'description', 'key', 'label', 'logo', 'optionsForm']);
    });

    test('it adds the QuickBooks app screen to the admin area', function (assert) {
        extension.setupExtension(this.app, this.universe);

        assert.strictEqual(this.calls.panels.length, 1);

        const [{ title, items, options }] = this.calls.panels;
        assert.strictEqual(title, 'quickbooks.extension-name');
        assert.deepEqual(options, { slug: 'quickbooks' });
        assert.strictEqual(items.length, 1);
        assert.strictEqual(items[0].title, 'quickbooks.admin.menu-title');
        assert.strictEqual(items[0].slug, 'quickbooks-app');
        assert.strictEqual(items[0].component.engine, '@fleetbase/quickbooks-engine');
        assert.strictEqual(items[0].component.name, 'quickbooks/admin-settings');
    });
});
