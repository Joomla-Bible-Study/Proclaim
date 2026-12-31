Proclaim 11.0.0-beta3 is the third beta of Proclaim 11. It brings the security fixes and other changes from Proclaim 10.7.21 to Proclaim 11, so every site on an earlier 11.0 beta should update. It is for testing: try it on a copy of your site, not the live one, and take a backup first. Proclaim 10.7.x remains the stable release.

## Before you update

- **PHP 8.4 or later is required.** Sites on PHP 8.3 are not offered this update.
- **Proclaim 10.5.8 or later is required;** a site on 11.0.0-beta1 or beta2 updates directly. An older site is refused without any change: install the latest Proclaim 10.x first, from https://www.christianwebministries.org/downloads/proclaim.html.
- **To be offered the beta in Joomla's updater,** open System > Extensions: Update, choose Options and set Minimum Extension Stability to Beta. You can also install the package from this release by hand.

## Security fixes

The seven security problems fixed in Proclaim 10.7.21 also affected the earlier 11.0 betas. Each is described in its advisory:

- [GHSA-vgh8-6mf9-34cf](https://github.com/Joomla-Bible-Study/Proclaim/security/advisories/GHSA-vgh8-6mf9-34cf) (high): template code can be changed only by Super Users.
- [GHSA-j48v-9677-32vp](https://github.com/Joomla-Bible-Study/Proclaim/security/advisories/GHSA-j48v-9677-32vp) (high): public comments are stored and shown as text.
- [GHSA-6h32-hfc9-jwq5](https://github.com/Joomla-Bible-Study/Proclaim/security/advisories/GHSA-6h32-hfc9-jwq5) (high): server API keys and secrets are no longer shown in forms.
- [GHSA-jjj3-85qx-jmmq](https://github.com/Joomla-Bible-Study/Proclaim/security/advisories/GHSA-jjj3-85qx-jmmq) (high): media uploads stay inside the server's upload folder.
- [GHSA-c7h8-8r74-hcfj](https://github.com/Joomla-Bible-Study/Proclaim/security/advisories/GHSA-c7h8-8r74-hcfj) (high): campus and section permissions are checked everywhere.
- [GHSA-vhrc-rrf5-mg65](https://github.com/Joomla-Bible-Study/Proclaim/security/advisories/GHSA-vhrc-rrf5-mg65) (medium): administrator tasks check their permission and the form token.
- [GHSA-63p2-xr57-6g5x](https://github.com/Joomla-Bible-Study/Proclaim/security/advisories/GHSA-63p2-xr57-6g5x) (medium): remote media addresses are fetched only from public internet addresses.

Text in messages, lists, playlists and transcripts is escaped, the analytics CSV export neutralizes formula cells, and the public passage lookup checks the reference and translation first.

## What changes for you

- **Template code:** only Super Users can see or change it. Existing template code keeps working.
- **New records** from a user who can't publish are saved unpublished, ready for review.
- **Media uploads** need a server with an upload folder set.
- **Smart Search:** rebuild the index after updating so results follow the series view level.

## Other changes

- Thumbnails and WebP copies are two to three times smaller. Use the thumbnail regeneration tool to shrink existing ones.
- Icons in site layouts and modules show on every template, not only Cassiopeia.
- Includes CWM Scripture library 1.1.39 and CWM Scripture 1.3.5.

Everything new in beta1 and beta2 is in this release too: see their notes.
