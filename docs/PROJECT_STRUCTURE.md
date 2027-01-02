# QuickSite Project Structure

> On-disk layout of a QuickSite installation, with notes on which folders are public, which are private, and which are generated.

## Tree

```
quicksite/
├── public/                       # Web root (Apache DocumentRoot points here)
│   ├── init.php                  # Bootstrap — defines the install-wide path constants
│   ├── .htaccess                 # No fallback — the web root serves real files only
│   ├── p/                        # Per-project live views  (/p/<projectId>/)
│   │   ├── index.php             # Front controller — renders a project from its own folder
│   │   └── .htaccess             # Routes all /p/* to this index.php
│   ├── admin/                    # Admin panel UI (HTML/JS/CSS)
│   │   ├── index.php             # Panel router — pages, auth, rendering
│   │   ├── api/                  # The panel's own JSON endpoint: form options, upload
│   │   │                         #   limits, the signed-in account's storage total
│   │   └── assets/               # The panel's own stylesheets, scripts and images
│   │       ├── images/templates/ #   each site template's picture, shown in its picker
│   │       └── template-previews/ #  each site template's built preview: static pages the
│   │                             #   panel shows in a frame with no access to it; written
│   │                             #   by secure/tools/template-previews.php
│   └── management/               # API entry point
│       ├── index.php             # API router — the account door (/management/account/<name>),
│       │                         #   auth, dispatch, logging
│       └── .htaccess             # Routes all /management/* to this index.php
│
├── secure/                       # Backend (outside web root, not publicly accessible)
│   ├── .htaccess                 # Refuses every request, in case a server's root is set one level too high
│   ├── management/               # API engine (shared across all projects)
│   │   ├── command/              # Command handler files (one per command; see COMMAND_API.md)
│   │   ├── config/               # API configuration
│   │   │   ├── cors.php          # The other sites that may call the API from a browser (gitignored; optional, ABSENT MEANS the shipped cors.php.example as it stands)
│   │   │   ├── categories.php    # Each command's category and scope. TRACKED, not operator config —
│   │   │   │                     #   it is what makes a command global or project-scoped, and what a
│   │   │   │                     #   person is granted: categories, never a command by its name
│   │   │   ├── environment.php   # production | development — SSRF/error gate (gitignored; default production)
│   │   │   ├── hosts.php         # The panel's host and each project's, where the previews have hosts of their own — setup writes it (item 14), or the operator by hand, no command does (gitignored; optional, ABSENT MEANS one address for all)
│   │   │   ├── quota.php         # Per-account limits: upload and write rates, file caps; and the most answers a project's pages keep (gitignored; optional — absent: no upload rate, the shipped values of the others). How much disk a person may keep is in user/settings/accounts.php
│   │   │   ├── console.php       # Is the /admin/command console offered here (optional; ABSENT MEANS OFFERED)
│   │   │   ├── embed-security.php # Is the Embed Security page shown in the panel (optional; ABSENT MEANS SHOWN; hides a page, never the policy)
│   │   │   ├── import-policy.php # Archive import + publish allowlists and archive size limits (gitignored; optional, built-in defaults apply without it)
│   │   │   ├── languages.json    # The installation's language list, {"code": "name"} — the languages a project may start in or add, and their names (gitignored; optional, ABSENT MEANS the shipped languages.json.example is the list)
│   │   │   ├── languages.NOTICE.txt # The Unicode License v3 notice the shipped list's language names are used under (tracked, beside languages.json.example)
│   │   │   ├── default-language.php # The language a new project starts in when none is chosen (gitignored; optional, ABSENT MEANS en)
│   │   │   ├── oauth-providers.json # The OAuth providers every project may sign in with — the operator edits it, no command writes it (gitignored; optional, ABSENT MEANS the shipped oauth-providers.json.example is the list)
│   │   │   ├── supervisory-authorities.json.example # The data protection authorities a privacy page may name, one per country of the European Economic Area, each with its sources (tracked; always read, and no entry is a default)
│   │   │   ├── supervisory-authorities.json # The operator's own entries, each added to the shipped list or replacing the entry of the same id — no command writes either file (gitignored; optional, ABSENT MEANS the shipped list alone)
│   │   │   └── embed-policy.json # Install-wide iframe embed sandbox policy — which hosts a project's <iframe> may embed (gitignored; created from .example by setup, then by hand)
│   │   └── routes.php            # Command whitelist
│   ├── admin/                    # Admin panel backend
│   │   ├── AdminRouter.php       # Admin routing and page rendering
│   │   ├── functions/            # Admin helper functions; the reader the panel draws a
│   │   │                         #   project's files through (projectFiles.php); what the panel
│   │   │                         #   shows of a person's agents (agentAccess.php)
│   │   ├── templates/            # Admin panel page templates
│   │   ├── texts/                # What an agent reads, in English, the same everywhere:
│   │   │                         #   agent-short-text.txt, which a person gives to their
│   │   │                         #   program, and agent-guide.md, which the account door answers it
│   │   ├── translations/         # Admin UI translations
│   │   └── workflows/            # Workflow specs, prompt templates and their schema — the
│   │       │                     #   manual and AI-assisted runs offered on /admin/workflows
│   │       └── templates/        # Site templates, one JSON file each: what Start from a
│   │           │                 #   template's picker lists
│   │           └── photos/       # Their photos, brought into a project by uploadMedia's
│   │                             #   templatePhoto, and photos.json: how each was made
│   ├── src/                      # Shared engine code
│   │   ├── classes/              # Core classes (ApiResponse, JsonToHtmlRenderer,
│   │   │                         #   JsonToPhpCompiler, CssParser, Translator, etc.)
│   │   │   └── user/             #   The user interface: the contract an implementation
│   │   │                         #     keeps, and the engine's one caller of it
│   │   ├── functions/            # Utility functions (auth, paths, logging, etc.);
│   │   │                         #   accountDoor.php answers the account door,
│   │   │                         #   agentGuide.php what an agent reads there,
│   │   │                         #   agentsAtWork.php which agents change a project now,
│   │   │                         #   memberVerbs.php the member commands;
│   │   │                         #   projectDeletion.php deletes projects, for the
│   │   │                         #   command and for the user interface;
│   │   │                         #   projectKeyFiles.php reads and writes a project's
│   │   │                         #   files of keys, apiKeys.php says where an API's key goes
│   │   ├── translations/         # The words QuickSite writes into a site as starting texts,
│   │   │                         #   read by key: one file per language (en.json, fr.json)
│   │   └── runtime/              # What ships to a SITE rather than running the engine
│   │       ├── qs.js             #   the browser runtime, copied into every build
│   │       └── site/index.php    #   a built site's front controller, copied verbatim
│   ├── user-examples/            # The implementation of the user interface an installation
│   │   │                         #   runs as shipped: who calls, and what they may run; the
│   │   │                         #   accounts, their sessions, signing in and registering;
│   │   │                         #   who belongs to each project; what each person selected,
│   │   │                         #   starred and chose of the panel, and the people they
│   │   │                         #   work with; how much each may keep on the disk
│   │   ├── implementation.php    #   Its entry
│   │   ├── classes/              #   Its parts
│   │   └── settings/             #   accounts.php.example: its settings as shipped (session
│   │                             #     limits, registration, sign-in limits, the search for
│   │                             #     people, how much a person may keep), read as defaults;
│   │                             #     roles.php.example: what each role grants, by category,
│   │                             #     read as the lists that apply
│   ├── user/                     # A deployer's own implementation, when there is one: its
│   │                             #   implementation.php runs in place of the example; and
│   │                             #   settings/accounts.php and settings/roles.php, what a
│   │                             #   deployer changes of the shipped one's (gitignored)
│   ├── data/                     # What an implementation writes: data, never PHP
│   │   └── user-examples/        #   the shipped one's (gitignored): accounts.json, sessions/ (one file per
│   │                             #   session), memberships/ (who belongs to each project:
│   │                             #   see below), contacts/ (each person's own list of the
│   │                             #   people they work with, one file each, named by the
│   │                             #   SHA-256 of their user id), agents/ (the programs each
│   │                             #   person connected, one file each, named by the start of
│   │                             #   the same), sign-in-limits.json,
│   │                             #   registration-limits.json, lookup-limits.json,
│   │                             #   setup-key.txt (while no account exists), trail-key.txt,
│   │                             #   each changed under a .lock
│   ├── projects/                 # Project data: one folder per project, named by its id
│   │   └── quicksite/            # The one the download ships: QuickSite's own website, the
│   │       │                     #   QuickSite template's output. It has no roster, so it
│   │       │                     #   belongs to nobody and is served to nobody
│   │       ├── config.php        # Project config (languages, settings)
│   │       ├── config/           # Per-project settings that are not page content:
│   │       │                     #   project.json (the project's name: {"name": "…"}; a project
│   │       │                     #   without one is shown by its id),
│   │       │                     #   route-layout.json, sitemap-config.json
│   │       ├── routes.php        # Public route definitions
│   │       ├── templates/        # Page and component JSON structures
│   │       ├── translate/        # Translation files (en.json, fr.json, etc.)
│   │       ├── data/             # Project data (aliases, media metadata, API endpoints,
│   │       │                     #   state stores, route resolvers (including delivery), page events, the storage
│   │       │                     #   and consent registries, social-preview.json — the
│   │       │                     #   site's and each page's link-preview values, written by
│   │       │                     #   setSocialPreview). Two files here hold secrets, are
│   │       │                     #   readable by the server's own user only, and are
│   │       │                     #   gitignored: oauth-secrets.json, the project's OAuth
│   │       │                     #   keys, and api-keys.json, the keys its APIs ask for,
│   │       │                     #   each with the one server it was saved for. Each keeps
│   │       │                     #   a preview set and a build set, and is written under
│   │       │                     #   a .lock beside it
│   │       ├── public/           # What /p/<projectId>/ serves — the project's own web files
│   │       │   ├── assets/       #   images / font / audio / videos
│   │       │   ├── style/        #   style.css (editable via API)
│   │       │   ├── scripts/      #   generated qs-api-config / qs-enums / qs-route-schema
│   │       │   └── sitemap.txt   #   published sitemap (generated)
│   │       ├── qs_build/         # The project's build (generated, gitignored)
│   │       │   └── <name>/       #   OUTSIDE public/, so no URL reaches it; at most one
│   │       │                     #   build, fetched via downloadBuild. A self-contained
│   │       │                     #   site: <public>/ (front controller, qs-site.php,
│   │       │                     #   .htaccess, style, assets, scripts) beside <secure>/
│   │       │                     #   (precompiled pages, the request-time runtime,
│   │       │                     #   translations, and the project data a served
│   │       │                     #   page reads — resolvers, API registry, consent, the
│   │       │                     #   OAuth providers it uses and their build keys, the
│   │       │                     #   build keys of the APIs its pages call)
│   │       │                     #   A build whose pages read the installation's help
│   │       │                     #   keeps qs-installation.php beside the two, on the
│   │       │                     #   server alone: downloadBuild leaves it out
│   │       ├── snippets/         # Snippets belonging to this project alone
│   │       ├── exports/          # This project's export ZIPs (generated)
│   │       └── backups/          # Project backups (gitignored)
│   ├── snippets/                 # Reusable content snippets (nav, cards, forms, etc.)
│   │   ├── core/                 #   shipped with the engine, read-only
│   │   └── custom/               #   personal libraries — one folder per user
│   │       └── <hash>/           #     that user's own snippets, private to them. The folder
│   │                             #     is named by the SHA-256 of the user id, whatever its
│   │                             #     shape; a folder named otherwise is read by nothing
│   ├── deploy/                   # Apache + nginx vhost examples for the install (the nginx routes
│   │                             #   themselves are written by setup, OUTSIDE this tree, or printed)
│   ├── tools/                    # The deployer's tools: scripts an operator runs on the machine,
│   │                             #   not through the API, because they act on the whole
│   │                             #   installation rather than on one project — tools.php lists
│   │                             #   them by their headers and runs one; log-prune.php and
│   │                             #   cache-prune.php remove what the logs and caches no longer
│   │                             #   need, session-sweep.php tidies the session stores and the
│   │                             #   agents that ended,
│   │                             #   template-previews.php builds the site templates' previews,
│   │                             #   template-from-project.php writes a site template from a
│   │                             #   project; README.md says how to run each
│   │   └── lib/                  #   what the tools share (not a tool: not listed)
│   ├── cache/                    # Generated caches (gitignored). Deleting one breaks nothing, but
│   │   │                         #   rate/ is also a count of what was used
│   │   ├── rate/                 #   each account's write-rate and upload-rate windows, and what
│   │   │                         #   each of its agents has spent
│   │   ├── resolver/<projectId>/ #   the answers each project's pages keep from the sources they
│   │   │                         #     read on the server
│   │   └── space/                #   measured per-project disk sizes
│   ├── tmp/                      # Scratch space (gitignored)
│   │   ├── .project_<projectId>.lock #   held by the command that is changing the project; empty,
│   │   │                         #   one for each project a command has changed
│   │   ├── visitor-sessions/     #   the sessions of a previewed site's visitors (its Sign in
│   │   │                         #   with OAuth element) — kept here, not in the shared
│   │   │                         #   system path, so another application on the same
│   │   │                         #   host cannot expire them
│   │   └── preview-passes/       #   what opens a project's pages where the panel's session does
│   │                             #   not: to people, where the installation declares its hosts;
│   │                             #   to an agent that calls for them, everywhere. A small file
│   │                             #   for each ticket and each pass, never their value
│   └── logs/                     # Command history and the security trail (gitignored)
│       ├── p/<projectId>/        #   one bucket per project — the commands run against it
│       ├── _global/              #   commands that target no project
│       └── _security/            #   the installation-wide security trail: sign-ins, refusals,
│                                 #     account changes, invitations answered and projects
│                                 #     left. Not a command log — a `_` prefix
│                                 #     marks a bucket no project id can collide with
│
├── docs/                         # Documentation (this folder)
├── setup.sh                      # Interactive setup wizard (Linux/macOS/Git Bash)
├── setup.bat                     # Setup script (Windows)
├── VERSION                       # Current version
├── LICENSE                       # AGPL-3.0
├── PHILOSOPHY.md                 # Design principles
├── SECURITY.md                   # Which versions get security fixes, how to report a problem in private
├── CLAUDE.md                     # Engineering standards — for somebody CHANGING QuickSite
├── MAINTAINING.md                # Maintenance procedures: doc triggers, commands, releases
└── README.md
```

Note what is **not** under `public/`: no site assets, styles, generated scripts,
sitemap or builds. Those belong to a project and live in that project's own folder:
its web files in `secure/projects/<projectId>/public/`, reached through `/p/<projectId>/`,
and its build in `qs_build/` beside it, which no address reaches. The web root holds
QuickSite's entry points and the panel's own files, and nothing else, which is what
leaves it free for an operator's own site.

## Key concepts

- **`public/`** is the only folder exposed to the web. Everything else stands outside the web root.
- **`public/management/`** is the API gateway. Every command goes through this endpoint, whoever sends it (admin panel, curl, Flutter app, custom UI).
- **The shared `qs.js` runtime is engine-owned** (`secure/src/runtime/qs.js`) and served to every project. It handles front-end features like show/hide triggers, filtering, fetches, and state stores. What lands in a project's own `public/scripts/` is generated per-project config — the `qs-api-config` / `qs-enums` / `qs-route-schema` trio.
- **`secure/src/runtime/` is written for a site**, where `src/classes/` and `src/functions/` are the engine's, a build taking from them only those that serve a page. `qs.js` is its browser half, the one file both the install and a build serve; `site/index.php` is its server half — the front controller a build copies verbatim into the site it produces. The install never runs that one: its own web root is deliberately free of an entry point, so QuickSite never squats the domain.
- **`secure/user-examples/`** is the implementation of the user interface an installation runs as shipped: it says who calls and what they may run, and keeps the accounts, their sessions, their settings, each person's list of the people they work with, the agents each connected, who belongs to each project (*Who belongs to a project*, below), what each role grants and how much a person may keep on the disk — the engine holds no username, no password hash, no project's members and no role's rights. **`secure/user/`**, when a deployer creates it with an `implementation.php`, runs in its place, whole. Git ignores `secure/user/` and `secure/data/user-examples/`, where the shipped implementation writes its data; another implementation's data beside it needs an ignore rule of its own. A deployer changes its settings in `secure/user/settings/accounts.php` and what a role grants in `secure/user/settings/roles.php`, each holding only the keys it changes (a role's key, its whole list).
- **`secure/management/config/`** holds the installation's own configuration — CORS, the upload and write limits, the import policy — and every file a deployer writes there is gitignored. No account, session or setting of a person lives here, nor what a role grants or how much disk a person may keep: those are the implementation of the user interface's. No request writes there. `categories.php` and `assetCategories.php` sit alongside them but are tracked engine registries rather than operator config.
- **Projects** are fully isolated in `secure/projects/`. Each has its own pages, translations, routes, and assets; nothing in a project's folder says who belongs to it. When a project is copied, the generated Cookies table uses the copy's namespaced keys. Each project is served from its own folder under its own `/p/<projectId>/` view — no project is privileged. Change which one you are *editing* with the admin header picker.
- **A project has an id and a name.** The id is drawn when the project is made — nine characters, a letter first, then lowercase letters and digits — and is its folder, its `/p/<projectId>/` address and the marker of every command that works on the project; it never changes. The name is free text its owner chooses and can change, kept in the project's `config/project.json`; the panel shows a project as "Name #id".
- **Snippets live in three tiers.** `secure/snippets/core/` ships with the engine and is read-only. `secure/snippets/custom/<hash>/` is one author's own library, its folder named by the SHA-256 of their user id — private to them, and available to them in every project they work on. `secure/projects/<projectId>/snippets/` belongs to that project alone. See [COMMAND_API.md](COMMAND_API.md) for how a snippet is saved to each and how reads resolve between them.

### Page repeat files

A repeat is stored with its tag in the authored page JSON under `templates/model/json/pages/`. Its route resolver is in `data/route-resolvers.json`.
An `installation:help` resolver can record a `buildEndpoint` referring to the project's `data/api-endpoints.json` for standalone deployment. An export or backup carries those authored files. A build carries the resolver configuration and lists the routes that use repeats in `data/repeat-routes.json`. A component placement is stored in the page's authored JSON with its row bindings in `data`. The component's JSON under `templates/model/json/components/` holds the slots. Compiled PHP draws the entries at request time.

## Who writes each folder

The engine writes in these folders of the secure folder, and nowhere else in the installation:

| Data folder | What the engine writes there |
|---|---|
| `secure/projects/` | every project: its pages, settings, words, files, builds, exports and backups. All but `quicksite/`, the starter, which updates write and the engine never does |
| `secure/data/` | what the shipped user interface keeps: the accounts, the sessions, who belongs to each project |
| `secure/logs/` | the command history and the security trail |
| `secure/cache/` | the caches. Deleting one breaks nothing, but without `rate/` the write and upload limits, and what each agent has spent, start again from nothing: `php secure/tools/cache-prune.php` removes only what is over |
| `secure/tmp/` | scratch files: a picture being fetched, each project's lock and a build's, the sessions of a previewed site's visitors, and what opens a project's pages where the panel's session does not |
| `secure/snippets/custom/` | each author's own library of snippets |

It also uses PHP's own temporary folder, outside the installation, for an archive being made. **Everything else is the code**, which no request changes: the engine, the settings under `secure/management/config/` and `secure/user/`, the workflows and the site templates, the shipped snippets, the public folder. On a Linux server, `setup.sh` run as root makes that a rule of the server's: the account PHP runs as owns the data folders, and reads the rest without being able to change it. `secure/projects/` alone stays the code owner's: that account makes and removes its projects there and owns each of them, but cannot move the starter ([ARCHITECTURE.md](ARCHITECTURE.md) §8, *Who writes the installation*). A command that needs a data folder PHP cannot use is refused before it begins, except on Windows, where PHP's error log alone says it ([COMMAND_API.md](COMMAND_API.md), *A folder the server closed*).

## Who belongs to a project

The shipped implementation of the user interface keeps who belongs to each project in its own data, outside every project's folder, and, in each person's own file, what is theirs alone of the panel. (A deployer's own implementation keeps them where it chooses.)

```
secure/data/user-examples/memberships/
├── rosters/<projectId>.json      # One project's roster. It decides
├── people/<hash>.json            # One person's side of it, drawn from the rosters
└── unfinished/<projectId>.json   # A change not yet in every person's file: there for a moment
```

| In a roster | Means |
|---|---|
| `owner` | the owner's user id |
| `members` | each member by their user id: their `role`, and `since`, the day they joined (missing for somebody added by hand without it). The owner is one of them, and the only one whose role is `owner` |
| `invitations` | who waits, by user id: the `role`, `direction` (`invite`; `request` for somebody who asked to join, or whom a member proposed), `by` (who invited, asked or proposed), `at` (the day), the `note`, `sponsor` when a proposal became the invitation, and, in an invitation, `project_name`, the project's name when it was sent |
| `join_policy` | `open` when anybody may ask to join; `closed` otherwise, as without the field |
| `version` | a whole number, one more each time QuickSite writes the file |

| In a person's file | Means |
|---|---|
| `user_id` | whose file it is. The file's name is this id's SHA-256 |
| `projects` | the projects they belong to, are invited to or asked to join, each with its `status`: `member`, `invited` or `asked`. Somebody a member only proposed has nothing here: they are told nothing until the proposal is approved |
| `notices` | what they have not dismissed yet, by project: refused, removed, deleted, a join request approved, a role changed, or somebody they had proposed refused (one for each person proposed) |
| `selected`, `stars`, `preferences` | what is theirs alone of the panel, kept here by the shipped implementation: the project the panel edits; the projects they starred, each star they set or take back keeping only the stars of the projects they belong to, so a star on a project they left goes then; and their preferences, each value by its name (`menu_mode`: `simple` or `advanced`, the menu they chose). None of them grants anything |

**The roster decides.** What somebody may run in a project is read from its roster alone. Which projects are theirs, so also who may open the site at `/p/<projectId>/`, is read from their own file, one small file however many there are, which only ever follows the rosters. A change takes the project out of the file of whoever stops belonging, writes the roster, then brings the file of each person it concerns in line; one that stopped halfway has left its `unfinished` file, and whoever meets it next finishes it. Nothing needs a regular repair. A `.lock` file beside a roster or a person's file is held by whoever writes it.

**Copy `secure/data/` with `secure/projects/`** when you back up the server: a project's folder, its export, its backup and its build alike, says nothing of who belongs to it.

### Correcting one by hand

Every file is JSON you can read as it is. To find a person's file, search `people/` for their user id, which `secure/data/user-examples/accounts.json` gives beside their display name. Write as the account PHP runs as, so that QuickSite can read the file and replace it.

1. Correct the roster. Never write `projects` in a person's file.
2. Create `unfinished/<projectId>.json` holding `{}`. It names nobody, which means everybody. Until it is there, somebody you took out of the roster can run nothing in the project, and can still open its site.

The next panel page anybody signed in opens brings every person's file in line with that roster, then removes the file you made. If that file stays, a person's file could not be written: PHP's error log names it, and the next page tries again. Do the second step alone, for each of their projects, when a person's file is lost: their projects come back, not their notices, their selection, their stars nor their preferences, which no roster holds. A person's file that is wrong stops the pages of that person and nobody else's, with a line in PHP's error log that names it: remove it, then do the same.

**A project's folder you put there by hand** belongs to nobody until it has a roster. Its folder's name is its id: a letter first, then letters, digits and `-`, 50 characters at most. Where the installation declares its hosts, write it in lowercase, with no `-` at its end, and short enough to make 63 characters at most with whatever `hosts.php` writes before the star: it is then a part of the project's host, and the pages of an id that cannot be one are shown to nobody ([ARCHITECTURE.md](ARCHITECTURE.md) §7). Write its roster, then do the second step; on an installation that has had no project yet, create the folders first. An owner, and a member with the role `owner`, are enough:

```json
{
    "owner": "usr_…",
    "members": { "usr_…": { "role": "owner" } }
}
```

**A roster that is wrong** is never taken for an empty one: one that is not JSON, names no owner, gives the role `owner` to another member than its `owner` or to two, holds a role that is none of the six, lists somebody both as a member and as waiting, or holds an entry that waits without its role, its `direction` or its `by`, or a request without its `note`. Until it is corrected nobody can run anything in that project, its owner included: each command answers as for a project that is not there, and nothing writes the file over. `listProjects` still lists it, and `listMyMemberships` and the panel's header still say the role each person's own file holds, which is read from no roster: it grants nothing there. The rest of the panel goes on, and the project's site at `/p/<projectId>/` stays open to the people whose own file says they belong. A line in PHP's error log names the file and says what is wrong with it.

### A folder named `.removing-<projectId>`

A project being deleted, by `deleteProject` or with its owner's account, has its folder renamed so in `secure/projects/` before it is removed ([COMMAND_API.md](COMMAND_API.md), *A project is deleted whole or not at all*). One that stays was left by a server process that died on the way, or holds files that could not be removed. Nobody reaches it, no command finishes it, and its id is not given to a new project while it is there. While its roster is there it is still its owner's: deleting their account finishes it, once they agree to it. A folder of its own name may stand beside it. Without a `config.php` it is no project: a request that was at work made it since, and it goes with the other. With one, it is a whole project somebody put there by hand, and QuickSite never takes one of the two for the other: a deletion of either is refused (`409 project.busy`, or `account.project_busy` with an account), and a line in PHP's error log names both. Look at the two, and remove by hand the one that is not to stay. A file `.removing-<projectId>.lock` beside it is held by the deletion at work, one at a time for a project; one that stays was left the same way: it is empty, the next deletion of that project takes it, and it may be removed by hand.

| `rosters/<projectId>.json` | The project | Your way out |
|---|---|---|
| is there | whole, and its people still belong to it | **Put it back**: rename the folder to its id. Or **finish**: remove the folder and the roster, then create `unfinished/<projectId>.json` holding `{}`, which takes the project out of everybody's list |
| is gone | deleted for everybody, some of its files perhaps removed already | **Finish**: remove the folder |

The project's command history, `secure/logs/p/<projectId>/`, may still be there once you have finished: `log-prune` removes it whole, from the second day after its last line, and no new project is given that id before. While the folder is set aside `log-prune` takes from it only the days past their age, as from any project's, so a project put back has its history.

## Folder customization

The setup scripts (`setup.sh` / `setup.bat`) handle all folder customization:

| Step | What it does | Example |
|------|-------------|--------|
| **1. Public folder** | Renames `public/` to match your vhost DocumentRoot. Updates `init.php`. | `public_html`, `www`, `www.example.com` |
| **2. Secure folder** | Renames `secure/` for obscurity, supports nesting. Updates `init.php`. | `backend`, `app`, `backends/project1` |
| **3. URL space** | Moves files into a subdirectory, adjusts `.htaccess`, `init.php`, and the nginx routes when setup installed them. | `mysite` → `http://domain/mysite/` |

The public folder takes a single name; the secure folder and the URL space can each be a path, five folders deep at most, and go back to one name or to none. Every step can be run again. **Before you update an installation changed here, give the shipped names back**: git does not know the others ([README](../README.md#keeping-quicksite-up-to-date), *Keeping QuickSite up to date*). On nginx the routes carry the URL space: changing it as root writes them again and reloads nginx when setup installed them (its nginx item, which keeps them in a file only root writes, outside the installation); otherwise run that item again. On Apache, `.htaccess` changes take effect immediately.

## See also

- [docs/ARCHITECTURE.md](ARCHITECTURE.md) — three-layer model and request lifecycle.
- [docs/COMMAND_API.md](COMMAND_API.md) — Management API surface.
- [docs/USER_INTERFACE.md](USER_INTERFACE.md) — bringing the people of another system to QuickSite: the PHP object to write, with working examples of it, and what it must protect.
- [docs/ADMIN_PANEL.md](ADMIN_PANEL.md) — admin panel internals.
