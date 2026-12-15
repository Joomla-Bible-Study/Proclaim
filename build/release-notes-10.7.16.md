Proclaim 10.7.16 adds a way to renumber a series' episodes in one step,
settings that tell AI Assist about your church, with a step to set them up,
and a tool that fixes images whose file name doesn't match their type. It also fixes two permission checks,
a save that dropped a record's image, and Save as Copy deleting the original's
image. It makes no changes to the database structure. After updating, Proclaim's
control panel offers to set up AI Assist once. If your site has used Proclaim
since before 10.1, run **Fix Image File Names** once, in the Admin Center's Image
Tools.

## Security

- **An API read of one record follows the same visibility as the list.**
  `GET /api/index.php/v1/proclaim/{resource}/{id}` could return a record that
  the same resource's list hides from the caller, such as one in a view level
  or campus they can't see. It now answers 404, as it does for a record that
  doesn't exist. Default installs aren't affected: unless a site allows other
  groups, only Super Users can use API tokens, and they see every record.
- **Server add-on actions check the permission each one needs.** The actions a
  server's add-on runs from the edit screens, such as disconnecting YouTube or
  downloading a caption, checked only that the user could manage Proclaim.
  Each now checks what it needs before it runs: edit rights on that server or
  media file, create or edit rights in Proclaim, or Super User.

## Series

- **Renumber a series' episodes in one step.** Select series on the Series
  list and choose **Actions → Renumber episodes**, or use the link beside a
  duplicate in the Episode Number Audit. A preview shows every message's
  current and new number before anything is written. The REST API can do the
  same at `POST /api/index.php/v1/proclaim/series/{id}/renumber`.
- **An overlapping episode number is refused.** A number that overlaps
  another in its series, such as `5` beside `5+6`, is now refused on save and
  on CSV import, as an exact duplicate already was. The next number and the
  Episode Number Audit count combined numbers such as `5+6`.

## Images

- **A save no longer drops an image that fails its check.** Saving a message,
  series or teacher whose image failed validation removed the image, even
  when the save only fixed a typo in the title. The image is now kept, with a
  warning. A new image that fails is still refused, and the record keeps the
  one it had.
- **Fix Image File Names, in Image Tools.** Most of those images were JPEG
  files named `.png`: thumbnails that Proclaim made before 10.1. The new panel
  renames each to its real type, and updates the messages, series, teachers,
  podcasts and locations that use it.
- **Save as Copy keeps the original's image.** Saving a copy of a record with
  an image used to delete the original's image file. Only a file just
  uploaded to Proclaim's image folders is moved now. Anything else is copied
  and left in place.

## Media files and servers

- **YouTube media files get their duration** from **Sync from YouTube**, from
  a new **Fill missing durations** button on the Media Files list, and from
  the Platform Stats Sync task. A duration you set by hand is never replaced.
- **A Connection column on the Servers list** shows which credentials each
  server has filled in, never their values.
- **The YouTube server form shows Connected** after a successful OAuth
  connection, instead of "Not Connected".

## AI Assist

- **Set it up from the start.** The setup wizard's AI step asks for the
  provider, the API key, the writing voice, your church's faith tradition and
  the other sources it may cite. A site that updates gets the same step once,
  from a **Set up AI Assist** notice on Proclaim's control panel. The key is
  never shown back, only whether one is saved.
- **A new site gets the setup wizard again.** Every new site starts with the
  install's sample message, and the control panel took that to mean the site
  wasn't new, so it never offered the wizard.
- **Your church's faith:** a faith tradition, the beliefs to keep to, and
  other sources it may cite by name. Picking a tradition fills in its usual
  writings.
- **Your own instructions,** and a **Short** study text option.
- **Chapters fit the video** and follow YouTube's rules. With chapters ticked
  on newer Gemini models, AI Assist no longer fails with "Response was cut
  off".
- **Fetch models works again**, Gemini lists all its models, a new voice takes
  effect at once, and quoted scripture follows the message's Bible version.
- **Simpler setup:** until an API key is entered, only the provider and the
  key show.
