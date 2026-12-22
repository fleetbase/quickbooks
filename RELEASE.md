> v0.2.0 ~ "QuickBooks Online in the window UI"

---
## New

- **QuickBooks options in Ledger's settings.** The extension's options are settings rows in Ledger's **QuickBooks Online options** section, and notices about the connected company (for example a sandbox company) show as the console's own notices.
- **The QuickBooks app admin page** (Admin) is made of settings sections, saved and discarded from the console's settings bar. **Test** sits in the credentials header, and the environment is a segmented choice.
- **Connect to QuickBooks** is the console's primary button.
- **Dark mode** follows the console's colours with no overrides of its own.
- The admin page is found by the admin search: it has a description, keywords and its settings listed.

---
## Fixed

- The Intuit client ID and secret placeholders are short and in the console's type, so they fit their fields.

---
## Upgrading

- **Requires Fleetbase v0.10.0 or later** (console 0.10, `fleetbase/core-api` ^2.1, `@fleetbase/ember-core` and `@fleetbase/ember-ui` ^0.5.0) **with Ledger 0.2.0**, which draws the options section.
- No migrations and no configuration changes: saved keys, the connected company and sync settings are kept. Update from the Extensions page, or with `flb update`.
- A QuickBooks Online company is required; QuickBooks Desktop is not supported.

---
## Need help?
- [GitHub Discussions](https://github.com/fleetbase/fleetbase/discussions)
- [Discord](https://discord.gg/HnTqQ6zAVn)
---
