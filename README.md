Module for webtrees genealogy software: Event Reminders.
===============================================================

[![Latest Release](https://img.shields.io/github/release/elysch/webtrees-mitalteli-reminders.svg)][1]
[![webtrees major version](https://img.shields.io/badge/webtrees-v2.0.x-green)][2]
[![webtrees major version](https://img.shields.io/badge/webtrees-v2.1.x-green)][2]
[![webtrees major version](https://img.shields.io/badge/webtrees-v2.2.x-green)][2]
[![webtrees major version](https://img.shields.io/badge/webtrees-v2.3.x-green)][2]
[![Downloads](https://img.shields.io/github/downloads/elysch/webtrees-mitalteli-reminders/total.svg)]()
[![image](https://img.shields.io/github/downloads/elysch/webtrees-mitalteli-reminders/latest/total)][1]

[![paypal](https://www.paypalobjects.com/en_US/i/btn/btn_donateCC_LG.gif)](https://www.paypal.com/donate/?business=EU37HN97QD9EU&no_recurring=0&currency_code=MXN)


Description
------------

A custom [webtrees](https://webtrees.net) 2.x module that emails family members a
personalised digest of **upcoming events** among their relatives (birthdays and,
optionally, wedding anniversaries), and adds a relationship-aware panel to every
individual's page.

This is a fork from https://github.com/jbh4x82/wt_reminders

The module is listed as **⛮ Event reminders** (the ⛮ prefix, U+26EE, keeps it sorted
next to the author's other modules in the module list).
## What it does

- **Daily event digest by email.** A token-guarded cron endpoint builds, for
  each subscriber, a digest of the events coming up in their chosen window
  (**0 days = the same day only**, up to 7 days) and emails it to them — localised
  to each subscriber's own webtrees language.
- **Birthdays and wedding anniversaries.** Birthdays are always included. Each
  member can also tick **Include wedding anniversaries**: a marriage is listed
  when at least one of the spouses is within the member's distance limit (and not
  only deceased people, unless the member includes deceased people). A member's
  own birthday and own wedding anniversary are never listed.
- **Relationship-aware.** Every event in the digest is annotated with **how
  that person is related to the subscriber** (e.g. *"daughter"*, *"first
  cousin"*), resolved with webtrees' relationship engine.
- **Distance filter + follow specific people.** Each subscriber chooses how
  closely related someone must be to appear, and can also **follow** specific
  individuals by name — whose birthdays then always appear, regardless of the
  distance filter. Each followed person can also have **their own "days ahead"**
  (0 = same day, up to 7) that replaces the general one for that person; "Use my
  default" follows the general setting. (Following applies to birthdays only.)
- **Upcoming events list.** The member's page lists the events of the next month
  that the digest would mention. Each entry shows the person, then the **date of
  the original event** (birth or marriage date), then the relationship.
- **Individual-page panel.** Via `ModuleSidebarInterface`, every person's page
  gains a card showing the viewer's **relationship to that person** plus a
  one-click **"remind me of this birthday"** follow toggle.
- **Self-service settings + sensible auto-subscribe.** A per-user settings page;
  a member who has never visited it is auto-subscribed with safe defaults
  (never clobbering an existing subscriber's preferences).

The interface strings are shipped in Catalan, Dutch, French, German, Italian and
Spanish (`resources/lang/<language>.php`, one file per language).

Requirements
---------------

- webtrees 2.0, 2.1, 2.2 (2.2.6 or newer recommended) or the 2.3 development line.
- PHP 7.4 or newer. webtrees 2.0.x also runs on PHP 7.1 – 7.3, but this module does
  not: on those versions it stays unloaded and shows a message instead of failing.
  (webtrees 2.1 needs PHP 7.4+, 2.2 needs PHP 8.2+ and 2.3 needs PHP 8.3+ anyway.)

What differs between the webtrees versions is handled inside the module, so the same
files run everywhere:

| | 2.0 | 2.1 | 2.2 | 2.3 |
|---|---|---|---|---|
| Database layer | Illuminate | Illuminate | Illuminate | fisharebest/database |
| Relationship names | `Functions::getRelationship*` | `RelationshipService` | `RelationshipService` | `RelationshipService` |
| Services / request values | `app()`, request attributes | `app()`, `Validator` | `Registry::container()`, `Validator` | same as 2.2 |

(`src/MitalteliRemindersCompat.php` holds the differences; the only files that need PHP 8,
`MitalteliRemindersModernDb.php` and `MitalteliRemindersSchemaModern.php`, are loaded on
webtrees 2.3 only.)

## Self-tests

Administrators get a discreet **Self-tests** link at the bottom of the module's preferences page. It opens a page
that lists every test of the module (about 120, in 14 groups) with **Run all tests**, **Run failed tests**, **Run group**
and a **Run** button per test, and a way back to the preferences. Each test is a separate request, so a slow or crashing test cannot
take the others with it, and **Stop** ends a long run after the current test.

* **Nothing is changed.** Tests that write (subscriptions, followed people, preferences, log lines) run inside a database
  transaction that is always rolled back, with made-up identifiers that start with `ZZT`. The real subscriptions are never touched,
  and no e-mail is ever sent.
* **A test is skipped** when the site has nothing to try it on (no family tree, no person, no cron token yet).
* **What is covered:** the input rules (XREFs, e-mail addresses, tokens, limits, text cleaning, the recipient list), the
  webtrees-version layer and the date arithmetic (leap days, year ends, time zones, daylight saving), theme detection and every
  icon stylesheet (balanced CSS, valid embedded SVG, no outside requests), the database layer and the schema (idempotent writes, LIKE
  wildcards, SQL in values, rollback), subscriptions and followed people, the sidebar settings, the cron endpoint (missing, wrong or
  malformed tokens, bad actions and XREFs, log-line forging), URL building, the relationship search (limits, symmetry, speed),
  the digest and upcoming events, the e-mail template (HTML escaping) and the translation files (placeholders, markup).
* The test code is only loaded when the page is opened or a test is run.

Writing a test: add it to the `cases()` list of a group in `src/Tests/` (an id such as `rules.xref.valid`, a title and a function that
receives the context with `true()`, `same()`, `throws()`, `skip()` and `sandbox()`); it appears on the page by itself.

## Icons that follow the theme

The module has its own icons: the top-menu entry, the birthday cake and wedding rings in the
upcoming-events list and in the individual-page panel, the follow bell (on / off) and the settings gear.
They are drawn the way the theme that is active for the visitor draws its own icons, and change when the
theme changes (no setting needed):

| Theme | Menu entry | Inside the pages |
|---|---|---|
| webtrees | 50 px glossy artwork, above the label (like the theme's own) | coloured artwork |
| Rural | 35 px parchment/bronze artwork | coloured artwork |
| Colors | 40 px flat artwork | coloured artwork |
| Clouds | 22 px, on the theme's blue framed tile | the same tiles |
| Xenea | 28 px, on the theme's grey bevelled tile | the same tiles |
| Primer | Font Awesome bell, 16 px, in the theme's muted colour | Font Awesome glyphs |
| ArgonLight | Font Awesome bell, 1em, white like the other items | Font Awesome glyphs |
| Farbwelten (all four palettes) | 20 px outline icon in the palette's accent colour, like its own menu icons | outline icons in the same stroke style |
| EasyTree (JustLight) | none (the theme has no menu icons) | Font Awesome glyphs |
| jp-theme-colors | like Colors (the theme is built on it), above the label as the theme lays out its menu | coloured artwork |
| K-Theme | 30 px Font Awesome bell above the label, like its own items, in the link colour | Font Awesome glyphs |
| Svajana | Font Awesome bell before the label, following the theme's colours (header, sticky header, hover, mobile menu) | Font Awesome glyphs |
| Fab, Minimal and any other theme | none (these themes have no menu icons) | Font Awesome glyphs |

The theme is recognised by its module/class name, so it does not matter in which folder it was installed, and a theme
derived from a core theme gets that theme's icons. The stylesheet (`resources/css/icons-<style>.css`) is added to the page
head only for signed-in members, who are the only ones who see the menu entry and the panels. If it cannot be loaded, the
pages show an emoji (🎂 💍 🔔 🔕 ⚙) in place of each icon.

To support another theme: add its word to `KEYWORDS` in `src/MitalteliRemindersTheme.php`, describe its look in
`tools/build-icons.py` and run `python3 tools/build-icons.py` (it regenerates the stylesheets; Python is not needed on the server).

Credits: the glyph styles (Primer, ArgonLight, K-Theme, EasyTree, Svajana and the generic one) use [Font Awesome Free](https://fontawesome.com/license/free) 6.5 icons (bell, bell-slash,
cake-candles, gear; icons CC BY 4.0), shown through a CSS mask. The two-ring wedding glyph, the outline icons of the Farbwelten style and all the coloured artwork are original.

The module registers no routes of its own: every page is a *module action* served
by webtrees' built-in module route (`/module/_mitalteli-reminders_/<Action>[/<tree>]`),
the part of the routing API that is the same in every supported webtrees version.

Installation & upgrading
------------------------

1. Copy this folder into your webtrees `modules_v4/` directory (e.g.
   `modules_v4/mitalteli-reminders/`).
2. Enable the module in the webtrees control panel.
3. The module self-creates (and upgrades) its two tables on first use:

   | Table | Purpose |
   |---|---|
   | `mitalteli_reminders_subs` | one row per subscriber: `gedid` (XREF), `days_ahead`, `max_distance`, `include_deceased`, `include_marriages` |
   | `mitalteli_reminders_follows` | followed birthdays: `(gedid, target, days_ahead)` (`days_ahead` NULL = the member's general setting) |

   (Table names are shown without webtrees' table prefix.)

   webtrees 2.3 replaced the Illuminate database layer with `fisharebest/database`, which
   only accepts table and index names of up to 31 characters. The subscriptions table of
   earlier releases on webtrees 2.2 was called `mitalteli_reminders_subscriptions` (33
   characters), so **every webtrees version now uses `mitalteli_reminders_subs`**. If the
   old-named table is found, it is migrated automatically — see the next section.

Migrating the old table name (automatic) and its journal
---------------------------------------------------------

The first time the module runs after being updated (and again whenever the module
settings are saved), if the table `mitalteli_reminders_subscriptions` exists, the module:

1. creates the new tables if they are missing;
2. reads the rows of the old table and writes **a backup of them** to
   `data/mitalteli-reminders/migration-<UTC date>-<random>.json` (inside webtrees' data
   folder, with an extra `.htaccess`; it only holds subscriber XREFs and numeric settings —
   no e-mail addresses, names or tokens). **If the backup cannot be written, nothing is
   copied or dropped**: the module keeps working on the old table, an error is written to
   webtrees' log and the migration is tried again on a later request;
3. copies the rows into `mitalteli_reminders_subs`, all or none (one database
   transaction). A subscriber that the new table already has is **not overwritten**; the
   old values stay in the backup. If an earlier release had already copied the rows once
   (webtrees 2.2 → 2.3), the copy is skipped so that subscriptions removed since then do
   not come back;
4. checks that every old subscriber is in the new table;
5. drops `mitalteli_reminders_subscriptions`. If the database account is not allowed to
   drop tables, the old table is left in place (unused) and the problem is logged; nothing
   is lost.

The **journal** of what was done is the same JSON file (`events`: timestamped steps, row
counts, conflicts, errors, plus module/webtrees versions) and, as a one-line summary, the
*Control panel → Website logs* (configuration entry, or error entry if something failed).
`mitalteli_reminders_follows` keeps its name; it is not renamed or moved.

### Reverting the table-name migration

Only needed if you want to go back to a release that uses `mitalteli_reminders_subscriptions`
(webtrees 2.0 – 2.2). On webtrees 2.3 the older releases already used
`mitalteli_reminders_subs`, so there is nothing to revert there: just install the older
release.

1. Make a database backup first.
2. Put the older release of the module in `modules_v4/mitalteli-reminders/` (this release
   would migrate the table again as soon as it finds the old name).
3. Recreate the old table (MySQL/MariaDB; replace `wt_` by your table prefix and use the
   character set/collation of your other webtrees tables, see
   `SHOW TABLE STATUS LIKE 'wt_individuals'`). If the older release has already created
   the table, skip this step:

   ```sql
   CREATE TABLE wt_mitalteli_reminders_subscriptions (
       id                INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
       gedid             VARCHAR(20) NOT NULL,
       days_ahead        INT NOT NULL DEFAULT 1,
       max_distance      INT NOT NULL DEFAULT 0,
       include_deceased  TINYINT(1) NOT NULL DEFAULT 0,
       include_marriages TINYINT(1) NOT NULL DEFAULT 0,
       created           TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
       UNIQUE KEY wt_mitalteli_reminders_subscriptions_gedid_unique (gedid)
   ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
   ```

4. Fill it with the **current** subscriptions (this includes changes made after the
   migration):

   ```sql
   INSERT INTO wt_mitalteli_reminders_subscriptions
          (gedid, days_ahead, max_distance, include_deceased, include_marriages, created)
   SELECT gedid, days_ahead, max_distance, include_deceased, include_marriages,
          COALESCE(created, CURRENT_TIMESTAMP)
     FROM wt_mitalteli_reminders_subs;
   ```

   To restore the rows **as they were before the migration** instead, take them from the
   `backup.rows` list of the journal file (`gedid`, `days_ahead`, `max_distance`,
   `include_deceased`, `include_marriages`, `created`) and insert those; the same file is
   the way to rebuild the data if the new table itself is ever lost.
5. Check in webtrees that the subscriptions are there. Then, optionally, drop the new
   table (`DROP TABLE wt_mitalteli_reminders_subs;`) and delete the module's flags so the
   older release re-verifies everything:
   `DELETE FROM wt_site_setting WHERE setting_name IN ('MITALTELI_EVENT_REMINDERS_SCHEMA', 'MITALTELI_EVENT_REMINDERS_COPIED');`

If you later install this release again, the old-named table is found again and migrated
again (a new journal file is written each time).

Module preferences (administration)
-----------------------------------

Edit them under **Control panel → Modules → ⛮ Event reminders** (the wrench icon). They are plain module settings, stored via webtrees' module preferences:

| Setting | Purpose |
|---|---|
| `cron_token` | **required** secret for the cron endpoint — no token ⇒ the endpoint returns 403 |
| `sidebar_mode` | how the panel on individual pages looks: `full` (default), `compact`, `collapsed` or `hidden` |
| `sidebar_user_choice` | `1` (default) lets each member override `sidebar_mode` on their own page |
| `tree` | tree name for the cron endpoint — **leave empty to use the first/only tree** |
| `email_from` | the From address for digest emails (e.g. `reminders@example.org`) |
| `email_from_name` | the From display name (e.g. `Event Reminders`) |
| `email_subject_prefix` | optional brand prefixed to the subject (e.g. your site's name); empty ⇒ just *"Event reminders"* |
| `allow_recipients` | optional CSV of emails; if set, only those addresses receive mail (handy for a first live run). Empty ⇒ all subscribers |

### The cron token

- Leave the token field empty and save: the module generates a random token.
  **A generated token is displayed exactly once**, inside the *Cron configuration
  file* box of the settings page that appears right after saving (a plain
  selectable text box, not a form field). Copy it then.
- The box has a **Copy** button that copies its whole content to the clipboard.
- From then on the box only shows a marker (`<<< PASTE YOUR CRON TOKEN HERE >>>`)
  where the token goes. If you lose the token, tick *Generate a new random token*
  and save; the old token stops working.
- You can also paste your own token (32–128 characters: letters, digits, `-`, `_`);
  it is never displayed back.

Cron
----

The cron endpoint is **POST-only**: the token never appears in a URL (so not in
access logs, browser history or `Referer`). Each subscriber is processed in its
own request, **with that subscriber's own privileges** (their account is
logged in for the duration of that request), so a digest never contains more
than that member can see on the site. Only accounts that are approved and
e-mail-verified are ever used, and the account must be linked to the
subscriber's XREF in the configured tree.

`GET <cron endpoint>` only returns the session's CSRF token (webtrees requires
one on every POST). `POST <cron endpoint>` takes these form fields:

| Field | Meaning |
|---|---|
| `_csrf` | the token returned by the GET (same session cookie) |
| `token` | your `cron_token` |
| `action` | `list` (subscriber XREFs), `run` (one subscriber) or `preview` (their digest as HTML, no mail) |
| `xref` | the subscriber's XREF (`run`, `preview`) |
| `send` | `1` to really send; anything else is a **dry run** (`run`) |
| `lang` | language tag to render the preview in (`preview`) |

`bin/webtrees-reminders-cron.php` does all of this (PHP 7.4+ CLI with the `openssl`
extension; no curl/wget needed), without ever putting a secret on a command line.

### Step 1 — get the two values from the module settings

1. In webtrees open **Control panel → Modules → ⛮ Event reminders** (wrench icon).
2. Copy the value of the **Cron endpoint** field (in Spanish: *Endpoint del cron*).
   It is the value of `CRON_URL`. Do not build the URL by hand.
3. Save the settings with the token field empty (or tick *Generate a new random
   token*) and copy the token from the *Cron configuration file* box. It is shown
   only once. It is the value of `CRON_TOKEN`.

The configuration file (`.conf`) must look like this
(see `bin/webtrees-reminders-cron.conf.example`):

```
CRON_URL="<the value of Cron endpoint>"
CRON_TOKEN="<the token shown once by the module settings>"
```

### Step 2 — Linux / macOS

```
install -m 700 bin/webtrees-reminders-cron.php /usr/local/bin/
install -m 600 bin/webtrees-reminders-cron.conf.example /etc/webtrees-reminders-cron.conf
# edit /etc/webtrees-reminders-cron.conf: paste CRON_URL and CRON_TOKEN
webtrees-reminders-cron.php dry      # builds every digest, sends nothing
webtrees-reminders-cron.php send     # sends
```

The configuration file must be owned by the user that runs the script and have
mode `600` or `400`, otherwise the script refuses to read it. To keep it somewhere
else, set the `WEBTREES_REMINDERS_CONFIG` environment variable.

```
# crontab -e   (every day at 07:00)
0 7 * * * /usr/local/bin/webtrees-reminders-cron.php send
```

### Step 2 — Windows

1. Install PHP 7.4+ for Windows and enable `extension=openssl` in `php.ini`. For
   HTTPS also set `openssl.cafile` to a CA bundle (e.g. `cacert.pem`), otherwise
   the certificate check fails.
2. Copy `bin\webtrees-reminders-cron.php` to a folder such as `C:\webtrees-reminders\`.
3. Create the configuration file `%APPDATA%\webtrees-reminders-cron.conf` (of the
   user that will run the scheduled task) with the two values from step 1, and make
   it private (Command Prompt):

   ```
   icacls "%APPDATA%\webtrees-reminders-cron.conf" /inheritance:r /grant:r "%USERNAME%:R"
   ```

   Windows has no `600` mode, so the script does not check the file mode there.
   Set `WEBTREES_REMINDERS_CONFIG` to keep the file somewhere else.
4. Test it:

   ```
   "C:\php\php.exe" "C:\webtrees-reminders\webtrees-reminders-cron.php" dry
   ```

5. Schedule it every day at 07:00 with Task Scheduler (Command Prompt):

   ```
   schtasks /Create /SC DAILY /ST 07:00 /TN "webtrees-event-reminders" /TR "\"C:\php\php.exe\" \"C:\webtrees-reminders\webtrees-reminders-cron.php\" send"
   ```

### Recommended first run

`dry`; then set `allow_recipients` to your own address and run `send` (it goes
only to you); then clear `allow_recipients`.

### Diagnostics

Whenever a request does not return HTTP 200 the script prints one line to STDERR
with the failing step, the HTTP status and a hint (wrong URL, wrong token,
redirect, server error…), in both `dry` and `send` modes, and exits with status 1.
The token, the CSRF token and the response body are never printed in `send` mode
(cron usually mails that output, and a server error page can leak paths or
versions). In `dry` mode, run by hand, it additionally prints the URL, the
transport error and a sanitised excerpt of the response body.

Licence
-------

GPL-3.0-or-later, matching webtrees.

[1]: https://github.com/elysch/webtrees-mitalteli-reminders/releases/latest
[2]: https://webtrees.net
