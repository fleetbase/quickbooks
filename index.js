'use strict';
const { buildEngine } = require('ember-engines/lib/engine-addon');
const { name } = require('./package');
const Funnel = require('broccoli-funnel');
const MergeTrees = require('broccoli-merge-trees');
const path = require('path');

module.exports = buildEngine({
    name,

    // Serves assets/ (the card's icon) from the engine's public tree, at /engines-dist/images.
    treeForPublic() {
        const publicTree = typeof this._super?.treeForPublic === 'function' ? this._super.treeForPublic.apply(this, arguments) : null;
        const trees = [];

        if (publicTree) {
            trees.push(publicTree);
        }

        trees.push(
            new Funnel(path.join(__dirname, 'assets'), {
                destDir: '/',
            })
        );

        return new MergeTrees(trees, { overwrite: true });
    },

    // Lazy loading keeps the engine out of the host bundle, but it also keeps the
    // engine's modules out of the dummy app that `ember test` builds, so every test
    // importing `@fleetbase/quickbooks-engine/*` would fail to load and the run would
    // hang. Eager loading is scoped to `ember test` run from this package, so host
    // apps keep lazy loading. Addon index files are evaluated before ember-cli assigns
    // EMBER_ENV, hence the argv check.
    lazyLoading: {
        enabled: !(process.argv.includes('test') && process.cwd() === __dirname),
    },

    isDevelopingAddon() {
        return true;
    },
});
