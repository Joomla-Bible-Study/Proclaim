Proclaim 10.7.18 brings CWM Scripture 1.3.0. Its content plugin is now named CWM Scripture, and Bible version lists show each translation once. It makes no changes to the database structure.

## Scripture

- **The scripture content plugin is now "Content - CWM Scripture".** Updating moves your settings to it and removes the earlier "Content - ScriptureLinks" plugin. `{scripture}` tags work as before.
- **`{bible}` tags have their own option, "Handle {bible} tags".** It stays on for sites that update, so existing content keeps working. New installs start with it off and handle only `{scripture}` tags. If another extension on your site handles `{bible}` tags, switch it off so the two don't both act on them.
- **Each translation is listed once.** The Bible version lists in the admin and on message pages no longer show the same translation twice when more than one source carries it.
- **A passage comes from the best copy of its translation.** Your site's downloaded copy is tried first, then GetBible, then API.Bible. A passage one copy lacks, such as the Apocrypha, is taken from the next.
- **The Health Check looks for the CWM Scripture content plugin.**
- Includes CWM Scripture library 1.1.35 and CWM Scripture 1.3.0.

## After updating

- **If your site caches pages, clear the cache.** Scripture tooltips on pages cached before the update use the plugin's earlier address until the page is cached again.
- **Check "Handle {bible} tags"** in the CWM Scripture content plugin if you use `{bible}` tags, or if another extension handles them.
