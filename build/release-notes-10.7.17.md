Proclaim 10.7.17 fixes updates that removed site pages on some servers, and restores of older backups. It also brings CWM Scripture 1.2.30, so passages from API.Bible follow its terms of use. It makes no changes to the database structure, and nothing needs doing after updating.

## Updates and backups

- **Updates no longer delete the site's pages on a case-insensitive filesystem.** On macOS, Windows and some Docker setups, an update removed the current site views along with old ones whose names differed only in letter case, and the front end returned "page not found". Linux hosting wasn't affected. Updating to 10.7.17 puts back any files that were lost.
- **Backups from before 10.5.8 restore with their scripture references.** The references are moved into the scripture references table during the restore, as an update does, instead of staying hidden.
- **Backups that still contain the Bible translations table restore.** The Admin Center's restore rejected them as "not a CWM-Proclaim SQL File". That table is now skipped, and your site's own translations are kept.

## Scripture

- **API.Bible passages credit API.Bible.** They show "Scripture provided by API.Bible", linked to api.bible, after the copyright line, on message pages, in tooltips and after changing the Bible version. API.Bible asks for this on its free Starter plan, the plan the setup wizard's free key gives. Passages from other sources look as before.
- **API.Bible passages are cached for 30 days at most,** whatever the cache setting says, as its terms require. Passages cached for longer are fetched again once they are older than 30 days. Other sources keep the full setting.
- Includes CWM Scripture library 1.1.34 and ScriptureLinks 1.2.30.

## Other fixes

- **The series podcast page** no longer shows a PHP notice for a media file without a create date.
- **The YouTube add-on's Google API client** is updated to 2.20.3.
