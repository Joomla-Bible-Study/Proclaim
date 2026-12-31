Proclaim 10.7.21 is a security release: it fixes seven security problems and
tightens permission checks, input handling and output escaping across the
component. Some of the changes alter who can do what; the "What changes for
you" section lists them.

## Security fixes

This release fixes seven security problems. Their advisories will be linked
here once they are published.

- **Template code** can be created, edited, deleted, published and imported
  only by Super Users. Template import accepts only template rows.
- **Public comments** are stored as plain text and shown as text everywhere,
  including the administrator's Comments list. Posting checks that comments
  are on, that the visitor holds the comment access level, and that the
  message is published and visible to them. The "publish without moderation"
  setting can no longer be switched by a link.
- **Server API keys and secrets** are never shown in forms any more. Leave a
  key field blank to keep the saved key, or tick **Clear saved value** to
  remove it.
- **Media uploads** are written only inside the chosen server's upload
  folder, and never over an existing file.
- **Campus and section permissions** are checked in bulk actions (trash,
  delete, publish, batch, unprotect), server use, location merges, comments,
  template copies, the REST API, and the series list. Deleting a message also
  needs permission to delete its media files.
- **Administrator tasks** that were missing a permission check or the form
  token now have both.
- **Remote media addresses** are fetched only from public internet
  addresses: the download proxy, metadata detection and size checks refuse
  private, internal and cloud-metadata addresses.

## Other hardening

- Text from messages, popups, lists, playlists, links and the platform
  browsers is escaped; transcript cues show as text.
- The analytics CSV export neutralizes cells that a spreadsheet would treat
  as a formula.
- Deleting a message, teacher or series removes only that record's own image
  folder.
- Publish dates and series state are applied to downloads, streams, podcast
  feeds and tracks, the teacher page and "not found" suggestions.
- Files left behind by older versions (back to 10.0.x), including an old
  directory browser and uploader, are removed when you update.
- The public passage lookup checks the reference and the translation before
  it looks anything up.
- CWM Scripture library 1.1.39 and package 1.3.5 are included. They escape
  provider text, answer only translations the site serves, keep the
  API.Bible key and security token out of addresses, and remove keys from
  logged errors.

## Fixes

- Thumbnails and WebP copies are saved at a sensible quality (JPEG 82,
  WebP 80, lossless PNG compression), so they are two to three times smaller.
  Use the thumbnail regeneration tool to shrink existing thumbnails.
- Icons in site layouts and modules use Font Awesome names, so they show on
  every template, not only Cassiopeia.

## What changes for you

- **Template code:** users who aren't Super Users, including groups set up
  with the location wizard, no longer see or change template code. Existing
  template code keeps working unchanged.
- **Template import:** a file with anything other than template rows is
  refused. Exports from current versions import as before.
- **New records:** a user who can create records but can't publish them now
  saves them unpublished, for every kind of record, ready for someone with
  publish rights to review. Topics typed in by such a user are created
  unpublished too.
- **Media uploads** need a server with an upload folder set. A media file on
  a local-network or private address no longer gets its size, type or
  duration detected.
- **Smart Search:** rebuild the index after updating so search results follow
  the series view level.
- **Comments:** comments stored before this release are shown as text; they
  are not changed.

## Upgrade notes

No database changes. Update as usual.
