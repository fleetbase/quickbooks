import { MenuItem, ExtensionComponent } from '@fleetbase/ember-core/contracts';

const ENGINE = '@fleetbase/quickbooks-engine';

// The card's logo, inlined as a 96 px PNG. A path under /engines-dist does not exist when the engine is
// loaded from the registry at runtime (its files are served from the API), and extension.js may import
// nothing from the engine, so the image travels in this module.
const LOGO =
    'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAGAAAABgCAIAAABt+uBvAAAABGdBTUEAALGPC/xhBQAAACBjSFJNAAB6JgAAgIQAAPoAAACA6AAAdTAAAOpgAAA6mAAAF3CculE8AAAAxGVYSWZNTQAqAAAACAAGARIAAwAAAAEAAQAAARoABQAAAAEAAABWARsABQAAAAEAAABeASgAAwAAAAEAAgAAATEAAgAAABMAAABmh2kABAAAAAEAAAB6AAAAAAAAAEgAAAABAAAASAAAAAFQaXhlbG1hdG9yIFBybyAzLjgAAAAEkAQAAgAAABQAAACwoAEAAwAAAAEAAQAAoAIABAAAAAEAAABgoAMABAAAAAEAAABgAAAAADIwMjY6MTI6MTQgMTc6MTE6MDEAuvTzwAAAAAlwSFlzAAALEwAACxMBAJqcGAAAA3xpVFh0WE1MOmNvbS5hZG9iZS54bXAAAAAAADx4OnhtcG1ldGEgeG1sbnM6eD0iYWRvYmU6bnM6bWV0YS8iIHg6eG1wdGs9IlhNUCBDb3JlIDYuMC4wIj4KICAgPHJkZjpSREYgeG1sbnM6cmRmPSJodHRwOi8vd3d3LnczLm9yZy8xOTk5LzAyLzIyLXJkZi1zeW50YXgtbnMjIj4KICAgICAgPHJkZjpEZXNjcmlwdGlvbiByZGY6YWJvdXQ9IiIKICAgICAgICAgICAgeG1sbnM6eG1wPSJodHRwOi8vbnMuYWRvYmUuY29tL3hhcC8xLjAvIgogICAgICAgICAgICB4bWxuczp0aWZmPSJodHRwOi8vbnMuYWRvYmUuY29tL3RpZmYvMS4wLyIKICAgICAgICAgICAgeG1sbnM6ZXhpZj0iaHR0cDovL25zLmFkb2JlLmNvbS9leGlmLzEuMC8iPgogICAgICAgICA8eG1wOkNyZWF0b3JUb29sPlBpeGVsbWF0b3IgUHJvIDMuODwveG1wOkNyZWF0b3JUb29sPgogICAgICAgICA8eG1wOkNyZWF0ZURhdGU+MjAyNi0xMi0xNFQxNzoxMTowMTwveG1wOkNyZWF0ZURhdGU+CiAgICAgICAgIDx0aWZmOlJlc29sdXRpb25Vbml0PjI8L3RpZmY6UmVzb2x1dGlvblVuaXQ+CiAgICAgICAgIDx0aWZmOlhSZXNvbHV0aW9uPjcyPC90aWZmOlhSZXNvbHV0aW9uPgogICAgICAgICA8dGlmZjpZUmVzb2x1dGlvbj43MjwvdGlmZjpZUmVzb2x1dGlvbj4KICAgICAgICAgPHRpZmY6T3JpZW50YXRpb24+MTwvdGlmZjpPcmllbnRhdGlvbj4KICAgICAgICAgPGV4aWY6UGl4ZWxYRGltZW5zaW9uPjkwMDwvZXhpZjpQaXhlbFhEaW1lbnNpb24+CiAgICAgICAgIDxleGlmOkNvbG9yU3BhY2U+MTwvZXhpZjpDb2xvclNwYWNlPgogICAgICAgICA8ZXhpZjpQaXhlbFlEaW1lbnNpb24+OTAwPC9leGlmOlBpeGVsWURpbWVuc2lvbj4KICAgICAgPC9yZGY6RGVzY3JpcHRpb24+CiAgIDwvcmRmOlJERj4KPC94OnhtcG1ldGE+CvK5dt8AAA3rSURBVHgB7VwJcFXVGb7b20NCFgJZWENQkgrRgrQVUVAqUJcO6mBb1GotDNSpVdtQujhSsDrquDKKZawLrVLckamWGYaUZcagUBYRCAESwhLInry85b573+13703eu8t7ufe+bID3kAln+c9//vOd//z/f865QGZtuIywU3IEqORNdouIgA2QgR7YANkAGSBg0GxrkA2QAQIGzbYG2QAZIGDQbGuQDZABAgbNtgb1NUAUwVAESRBRghAMeF8SzZY1iCI4CR1ghJ9LP1kFiOQleL49hzirAAlRUhC6ttilrz6YIWNploCGlOCRflnqerESW9Ogb4XVUS+lNQ2SPdfAeC9B5yXJwXALVgFSw9ufJVrc/ggmutylgESiONDpQgQozIdvK5xXXvKrqAgQEgmQwtHwksry4/5amqIHEqQLESBeiOa6sidnlSiB4AnOS7sB2IDCc8GGM926Ezd3bDSit0pKBPspb82L9ZMQidgiIFUlkqBIQdxrA5wuWID0gkGBEKMOdNLLMdASJB5PkAVTagzJDYawgzFmYkgMaqE70i2CAVmfN/evF5PNqhjCSFGfvENgSBKGfBTZ82pFSUXoGIlGojgXkiR6UTBPSP0TRvY9QMCCi/KcEEH84qKcHtrlpjwMxdCYjDQHXiTgeIJXzUgQ/JFAVAGBRheURjoqCFdlTsp2D/WznY1sS3O4rTXcGhRCNEk58McAaA1jg2JfAhSJclw04mV8JRnjvptZNiX7ignpxTnuTB/jdVCMg6QhOnYKwhwRIAExDUqwMuLuORduvKPiFy2Rlh6mFzNIESGyrHTp3ILZCLUDfLA51H6i4+Su5r3bG3Z81fR1E9sMmBxk30ytb7iwURY+uHRo8a2Fc2/Iv/6KjGIP7TVYGnWzg8bKxxBQt0kloBih4gom4YsGykv7vD5foS/v2hHTHiUWV7Uf+7Dus/U1Hx9tr3bQTuhUAl5WqnoLECdwfJS/Jmfakgn33lgwI432WRk9TgvVM7rDjYrq151Em5MoTUgv+n3pg4uK736z+p+rq14/H2p20a5EhGbregVwmA/lu3JXT33q05lv/njUXKCjmIIia1aYnuhgg+ioympJ1IlHyXJmPFKydNOsd67Pmx7gw7KL6Il78rbUAQrywVnDZ2y64d2fFy1w0m55CMWyKrLJhzffgklGFVvMTMeS9Mvem7526fiFEZ5NGaMUAQrxobtGzX/n2leL0kanPLaZSSpoME5cX5yUQ2oyWAYP7X52yuO/vvx+3BAoWFnIpmKDQlzotoIfrp72JI7XCk+EUROLCzsF+WDIYVkpgnbQtJf20Ja9DIKELv4wvZvPbguyoVxvTmFaQYEnr4cgiCToFZOX1wdb3639AHhZwEYitQwQK0RKMopfmLpKQkcERZJaC01d5+mvmvftad53uL22IVjfGmlnuRAvzgNnTq689Df3jb/LqqwxH8aQzJqjb6+pegvuPMOVMX7I6BuHzbh55I2lQycm5An6Z6760zeth75uP9KtegkJE1RaBUhgCGrllctzPbnQd2AjK30MHl7g/3Nm67rj71c2fXU+3CwGuwTJUACFEmQgBcLPBc6zDQlkMaqC+sU8nTxP7DqEiF+EGnecq3zx8Gs3Fcx8eOKSSZmqiySZa5Yr8y+Tly3YsRhdelA3vQjWbFAwGp4zYtZNeTNFRvKEFftqb8uB2yvuX7BjycYzm1vYNoTR0DJE0g7SgWtAhqQRKyKDoFEfnvQcBElyA2Ot/JgqAksnBmK8QSKyoe7TeVvvevnI2oRmcXb+jHn5M60aIwsAQTwnSf1ywkJ5BWJaI0v9Sd1nt1Xct6V+m5OiPGK8L+omuignpcxr5prkJiPeQ8RCdPOaYeNsYKI8lKeTCy3bs+oPe/7aHUnGCbCUSy+7x0m7EsKnpFPmLQCE88HE9JLvDZsi9Y+LjiJwWVRZDkPjZBCV4ekMSdJlPalUY/pXfBSw42iFG0vEAjRQKDfjfvHI2ucOvaonmZYz5eqcSbic1Dclq7EEUOSaYdPggCRecdEbQs3lu1cE+IBi48jbL06TbHij+ri+iDnZjBn3IV2089mDL+9q2K2hpUnHLSPmClELryMWAKIJ6vvZk8UhxYnHRX/72L++6aiG1bTASyN40mJ8FBy7mASRdOKe0CM/H3r68JqogE8tVGn68Kt99BDzu8zspMARqluUPlYcTRS7S/QQH/ygbiP8lEqK3hWkux3tnTQO7tKFkFmtxBFs27mdB1oOaWQZnz6mwJcPb6upT1Y0OzEY0TQmLcudo2F0vOPksY6TDCnGtWZl17CQirAuRt3x3oNVMaLqZg5z3skFttZv767o+huzKE4bjRsrTX2yommACMHLuPGjYXTCX9fJBRH+aer7qKiEQ/ywpFtxTbHHDd2u5q/1pGOHFCBA09cnrDE7MUhKi4FM186K8Wplm6MkdL+3CYzVTNSllNgzJFUTOIUnWU3vEZ48TU0PRbMAQV7ch0Z1msLhBCm79R4G0TWZmL1MoiQkGdxBK1VKx1ZTAVvmZzsCkaCmPseViSYlaw2BsmgWIPRheZblQ8rOyPsYTyqPDbp5mrBBMNIGcZBGNiwd4mYclTX1CAJMBO5dncwCBCuD219/pEMzGA5lsoXW1Pdc1Ac0ui2mZwBRTa56rK8gPRZoX/PxfCAqkDkdMg0QSQYigfPBxtjgcmasb2SmI928zdN0NyoqNQ0W2pqRhlTZzqFeJk0zCk7LPGJFc+poGiCCCAlsdeep2GDy6anAM6I0fUJEp8YxslQzemWRAgElYkasOYEfnz7OTctXa3HqxmCrgJejeEVPObMAgQe+uNjXciDGDFoKjCiSvmXkHEvBe4yDiUw3TJgNHqNN7EMNz9l512lqUKzprDW3vcSuFgDCrcWXjfuUJz1xJxPE/FE3jxNDL60tFNmbTlhQ9ZKq4xSMg8/LdEQ9sIecl6cX3ZQ/U0ODU/43bVXSV1jd6Gso1EUrAFHMofYj+FFzIHLd2ctKH+z+okfTmHJRDZfIRgTJJDsRbYFYXvJQlnOopsvJztPV7ScY8TM1/RAaWrFoASDYfT/n31j3mZ7NT8fe/kDxT3Au0+qBnjRJjandYw4i2Ga8KTw6cdEdY27Vo1BRv72RbcVzfhJBtNVm6eR+Tsr1/slNzWyrhg1Oz0+VPfZA0cIwx8I0alpTKuqVBeAb4I/mEB9mCObxSY/8edLvpKhSpSaIidbXbpSCID3/xGJaAwjXpsf8tW8ff0/PzEW5np+68vkpq4Y5cwJcsNcw6QWTDiOJ5gVc8FlAgAvhwD8rd/pH171VXvIQLd7QqtCBzJtPb6ts2I0rWr38yWqsXdpjQIZ0rj689ubC2ePTxmiYQm8XFf9sTv6M147+45O6z08GTkUEHphCv0QPJJr0RPPTcOkqqo20VInnpiAX5ClRQyGJAF9NEg6C8TG+ovSC6cOunj9y3g9yp+LMiFZxMNGHxEdsi3Q8eeBFnuQsvThZAwiS4drwbKjhj3tWrZv+SsKlGOUb+UTZ8kcmLv6iYfe2hl37Ww6eCZzt5PztWGMBDz8mkxYgnDwXFt1Z1VEdxjOpQOKFa4jTO9w9fJxvdHH66LFpo3Fvr2Ath5Sq0Vbtf2F3616P7kJC0StB1jJA4OGmXZvOblm5/4WVZeUJWEpV2a6sHxXOxg9Wuo3twDv10srlm+srcA5K1kVdrz0f4G3r4YmL1TRJS3pVffnwa2ur35LQAWrarZeUkSUvpuTippwvHf7b0wdXxyoRNCLFinJGqiEznOkjPMOxwnqjoKFXFOXF1zJUEJjNgsVzh9Y8tv8ZEmcw084rxj0VDZI6kwzDrDr4HF4HV0z+rY/2Shs+xjaeAUZykx6+OFG/5c6FmlbsfWZdzQYn7rISmW3DkfXOwrBLN4EAg+14per1+RX3fdm0t7tW9TegkdFR1Zoq9FZ3QlH2nZqP5mxZ8EbNeqADa21Ff+MipqxBIgtsdQ/t2dmw69aKu+8dc+cDxffgSjzOu1c5rZE2z6wh3Pj56a1vHF//ZdP/4Fh90gcLKePdK4BkofF+EOLZl47+/d3aT+bk33D7qLlTc8oynZmaKZm/o8JmZAjZlqvckIahsojo+VTwLBDZcmbnf8/vrPXX4U1adrIpQyPz7wOAwAiTh99t4zrW1by3ofb9Am9hWWbplZniR5x53px0ZwYcX4AL6J1LbJLKIBm3XEf8R9ef+JgjpO9BJCJ4NQfN0LTTQYhhDs6cLB8OcqFGtqnWf/pgW1V1x3HoTlSAk3W6Gae1q6OYHLpM3wAks0WIhE8VID0W80Rn3Yd1/0bMhmXEc7iTpINCOObje75axhvk9sbKrfU7lf82Q74sk8M/qBhGQaCIl0SKQrxIYWh8GeHu/vynl1qjRKkvAZL5YlcAFyS5CNMYjoZCoi+j4hsmnusSRpy5Qi6cp5AUFUmz6CfB0YeYqMYyJYSqh8WCPHGNL+vD2aTmm8xPohdu3vwgFzOlDZDB6tkA2QAZIGDQPDga5NBdWSEiV/sxA7kHrLnfvZh+Jvh2d8vZnUF8O423ftFH49qL7mQ7A3xI4+z0fQe+hhyU/8uV5SOaJ3NAg2j7AlSiQdAgaAGO105cll4MaXBs0MWATJeMNkAGi2UDZANkgIBBs61BNkAGCBg02xpkA2SAgEGzrUE2QAYIGDTbGmQDZICAQbOtQTZABggYNNsaZANkgIBBM2X+HycacLoUmwEOVZb5nV5/kXopYkMQgAXg/B+fDa+vvr9M0QAAAABJRU5ErkJggg==';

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
            logo: LOGO,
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
                    priority: 10,
                    description: intl.t('quickbooks.admin.menu-description'),
                    keywords: ['intuit', 'quickbooks', 'accounting', 'oauth', 'client id', 'client secret', 'redirect uri', 'callback'],
                    settings: [
                        { label: intl.t('quickbooks.admin.redirect-uri'), section: intl.t('quickbooks.admin.urls-title'), keywords: ['callback', 'redirect'] },
                        { label: intl.t('quickbooks.admin.launch-url'), section: intl.t('quickbooks.admin.urls-title') },
                        { label: intl.t('quickbooks.admin.disconnect-url'), section: intl.t('quickbooks.admin.urls-title') },
                        { label: intl.t('quickbooks.admin.client-id'), section: intl.t('quickbooks.admin.credentials-title') },
                        { label: intl.t('quickbooks.admin.client-secret'), section: intl.t('quickbooks.admin.credentials-title') },
                        { label: intl.t('quickbooks.admin.environment'), section: intl.t('quickbooks.admin.credentials-title'), keywords: ['sandbox', 'production'] },
                    ],
                    component: new ExtensionComponent(ENGINE, 'quickbooks/admin-settings'),
                }),
            ],
            { slug: 'quickbooks' }
        );
    },
};
