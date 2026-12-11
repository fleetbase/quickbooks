import { MenuItem, ExtensionComponent } from '@fleetbase/ember-core/contracts';

const ENGINE = '@fleetbase/quickbooks-engine';

export default {
    setupExtension(app, universe) {
        const registry = universe.getService('registry');
        const menu = universe.getService('menu');
        const intl = app.lookup('service:intl');

        // The card on Ledger's Accounting sync page. Ledger draws the card, the mapping and the
        // log itself; QuickBooks adds its own button and its own options. There is no list of
        // companies to choose from: an Intuit authorisation covers exactly one company.
        registry.register('ledger:accounting-sync', 'providers', 'quickbooks', {
            key: 'quickbooks',
            label: intl.t('quickbooks.extension-name'),
            description: intl.t('quickbooks.card.description'),
            // A plain ledger icon, not Intuit's artwork: its brand rules decide where that may appear.
            logo: '/engines-dist/images/quickbooks-sync.svg',
            connectButton: new ExtensionComponent(ENGINE, 'quickbooks/connect-button'),
            optionsForm: new ExtensionComponent(ENGINE, 'quickbooks/options-form'),
        });

        // A self-hosted instance connects through its own Intuit app. Its administrator enters
        // that app's keys here, and copies the addresses to register in the Intuit developer portal.
        menu.registerAdminMenuPanel(
            intl.t('quickbooks.extension-name'),
            [
                new MenuItem({
                    title: intl.t('quickbooks.admin.menu-title'),
                    icon: 'key',
                    slug: 'quickbooks-app',
                    component: new ExtensionComponent(ENGINE, 'quickbooks/admin-settings'),
                }),
            ],
            { slug: 'quickbooks' }
        );
    },
};
