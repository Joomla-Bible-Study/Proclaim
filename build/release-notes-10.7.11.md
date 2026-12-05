Proclaim 10.7.11 is a maintenance release. It fixes seven problems in the
administrator: importing templates, updating from old versions, backup
clean-up, the CSV import, deleting playlists, typing topics and the Control
Panel's statistics. It changes nothing in the database, and there is nothing
to do after updating.

## Fixes

- **Importing a template** stops with its message when no file is chosen or
  the upload fails. Before, it carried on and showed PHP warnings. A file with
  nothing to import now says so, and the upload no longer stays behind in the
  temp folder.
- **Updating from before 10.1.0** no longer shows "Error Updating Update
  version" for 10.1.0-20260209 and 10.1.0-20260303. Nothing had failed: those
  two update files hold only comments.
- **The clean-up after a backup** keeps as many backups as **Number of backup
  files to keep** says. Before, the backup folder's `web.config` counted as a
  backup, so one fewer was kept, and of two backups made on the same day, the
  newer one could be deleted.
- **The CSV import** matches the columns "Message Date", "Message Type",
  "Message Series" and "Message Notes" to their own fields. Before, all of
  them matched Title. Headers written with underscores or hyphens, such as
  `message_type`, match too.
- **Deleting a playlist** also removes Proclaim's list of the videos on it.
  Before, that list stayed in the database after the playlist was gone. Media
  files, and the playlist on YouTube, are not touched.
- **Typing the name of a built-in topic**, such as "Prayer", as a message's
  topic uses that topic instead of creating a second "Prayer". A CSV import's
  topic column now does the same. A second topic made this way before
  10.7.11 stays as it is.
- **The message links in the Control Panel's statistics** open the message
  editor. Before, they led to an error page.

## Also in this release

- The YouTube addon's Google API library is updated to 2.20.2. Its fixes are
  for service-account sign-in and custom API domains, which the addon doesn't
  use, so nothing changes in how the addon behaves.
- The phone number field on the teacher form uses intl-tel-input 29.5.13, with
  updated phone-number data.
- The Analytics charts use Chart.js 4.6.2, a bug-fix release for chart
  resizing, legends and axis labels.

## Translations

- The Czech, German, Spanish, Hungarian, Dutch and Norwegian translations have
  the one string this release adds. It is a careful translation rather than a
  native speaker's, and corrections are welcome.
