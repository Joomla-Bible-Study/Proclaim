Proclaim 10.7.19 keeps your downloaded Bible translations up to date. It brings CWM Scripture 1.3.3 and CWM Scripture library 1.1.37.

## Scripture

- **The translations manager shows an Update button on a translation GetBible has changed** since you downloaded it, or one whose version wasn't recorded. An **Updates available** filter lists them, and **Update All** now downloads only those. You'll find it on the Scripture tab of the Administration Center.
- **A new scheduled task, "CWM Scripture: Update Downloaded Translations",** downloads again any translation GetBible has changed. Updating adds it once, switched on, to run weekly at 03:00 UTC. You can change its schedule or turn it off under System → Scheduled Tasks; if you delete it, later updates won't add it back.
- **An update can't leave a translation half-downloaded.** The new copy replaces the old one only once it is complete. If anything fails, your site keeps the copy it had.
- Nothing is checked or downloaded with GDPR mode on or GetBible turned off.
- The scripture library adds three columns to the Bible translations table to record each translation's version.
- Includes CWM Scripture library 1.1.37 and CWM Scripture 1.3.3.

## After updating

- **Scheduled tasks need Joomla's scheduler running:** the Lazy Scheduler (on by default) or a cron job running `cli/joomla.php scheduler:run`.
