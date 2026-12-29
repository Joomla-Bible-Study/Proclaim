Proclaim 11.0.0-beta2 is the second beta of Proclaim 11. It brings the changes from Proclaim 10.7.18, 10.7.19 and 10.7.20 to Proclaim 11. It is for testing: try it on a copy of your site, not the live one, and take a backup first. Proclaim 10.7.x remains the stable release.

## Before you update

- **PHP 8.4 or later is required.** Sites on PHP 8.3 are not offered this update.
- **Proclaim 10.5.8 or later is required;** a site on 11.0.0-beta1 updates directly. An older site is refused without any change: install the latest Proclaim 10.x first, from https://www.christianwebministries.org/downloads/proclaim.html.
- **To be offered the beta in Joomla's updater,** open System > Extensions: Update, choose Options and set Minimum Extension Stability to Beta. You can also install the package from this release by hand.

## Scripture

- **The scripture content plugin is now "Content - CWM Scripture".** Updating moves your settings to it and removes the earlier "Content - ScriptureLinks" plugin. `{scripture}` tags work as before.
- **`{bible}` tags have their own option, "Handle {bible} tags".** It stays on for sites that update. If another extension on your site handles `{bible}` tags, switch it off so the two don't both act on them.
- **Each translation is listed once,** and a passage comes from the best copy of its translation: your site's downloaded copy first, then GetBible, then API.Bible.
- **The translations manager shows an Update button on a translation GetBible has changed** since you downloaded it, or one whose version wasn't recorded. An **Updates available** filter lists them, and **Update All** downloads only those.
- **A new scheduled task, "CWM Scripture: Update Downloaded Translations",** downloads again any translation GetBible has changed. Updating adds it once, switched on, to run weekly at 03:00 UTC. You can change its schedule or turn it off under System → Scheduled Tasks.
- **Downloaded translations are kept up to date whatever your GDPR and GetBible settings.** Those settings apply to live passage lookups; updating a downloaded copy sends no visitor data.
- **An update can't leave a translation half-downloaded.** If anything fails, your site keeps the copy it had.
- Includes CWM Scripture library 1.1.38 and CWM Scripture 1.3.4.

## After updating

- **If your site caches pages, clear the cache.** Scripture tooltips on pages cached before the update use the plugin's earlier address until the page is cached again.
- **Scheduled tasks need Joomla's scheduler running:** the Lazy Scheduler (on by default) or a cron job running `cli/joomla.php scheduler:run`.

Everything new in beta1 is in this release too: see the 11.0.0-beta1 notes.
