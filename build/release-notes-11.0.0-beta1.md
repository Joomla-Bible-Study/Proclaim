Proclaim 11.0.0-beta1 is the first beta of Proclaim 11. It is for testing: try it on a copy of your site, not the live one, and take a backup first. Proclaim 10.7.x remains the stable release.

## Before you update

- **PHP 8.4 or later is required.** Proclaim 10.x is the last line for PHP 8.3. Sites on PHP 8.3 are not offered this update.
- **Proclaim 10.5.8 or later is required.** An older site is refused without any change: install the latest Proclaim 10.x first, from https://www.christianwebministries.org/downloads/proclaim.html, then update to this beta.
- **A Proclaim 9.x site can't update directly.** Install Proclaim 10.5.8 or later, let it finish the migration, then update to 11.
- **To be offered the beta in Joomla's updater,** open System > Extensions: Update, choose Options and set Minimum Extension Stability to Beta. You can also install the package from this release by hand.

## New

- **Demo content.** The setup wizard can download and import demo content: three teachers with pictures, two campuses, two series, seven messages and two credited videos.
- **Remove the demo content from the Control Panel** when you no longer need it. Anything you have edited, or that your own content uses, stays as your own.
- **Media credits.** Media files have Credit and Credit link fields, shown under the player or in the popup's footer.
- **Console commands.** `proclaim:import` and `proclaim:import:remove` import and remove tagged content sets.

## Changed

- The Squeezebox popup option is now called Popup (Lightbox).
- The Legacy Player is no longer offered as a choice. Media and settings that already use it keep working.
- Podcast artwork chosen with the image picker must be JPEG or PNG and at least 1400 x 1400 pixels, as other podcast artwork already had to be.
- An update from Proclaim 10.x is labelled an upgrade on the post-install screen, not a migration.

## Removed

- The 9.x Upgrade Wizard and the Admin Center's 9.x Upgrade tab.
- Restoring backups made on Proclaim 9.x. Restore them on Proclaim 10.5.8 or later first.
- The JW Player settings. Customized values are copied to the matching player settings first.
- The alternate podcast subscribe link fields. Their links were copied into the podcast's platform links.
- The unused podcast subtitle, search keywords, episode subtitle and custom subtitle fields.
- The Legal Image Extensions option, which had no effect.
- Comments' own access level. They follow their message's, as they always did.
- `Cwmmedia::convertVimeo()`. Use `CWMAddonVimeo::convertVimeo()` instead.

## Fixes

Everything fixed in Proclaim 10.7.17 is included, with CWM Scripture library 1.1.34 and ScriptureLinks 1.2.30.

Please report problems at https://github.com/Joomla-Bible-Study/Proclaim/issues.
