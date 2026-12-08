Proclaim 10.7.12 is a maintenance release. Scripture references keep their
books when a message is saved or copied, and more ways of writing a reference
are recognized. Norwegian sites see Proclaim in Norwegian, and the
translations are repaired: product names, stray quotes and strings that were
never translated. It makes no changes to the database structure, and there is
nothing to do after updating.

## Scripture references

- **Saving a message again** keeps the book of a reference typed in another
  language. Before, a reference such as "Johannes 3:16", typed by a German
  editor, lost its book when an English editor saved the message, and dropped
  out of the book filter, the books landing page and related messages.
- **Save as Copy** keeps those books too. Before, the copy saved such a
  reference without its book.
- **Saving a message no longer deletes a reference stored without its text.**
  An update that moved references out of the old message columns, typically
  one coming from 9.x, left them without text until the next update, and a
  save in between removed them. Those references now get their text when
  they're moved, and the edit form shows any that still lack it.
- **A range of whole chapters**, such as "John 3-4", is recognized as chapters
  3 to 4. Before, the message form saved it without its book, and a
  ScriptureLinks tag written that way didn't link. Bible Brain passages now
  include every chapter of a reference that spans chapters.
- **A book's name on its own**, such as "Psalms", is saved as the whole book.
  Before, the message form saved it without its book, and the CSV import left
  it out.

## Bible book names

Proclaim now bundles CWM Scripture 1.2.26, with library 1.1.31.

- French, Italian, Brazilian Portuguese, Russian, Japanese, Korean and
  Simplified Chinese sites show the Bible book names in their own language.
  They showed the English names before.
- The Czech, German, Spanish, Hungarian, Dutch and Norwegian translations
  correct 40 book names that had been a translated English word, such as
  "work" for Job.
- Norwegian sites show the book names in Norwegian, and references typed with
  Norwegian names are recognized.
- The names used before still work. A reference saved with one, such as
  "Akte 2:1" on a German site, keeps its book when you save the message again.

## Languages

- **Norwegian sites see Proclaim in Norwegian.** The translation shipped under
  the language tag no-NO, but Joomla's Norwegian (Bokmål) pack uses nb-NO, so
  Joomla never loaded it. The update removes the old no-NO copies.
- **More of Proclaim is translated on every site.** The Schema.org, Web
  Services and ScriptureLinks plugins install their Czech, German, Spanish,
  Hungarian, Dutch and Norwegian translations, and Extensions: Manage shows
  the package's name and description in those languages. All of them showed
  English before.
- **Translations call Proclaim by its name.** Machine translation had renamed
  it in over 300 places, for example "CWM-Proclamar" in Spanish and "Aufgaben -
  Verkündet" for the task plugin in German. ScriptureLinks keeps its name the
  same way.
- **Other products keep their names**, such as Apple Podcasts, Podcast Index,
  TuneIn and Sermon Speaker. The Spanish podcast settings had told admins to
  register at "pódcastindex.org", a domain that doesn't exist.
- **"Series" is no longer "Theme".** Translations showed the English word
  "Theme" in place of the series word, such as German "Link to Theme"; 54 of
  those strings are now translated for the first time.
- **No stray quotes.** Several translated labels showed quotes and a translated
  note, such as `"Nastavit oprávnění" ; recenze`, and the English Upload button
  showed an opening quote.

## Other fixes

- **The warning on sites that still have 9.x data** links to the Admin Center
  again. The link led nowhere in every language but German.
- **The task plugin** is now called "Task - Proclaim", as Joomla's own task
  plugins are named. It was "Tasks - Proclaims".

## Translations

The repaired Czech, German, Spanish, Hungarian, Dutch and Norwegian strings
are careful translations rather than a native speaker's, and corrections are
welcome. Later translation updates keep product names as written.
