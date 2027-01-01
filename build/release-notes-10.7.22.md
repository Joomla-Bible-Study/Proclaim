Proclaim 10.7.22 is a bug-fix release.

From this release on, Proclaim 10 takes bug fixes only. New features and
enhancements go to Proclaim 11, which is in beta.

## Fixes

- **Icons in the search tools and pagination** now show on every template.
  Joomla's own search bar and page links print `icon-*` classes that only
  Cassiopeia's icon font draws, so on other templates the search button,
  the filter toggle and the page arrows were blank. Proclaim's pages now
  draw them with Font Awesome.
- **Clear saved value on a server** now removes the saved key or secret.
  In 10.7.21, ticking Clear and saving kept the old value.
- **The YouTube log level filter** in Settings has a label for screen
  readers, and its levels (Info, Warning, Error) are translated, in the
  filter and in the log table.

## Translations

- Translations are synced with the 10.7.21 strings. The four new strings
  for the YouTube log filter are in English until the next translation
  sync.
