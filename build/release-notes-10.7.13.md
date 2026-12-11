Proclaim 10.7.13 is a maintenance release. Updating removes a sample backup
that earlier 10.7 releases shipped by mistake. Proclaim now bundles CWM
Scripture 1.2.29, which makes automatic scripture linking work again and keeps
translation management working with the ScriptureLinks content plugin turned
off. It makes no changes to the database structure, and there is nothing to do
after updating.

## Backups

- **Updating removes a sample backup that 10.7.x releases, at least 10.7.6 to
  10.7.12, shipped by mistake.** It held a development site's sample data, with
  no keys or personal data, and it appeared in the list of backups to restore.
  Restoring it would have replaced the site's messages, series and teachers
  with the sample data. Each update since 10.7.10 added another copy, and
  updating removes them all. Your own backups are named after your site and
  stay.
- **It also made the Recent Backup health check pass** on a site that had never
  been backed up. If System Health now says there is no recent backup, take
  one.

## Scripture

Proclaim now bundles CWM Scripture 1.2.29, with library 1.1.33.

- **Automatic linking works again.** With ScriptureLinks' Mode set to Auto,
  pages with content failed with an error, because the pattern that finds
  references didn't compile. Tag mode, the default, was never affected.
- **Automatic linking finds book names in the site's language,** such as
  "Johannes 3:16" on a German site, and names that begin with an accented
  letter, such as "Ésaïe".
- **A reference such as "Jude 5"**, in a book with only one chapter, means
  verse 5, as those books are cited. Before, it asked for a chapter the book
  doesn't have.
- **Turning off the ScriptureLinks content plugin**, for example to stop
  `{scripture}` tags in articles, no longer turns off translation management
  in the Admin Center. Its requests now go to the CWM Scripture Protection
  system plugin, which the installer enables, and System Health warns if it is
  disabled.
- **Translation management's messages** show text instead of language keys on
  the ScriptureLinks settings page. The count under the translations list and
  the usage badge show their numbers instead of "%d".

## Languages

- **The task plugin's description** in the Plugins manager reads "Offers task
  routines for Proclaim" again. Since 10.1, in every language, it ran on into
  the next line.
- **The Landing Page option for the "more" button** shows "more" in quotes. In
  English and five translations it showed `"_QQ_"` around the word.
- **The Czech, German and Hungarian descriptions** of the scripture text source
  close the quotes they open.

## Also

- The analytics charts use Chart.js 4.6.3, a maintenance release of the chart
  library.
