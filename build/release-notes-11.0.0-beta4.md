Proclaim 11.0.0-beta4 is the fourth beta of Proclaim 11. It is for testing: try it on a copy of your site, not the live one, and take a backup first. Proclaim 10.7.x remains the stable release.

## Before you update

- **PHP 8.4 or later is required.** Sites on PHP 8.3 are not offered this update.
- **Proclaim 10.5.8 or later is required;** a site on an earlier 11.0 beta updates directly. An older site is refused without any change: install the latest Proclaim 10.x first, from https://www.christianwebministries.org/downloads/proclaim.html.
- **To be offered the beta in Joomla's updater,** open System > Extensions: Update, choose Options and set Minimum Extension Stability to Beta. You can also install the package from this release by hand.

## Settings

- **The AI key and the API.Bible key are no longer shown in Settings.** Each field shows "Saved. Leave blank to keep the current value." instead.
  - Leave the field blank to keep the saved key, type a new key to replace it, or tick **Clear saved value** to remove it.
  - The API.Bible key is kept in step with the CWM Scripture plugin's settings, as before.
  - A saved AI key is kept only while the AI provider stays the same. If you switch provider, enter the key for the new one.
  - **Fetch models** and the AI options keep working while a key is saved.

## Fixes

- **Clear saved value now removes a saved server secret.** In 10.7.21 and beta3, ticking it beside a server's API key, token or client secret kept the saved value.
- **The search button, filter toggle and page arrows show on every template.** They come from Joomla's own search and pagination layouts, which were blank on templates that don't load Joomla's icon stylesheet.

## Included

- CWM Scripture library 1.1.40 and CWM Scripture 1.3.6, which let the API.Bible key be hidden while the translations manager keeps offering API.Bible translations.

Everything new in the earlier betas is in this release too: see their notes.
