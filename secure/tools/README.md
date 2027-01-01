# QuickSite deployer tools

Scripts the operator runs on the server itself, from a shell. Each one acts on the
whole installation rather than on one project, so it is neither a command nor a
panel page: no account can be given the right to run it, and having shell access
to the server is what authorises it. Each one refuses to run from a web request.

None of them asks a question while it runs. **Who runs one depends on what it writes**
(the installation's `README.md`, *Linux servers: who owns the files*):

- `session-sweep`, `log-prune` and `cache-prune` tidy what the engine writes, in its data
  folders: run them as the account PHP runs as (`www-data` on Debian and Ubuntu), from its
  crontab (`sudo crontab -u www-data -e`). As root they refuse, and print the command to
  type: a file root left there, a lock for one, is one that account could not open.
- `template-previews` and `template-from-project` write in the code, the site templates and
  their previews, which are the code owner's. They also run PHP: QuickSite's own, and, for the
  second, the project's settings and routes, which the account PHP runs as can write. So on a
  server whose code and data are two accounts' they refuse: run them on a clone whose files are
  all yours, with a copy of the project, and bring the template to the server with an update.
  `template-previews --check` runs nothing and is refused to nobody.

On Windows, and wherever one account owns everything, that account runs them all.

---

## `tools.php` — the list, and one way in

### What it does

Run with nothing after it, the launcher lists every tool in this folder, with one
line saying what each does and how to run it. Given a tool's name, it runs that
tool with the options that follow, and ends with the tool's own exit code.

A tool is listed by reading the start of its file, never by running it: its header
names it, says what it does in one line, and gives its options (see *Adding a tool*
below). Each tool also runs on its own, by its file's name, which is what a cron
line names.

### How to run it

From the installation's root folder:

```bash
php secure/tools/tools.php                          # list every tool
php secure/tools/tools.php log-prune --dry-run      # run one, with its options
php secure/tools/tools.php cache-prune --help       # a tool's own help
```

If the `secure` folder was renamed at setup, use its new name. On Windows with
WAMP, call WAMP's PHP:

```bash
C:\wamp64\bin\php\php8.4.27\php.exe secure\tools\tools.php
```

The tool runs in a process of its own, started with the same PHP as the launcher.
A setting given to that PHP on its command line (`-d …`) does not reach the tool,
which reads its `php.ini` as PHP always does.

### What it prints

```
QuickSite deployer tools

  cache-prune            Remove what the three caches already ignore, each by its own rule
                         php secure/tools/tools.php cache-prune [--dry-run] [--quiet]

  log-prune              Remove the logs' days past their age, stray locks and vanished projects' logs
                         php secure/tools/tools.php log-prune [--dry-run] [--quiet] [--days=N] [--security-days=N]
  …
```

Exit code: the tool's own; `1` when the launcher refused (a web request, an
unknown tool, a tool it could not start); `0` for the list.

### Adding a tool

A tool joins the list by being a `.php` file in this folder whose header, its first
comment, holds three lines:

```php
/**
 * my-tool.php — what it does, for whoever reads the file.
 *
 * @qs-tool   my-tool
 * @qs-line   One line saying what it does
 * @qs-usage  [--dry-run] [--quiet]
 */
```

- `@qs-tool` is its name, which is its file's name without `.php`;
- `@qs-line` is what the list shows beside the name;
- `@qs-usage` is its options, as they follow its name (empty for a tool with none).

A file without the three lines is not listed and cannot be run through the
launcher. The tools share `lib/cli.php`: the refusal of a web request, the options,
the report, and the way a file is removed from a store under the store's own lock.
Give a new tool its section in this file.

---

## `session-sweep.php` — tidy the session stores

### What it does

It sweeps four stores, each by its own rule.

**The panel's sessions.** With the shipped example of the user interface, every
sign-in leaves a small session file in `secure/data/user-examples/sessions/`. A
session stops being accepted once it is unused past its idle limit
(`session_idle_minutes`, one day by default) or older than its lifetime
(`session_lifetime_hours`, 30 days by default), and so does every session of an
account that is gone, or that has since signed out everywhere or changed its
password; its file stays until something removes it. The sweep removes the files of the sessions the example
already refuses, and nothing else: a session that still lives is never removed. The
settings are the example's (`secure/user-examples/settings/accounts.php.example`,
each replaced by `secure/user/settings/accounts.php` when it gives one). An
installation that runs its own implementation (`secure/user/implementation.php`)
keeps its own sessions: the sweep reads and touches nothing of them, and says so.

**The agents people connected** to their accounts, programs that call the API for them
(`ARCHITECTURE.md` §3, *Agents*), which the same example keeps in
`secure/data/user-examples/agents/`, one file a person. One that has ended stays there
thirty days, so that its person can read how it ended and connect it again; the sweep
takes out the older ones, and those of an account that is gone. One that lives, or waits
to be connected, is never touched. Nothing depends on it: an agent that has ended is
refused whether the sweep has run or not.

**The visitors' sessions** of the sites previewed on the installation, in
`secure/tmp/visitor-sessions/`: a file not written for thirty days goes.

**The passes to the previews**, in `secure/tmp/preview-passes/`: a person's, on an
installation that declares its hosts (`secure/management/config/hosts.php`), and an
agent's, on every installation (`ARCHITECTURE.md` §7, *The pages an agent reads*). A pass
past its end goes, a ticket past its minute, the marks and digests kept beside them once
they serve no more, and what a stopped request left half written. QuickSite also does this
by itself, for one ticket spent in twenty and at an agent's first call.

### When you need it

**On a server that is not PHP-FPM (Apache's `mod_php`, for one), schedule it** (*On a
schedule*, below): a sign-in there cannot sweep without delaying its answer, so it
does not, and nothing else removes the files of the sessions the example already refuses.

Under PHP-FPM, usually never. One sign-in in ten (`sweep_one_in` in the example's settings) also
sweeps the panel's sessions, once that sign-in has its answer. Run it yourself when:

- nobody signs in on the installation for a long while;
- you want it done now, or want to see what it would remove.

### How to run it

From the installation's root folder:

```bash
php secure/tools/session-sweep.php             # sweep now
php secure/tools/session-sweep.php --dry-run   # show what would go; remove and change nothing
php secure/tools/session-sweep.php --quiet     # print nothing (for cron)
php secure/tools/session-sweep.php --help
```

If the `secure` folder was renamed at setup, use its new name. On Windows with
WAMP, call WAMP's PHP, a patched release of its branch (`README.md`,
*Requirements*):

```bash
C:\wamp64\bin\php\php8.4.27\php.exe secure\tools\session-sweep.php --dry-run
```

### What it prints

```
QuickSite session sweep (dry run)
  panel      8 session files in <secure>/data/user-examples/sessions
             would remove 3 (past a limit, of an account gone, or of a generation passed)
  visitors   2 session files in <secure>/tmp/visitor-sessions
             would remove 0 (not written for 30 days)
  previews   5 passes or tickets in <secure>/tmp/preview-passes
             would remove 2 (past their time, or left half written)
```

A line pair per store: how many files it holds, then how many went (or would go)
and by which rule. A store that does not exist yet is said so in one line.

### Large stores

The example removes at most 1,000 sessions in one pass; a sweep runs passes until
one removes fewer, so one run clears the store. A dry run counts one pass, and says
*or more* when it reached that number. A session a request renews while the sweep
runs is judged again before its file goes, and stays.

### On a schedule

Needed where the server is not PHP-FPM, optional under it. In the crontab of the account
PHP runs as, once an hour:

```bash
0 * * * * php /path/to/secure/tools/session-sweep.php --quiet
```

Exit code: `0` when it swept or had nothing to do; `1` when it refused to run (from
a web request, or as root), or a store could not be swept (a file it could not remove; for the
panel's sessions, PHP's error log says which file stopped it).

---

## `template-previews.php` — build the templates' previews

### What it does

*Start from a template* offers each site template of `secure/admin/workflows/templates/`
with a **Preview** button. What that button shows is built by this tool: for each
template, the pages QuickSite's own build answers for it, in every language the
template is written in, in its light theme and in its dark theme when it has one.
They are kept as static files under `public/admin/assets/template-previews/`. A
template's photos are kept once for its two themes, byte for byte.

A data resolver reads its whole JSON response from the template's `previewSamples`
map, keyed by route and zero-based resolver slot. Use only public synthetic examples
of the fields the page selects. The scratch build supplies those values before
fetching, and a real fetch attempt fails the run. A missing sample draws no entries
and adds a note in the preview dialog. A change to a sample or the provider makes
the preview stale.

A preview holds the template's own pages and nothing else. A link that leads out of
it (a booking page, a call, a letter, a page the preview does not hold) is switched
off in the preview's copy, and a press on it makes the panel say that the link works
on a real site. The site a run makes keeps its links. A page whose tags carry an
attribute only the site's runtime serves (a search field's event handler, a binding)
is left out of the preview, since a preview runs none of the site's scripts; a link to
it is then one that leads out. A template whose home page needs the runtime gets no
preview. A preview holds what its visitor can reach: a page no kept page leads to,
following the links from the home page, is left out too.

It touches no account and no project of the installation. It copies QuickSite's own
files to a temporary folder (the starter project without the keys it may hold), serves
that copy with PHP's built-in server on a free local port, runs each template there as
the panel runs it, builds it, fetches every page, and removes the copy. The write rate
(`quota.php`) is off in that copy alone, as one account there runs every template: your
installation's limits stay as they are.

### When you need it

- you changed a template's file, or added one: its card shows no **Preview** button
  until its preview is built again;
- you replaced one of a template's photos (`secure/admin/workflows/templates/photos/`):
  a preview records each photo it shows, and one whose photo changed is stale;
- you are releasing a version: a preview records which engine built it, and one built
  by another engine is stale even when no template changed. The engine, here, is the
  engine's source folder, every command file, the example implementation of the user
  interface, the workflows a template's run goes through, and this tool: a change to
  any of them makes every preview stale.

A preview is never built by the panel: opening a page does not start a build.

### How to run it

From the installation's root folder:

```bash
php secure/tools/template-previews.php            # build the previews that are stale or missing
php secure/tools/template-previews.php --all      # build every preview again
php secure/tools/template-previews.php --check    # build nothing; say which are stale
php secure/tools/template-previews.php --help
```

If the `secure` folder was renamed at setup, use its new name. It needs PHP's command
line, with `proc_open` and `allow_url_fopen` available, and nothing else.

### What it prints

```
QuickSite template previews
  fresh      landing-page
  stale      starter-business: its template changed
  built      starter-business, light: 26 steps, 8 pages in en, fr
  built      starter-business, dark: 26 steps, 8 pages in en, fr
Every preview is fresh.
```

A template with pages left out says so on its line: `built      quicksite, light: 142
steps, 12 pages in en, fr; left out, as they need the site's runtime: docs/commands, …;
left out, as no kept page leads to them: 27 pages`.

- **fresh**: built from this template's file, by this engine;
- **stale**: *it has no preview*, *its template changed*, *it was built by another
  engine*, *a photo of it changed*, *a file of it is missing*, or *its template is gone*
  (the preview is then removed);
- **refused**: the template breaks the rule of the three views (see
  `docs/WORKFLOW_SYSTEM.md`, *Site templates*): its stylesheet names a width other than
  `(max-width: 64rem)` and `(max-width: 40rem)`, holds a second block of either, puts the
  phone's before the tablet's, or a rule after them; or the stylesheet the template's run
  made breaks the same rule (*the stylesheet its run made: …*), read once the run is built.
  No preview is built for it, and its previous preview is kept;
- **built**: one line per theme.

A build that fails replaces nothing: the previous preview stays as it was.

Exit code: `0` when every preview is fresh; `1` when it refused to run, a build
failed, `--check` found a stale preview, or a template was refused.

---

## `template-from-project.php` — a site template from a project

### What it does

It writes a site template from a project, so that *Start from a template* makes that
site again on any project. QuickSite's own website is kept that way: the QuickSite
template (`secure/admin/workflows/templates/quicksite.json`) is written by this tool
from the project that holds the site, and the starter project is that template's
output.

It reads the project's own files and never writes them: its settings, its addresses,
every page, component, menu and footer, its words in each language, its stylesheet,
its pictures with their alt keys, its privacy settings. It writes the template, every
structure and word list as the template's data, and copies the pictures into
`secure/admin/workflows/templates/photos/` under their own names (a picture of the
template's that the project no longer holds is removed; another template's never).
The template's head (its icon, its name's key, its kind) is kept from the file when
there is one.

The tool writes installation-help and anonymous server-callable public GET
resolvers after the routes and any required API definitions. It drops a help
resolver's deployment binding and its registry entry so **Start from a template**
can ask for the installation address when a site is built for another server.
The tool refuses credentials, custom headers, a fixed query in an endpoint's
path (a key can sit there: give its values as the resolver's inputs), private
samples and unsupported sources. Author public gallery samples separately in
the template's head.

A site made from a template is someone else's, so the template leaves out what says
who runs this one: the operator, the servers' logs, the supervisory authority, and the
operator's own servers as their own (a copy declares them third parties). With
`--deployment=<file>`, those settings are written to that file as a step list in a
template's shape, for the site itself to run after the template.

It refuses, writing nothing, a project holding something no step of a template makes:
a file among its media that is not a recorded picture, aliases, an unsupported API, a layout per
route, a consent layer, declared collected data, a setting of `config.php` no command
writes, a snippet of its own, a data or config file it does not know; a picture whose
name is not a template photo's (lowercase letters, digits and hyphens, led by the
template's id); a structure or a word holding `$if`, `$each` or a starting word, which
a run would read as its own.

### When you need it

- the site a template is made from changed: run it, then `template-previews.php`, then
  refresh the starter when the template is the QuickSite template (`MAINTAINING.md`
  says how);
- before a release: `--check` says whether the template is still what the project
  gives.

### How to run it

From the installation's root folder:

```bash
php secure/tools/template-from-project.php <project-id> <template-id>          # write the template and its photos
php secure/tools/template-from-project.php <project-id> <template-id> --check  # write nothing; is it current?
php secure/tools/template-from-project.php <project-id> <template-id> --deployment=<file>
php secure/tools/template-from-project.php <project-id> <template-id> --from=<projects folder>
php secure/tools/template-from-project.php --help
```

`--from` reads the project from another installation's projects folder. If the
`secure` folder was renamed at setup, use its new name.

### What it prints

```
QuickSite — template quicksite from project <project-id>
  photo        quicksite-logo.svg
  written      129 steps (addRoute 35, uploadAsset 30, …), 30 pictures, 1541584 bytes
  deployment   5 steps
```

- **photo**: a picture copied, new or changed; **removed**: a picture of the template's
  the project no longer holds;
- **no record**: a picture with no record in `photos.json`, which says where it comes
  from and its terms: add it;
- with `--check`, **current** or one **not current** line per reason.

Exit code: `0` when written, or `--check` found everything current; `1` when it
refused; `2` when a picture has no record, or `--check` found the template or a photo
not current.

---

## `log-prune.php` — remove the logs' old days

### What it does

QuickSite writes one file per day to each of its logs under `secure/logs/`: the
command log of each project (`p/<project>/`), the log of the commands that target
no project (`_global/`), and the security trail (`_security/`), each day file with
a small `.lock` file beside it. Nothing else removes them. The prune removes:

- command log days older than 90 days, in every project's folder and in `_global`;
- security trail days older than 365 days;
- a `.lock` file left without its day file;
- the log folder of a project that no longer exists (deleting a project removes its
  own; one is left where a project's folder was removed by hand). A project
  folder set aside during deletion still counts as present.

Both ages are options. A file dated today, yesterday or tomorrow is never touched,
and neither is a project's folder holding one: the web server's PHP may date its
files in another time zone than the command line's. A day file a writer is using is
left for the next run, and so is anything else in the folders.

### When you need it

Whenever the logs grow past what you want to keep: once a day from cron is plenty.
A project's owner can still clear their own project's history from the panel; this
removes every project's old days at once, and the days of `_global` and the security
trail, which no command reaches.

Keep a copy elsewhere first if your retention policy asks for longer than the ages
you choose.

### How to run it

From the installation's root folder:

```bash
php secure/tools/log-prune.php                       # remove now
php secure/tools/log-prune.php --dry-run             # list what would go; remove nothing
php secure/tools/log-prune.php --quiet               # print nothing (for cron)
php secure/tools/log-prune.php --days=30             # the command log's age, in days (90 by default)
php secure/tools/log-prune.php --security-days=180   # the security trail's age, in days (365 by default)
php secure/tools/log-prune.php --help
```

On Windows with WAMP:

```bash
C:\wamp64\bin\php\php8.4.27\php.exe secure\tools\log-prune.php --dry-run
```

### What it prints

```
QuickSite log prune (dry run)
  engine       /var/www/site/secure
  would remove logs/_global/commands_2026-07-25.jsonl  (older than 90 days)
  would remove logs/_global/commands_2026-07-26.jsonl.lock  (a lock without its day file)
  would remove logs/p/old-site  (the log of a project that no longer exists, 4 files)
  examined     212
  would remove 3 (18.2 KB)
  kept         209 (209 within their age)
```

A line per day file, lock or folder that goes; then what was kept, and why. A file
a writer held is listed as **in use**: the next run takes it. A **link, left** is a
link (a symlink, or a Windows junction) found where a log folder or a day file
should be: it is never followed, and nothing it leads to is touched.

### On a schedule (optional)

In the crontab of the account PHP runs as, once a day:

```bash
30 3 * * * php /path/to/secure/tools/log-prune.php --quiet
```

Exit code: `0` when it ran (with nothing to do, or files in use left for the next
run); `1` when it refused to run (a web request, root, an unknown option, a bad number);
`2` when it left something that needs a look, each listed: a file it could not
remove, or a link.

---

## `cache-prune.php` — remove what the caches already ignore

### What it does

QuickSite keeps three caches under `secure/cache/`. Each one already ignores an
entry once it is past its use, but keeps its file. The prune removes, from each,
what that cache ignores, by that cache's own rule:

- `rate/`: an account's write-rate file (and its lock) once every window it counts is
  over. A file whose window is still open stays; so does one that counts what an agent of
  the account has changed, until 400 days after that agent's last change, since removing it
  would give the agent its number of changes again. What a writer that was stopped left half
  written beside such a file goes too;
- `resolver/`: in each project's own folder, a data-resolver response expired for at
  least 30 days; and the whole folder of a project that no longer exists;
- `space/`: a project's measured disk size past its expiry, and the measurement of a
  project that no longer exists. Where a person's storage is limited, the check before
  a small edit still reads an expired size; without it, that check measures the project.

There is no age to choose: what goes is what the cache would not use. A file a
writer is using at that moment is left for the next run. A file a cache's rule
cannot judge (one that is not what that cache writes) is listed and left; the
`cleanResolverCache` command, which an author runs, deletes a malformed resolver
entry of their project itself. Its housekeeping mode keeps the same 30-day window. An
explicit endpoint, API, timestamp or all-entry clear can remove an expired copy sooner.

### When you need it

When the cache folders hold many files: an installation with many accounts or many
pages served from a data resolver. Once a day from cron keeps them small; the caches
work the same with or without it.

### How to run it

From the installation's root folder:

```bash
php secure/tools/cache-prune.php              # remove now
php secure/tools/cache-prune.php --dry-run    # list what would go; remove nothing
php secure/tools/cache-prune.php --quiet      # print nothing (for cron)
php secure/tools/cache-prune.php --help
```

On Windows with WAMP:

```bash
C:\wamp64\bin\php\php8.4.27\php.exe secure\tools\cache-prune.php --dry-run
```

### What it prints

```
QuickSite cache prune (dry run)
  engine       /var/www/site/secure
  would remove cache/rate/3f1c…e9a0.json  (its windows are over)
  would remove cache/space/old-site.json  (its project is gone)
  examined     7
  would remove 2 (355 B)
  kept         5 (2 with a window still open, or an agent's count; 3 not expired)
```

A file name in `rate/` is a hash of an account's id: the account itself is never
named. **in use**, **could not judge** and **link, left** are listed
as for `log-prune`.

### On a schedule (optional)

In the crontab of the account PHP runs as, once a day:

```bash
45 3 * * * php /path/to/secure/tools/cache-prune.php --quiet
```

Exit code: `0` when it ran; `1` when it refused to run; `2` when it left something
that needs a look, each listed: a file it could not read or judge, a file it could
not remove, or a link.

---

## What is not here, and why

Every other store keeps itself small, so no tool prunes it:

- **the sign-in and registration limits** of the shipped example of the user
  interface (`secure/data/user-examples/`): one file each, pruned of what has
  expired on every write;
- **who belongs to each project**, in the same folder: a file a project and a file a
  person, which keep in line by themselves. To correct one by hand, see *Who belongs
  to a project* in `docs/PROJECT_STRUCTURE.md`;
- **builds**: one per project, replaced by the next build;
- **exports**: a project keeps its last five; the next export removes the oldest;
- **backups**: each backup removes the oldest beyond the number it is told to keep
  (`max_backups`, five by default);
- **sessions**: `session-sweep.php`, above, which a sign-in also runs now and then;
- **the passes to the previews**, a person's and an agent's: the same tool, whose work one
  ticket spent in twenty does too.
