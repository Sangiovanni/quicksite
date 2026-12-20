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
│   │   ├── api/                  # Read-only helper arms (form options, upload limits)
│   │   ├── assets/               # The panel's own stylesheets, scripts and images
│   │   │   ├── images/templates/ #   each site template's picture, shown in its picker
│   │   │   └── template-previews/ #  each site template's built preview: static pages the
│   │   │                         #   panel shows in a frame with no access to it; written
│   │   │                         #   by secure/tools/template-previews.php
│   │   ├── self/                 # The signed-in account and its project memberships
│   │   └── state/                # The panel's own per-user state (which project it edits)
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
│   │   │   ├── cors.php          # The other sites that may call the API from a browser (gitignored; created from .example on a first request)
│   │   │   ├── categories.php    # Each command's category and scope. TRACKED, not operator config —
│   │   │   │                     #   it is what makes a command global or project-scoped, and what a
│   │   │   │                     #   person is granted: categories, never a command by its name
│   │   │   ├── environment.php   # production | development — SSRF/error gate (gitignored; default production)
│   │   │   ├── quota.php         # Per-account limits: storage ceiling, upload and write rates, file caps (gitignored; optional — absent: no storage ceiling or upload rate, the shipped file caps and write rate)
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
│   │   ├── config/               # Server-side secrets the browser never sees — data-resolver
│   │   │                         #   API keys (gitignored, with a tracked .example template)
│   │   ├── functions/            # Admin helper functions
│   │   ├── templates/            # Admin panel page templates
│   │   ├── translations/         # Admin UI translations
│   │   └── workflows/            # Workflow specs, prompt templates and their schema — the
│   │       │                     #   manual and AI-assisted runs offered on /admin/workflows
│   │       └── templates/        # Site templates, one JSON file each: what Start from a
│   │           │                 #   template's picker lists
│   │           └── photos/       # Their photos, brought into a project by uploadAsset's
│   │                             #   templatePhoto, and photos.json: how each was made
│   ├── src/                      # Shared engine code
│   │   ├── classes/              # Core classes (ApiResponse, JsonToHtmlRenderer,
│   │   │                         #   JsonToPhpCompiler, CssParser, Translator, etc.)
│   │   │   └── user/             #   The user interface: the contract an implementation
│   │   │                         #     keeps, and the engine's one caller of it
│   │   ├── functions/            # Utility functions (auth, paths, logging, etc.);
│   │   │                         #   accountDoor.php answers the account door
│   │   ├── translations/         # The words QuickSite writes into a site as starting texts,
│   │   │                         #   read by key: one file per language (en.json, fr.json)
│   │   └── runtime/              # What ships to a SITE rather than running the engine
│   │       ├── qs.js             #   the browser runtime, copied into every build
│   │       └── site/index.php    #   a built site's front controller, copied verbatim
│   ├── user-examples/            # The implementation of the user interface an installation
│   │   │                         #   runs as shipped: who calls, and what they may run; the
│   │   │                         #   accounts, their sessions, signing in and registering
│   │   ├── implementation.php    #   Its entry
│   │   ├── classes/              #   Its parts
│   │   ├── engineAccess.php      #   What the engine's people functions read and change of
│   │   │                         #     an account: never a username or a password's hash;
│   │   │                         #     and the roles' order, which the member commands apply
│   │   └── settings/             #   accounts.php.example: its settings as shipped (session
│   │                             #     limits, registration, sign-in limits), read as defaults;
│   │                             #     roles.php.example: what each role grants, by category,
│   │                             #     read as the lists that apply
│   ├── user/                     # A deployer's own implementation, when there is one: its
│   │                             #   implementation.php runs in place of the example; and
│   │                             #   settings/accounts.php and settings/roles.php, what a
│   │                             #   deployer changes of the shipped one's (gitignored)
│   ├── data/                     # What an implementation writes: data, never PHP (gitignored)
│   │   └── user-examples/        #   the shipped one's: accounts.json, sessions/ (one file per
│   │                             #   session), sign-in-limits.json, registration-limits.json,
│   │                             #   setup-key.txt (while no account exists), trail-key.txt,
│   │                             #   each changed under its .lock
│   ├── projects/                 # Project data: one folder per project, named by its id
│   │   └── quicksite/            # The starter project as shipped: QuickSite's own website, the
│   │       │                     #   QuickSite template's output. First run copies it to an
│   │       │                     #   id drawn for the first account and leaves this folder as
│   │       │                     #   it came: no roster, so it is served to nobody
│   │       ├── config.php        # Project config (languages, settings)
│   │       ├── config/           # Per-project settings that are not page content:
│   │       │                     #   members.json (owner, join_policy, members
│   │       │                     #   {userId → role} + pending invitations/requests — gitignored),
│   │       │                     #   project.json (the project's name: {"name": "…"}; a project
│   │       │                     #   without one is shown by its id),
│   │       │                     #   route-layout.json, sitemap-config.json, custom-js-functions.json
│   │       ├── routes.php        # Public route definitions
│   │       ├── templates/        # Page and component JSON structures
│   │       ├── translate/        # Translation files (en.json, fr.json, etc.)
│   │       ├── data/             # Project data (aliases, asset metadata, API endpoints,
│   │       │                     #   state stores, route resolvers (including delivery), page events, the storage
│   │       │                     #   and consent registries, social-preview.json — the
│   │       │                     #   site's and each page's link-preview values, written by
│   │       │                     #   setSocialPreview). oauth-secrets.json — the
│   │       │                     #   project's OAuth keys, a preview set and a build set
│   │       │                     #   per provider — is the one secret here and is gitignored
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
│   │       │                     #   OAuth providers it uses and their build keys)
│   │       ├── snippets/         # Snippets belonging to this project alone
│   │       ├── exports/          # This project's export ZIPs (generated)
│   │       └── backups/          # Project backups (gitignored)
│   ├── snippets/                 # Reusable content snippets (nav, cards, forms, etc.)
│   │   ├── core/                 #   shipped with the engine, read-only
│   │   └── custom/               #   personal libraries — one folder per user
│   │       └── <userId>/         #     that user's own snippets, private to them. The folder
│   │                             #     name IS the user id, which is minted as usr_ + hex
│   ├── deploy/                   # Apache + nginx vhost examples for the install (the nginx routes
│   │                             #   themselves are written by setup, OUTSIDE this tree, or printed)
│   ├── tools/                    # The deployer's tools: scripts an operator runs on the machine,
│   │                             #   not through the API, because they act on the whole
│   │                             #   installation rather than on one project — tools.php lists
│   │                             #   them by their headers and runs one; log-prune.php and
│   │                             #   cache-prune.php remove what the logs and caches no longer
│   │                             #   need, session-sweep.php tidies the session stores,
│   │                             #   reconcile-memberships.php brings every account's memberships
│   │                             #   back to the rosters, template-previews.php builds the site
│   │                             #   templates' previews, template-from-project.php writes a
│   │                             #   site template from a project; README.md says how to run each
│   │   └── lib/                  #   what the tools share (not a tool: not listed)
│   ├── cache/                    # Generated caches, safe to delete (gitignored)
│   │   ├── membership/           #   each account's last dashboard repair, and the token
│   │   ├── rate/                 #   each account's write-rate and upload-rate windows
│   │   ├── resolver/             #   data-resolver responses, held for their TTL
│   │   └── space/                #   measured per-project disk sizes
│   ├── tmp/                      # Scratch space (gitignored)
│   │   └── visitor-sessions/     #   the sessions of a previewed site's visitors (its Sign in
│   │                             #   with OAuth element) — kept here, not in the shared
│   │                             #   system path, so another application on the same
│   │                             #   host cannot expire them
│   └── logs/                     # Command history and the security trail (gitignored)
│       ├── p/<projectId>/        #   one bucket per project — the commands run against it
│       ├── _global/              #   commands that target no project
│       └── _security/            #   the installation-wide security trail: sign-ins, refusals
│                                 #     and account changes. Not a command log — a `_` prefix
│                                 #     marks a bucket no project id can collide with
│
├── docs/                         # Documentation (this folder)
├── tests/                        # Test suite
├── setup.sh                      # Interactive setup wizard (Linux/macOS/Git Bash)
├── setup.bat                     # Setup script (Windows)
├── VERSION                       # Current version
├── LICENSE                       # AGPL-3.0
├── PHILOSOPHY.md                 # Design principles
├── CLAUDE.md                     # Engineering standards — for somebody CHANGING QuickSite
├── MAINTAINING.md                # Maintenance procedures: doc triggers, commands, releases
└── README.md
```

Note what is **not** under `public/`: no site assets, styles, generated scripts,
sitemap or builds. Those belong to a project and live in that project's own
`secure/projects/<projectId>/public/`, reached through `/p/<projectId>/`. The web root holds
QuickSite's entry points and nothing else, which is what leaves it free for an
operator's own site.

## Key concepts

- **`public/`** is the only folder exposed to the web. Everything else is behind the firewall.
- **`public/management/`** is the API gateway. Any client (admin panel, curl, Flutter app, custom UI) talks to QuickSite through this endpoint.
- **The shared `qs.js` runtime is engine-owned** (`secure/src/runtime/qs.js`) and served to every project. It handles front-end features like show/hide triggers, filtering, fetches, and state stores. What lands in a project's own `public/scripts/` is generated per-project config — the `qs-api-config` / `qs-enums` / `qs-route-schema` trio.
- **`secure/src/runtime/` is what ships to a site**, as opposed to `src/classes/` and `src/functions/`, which run the engine. `qs.js` is its browser half; `site/index.php` is its server half — the front controller a build copies verbatim into the site it produces. Neither is used by the install itself: the install's own web root is deliberately free of an entry point, so QuickSite never squats the domain.
- **`secure/user-examples/`** is the implementation of the user interface an installation runs as shipped: it says who calls and what they may run, and keeps the accounts, their sessions, their settings and what each role grants — the engine holds no username, no password hash and no role's rights. **`secure/user/`**, when a deployer creates it with an `implementation.php`, runs in its place, whole. Neither `secure/user/` nor `secure/data/` is tracked: the shipped implementation writes its data under `secure/data/user-examples/`, and a deployer changes its settings in `secure/user/settings/accounts.php` and what a role grants in `secure/user/settings/roles.php`, each holding only the keys it changes (a role's key, its whole list).
- **`secure/management/config/`** holds the installation's own configuration — CORS, quotas, the import policy — and every file a deployer writes there is gitignored. No account, session or setting of a person lives here, nor what a role grants: those are the implementation of the user interface's. `cors.php` is auto-created from its `.example` template on a first request. `categories.php` and `assetCategories.php` sit alongside them but are tracked engine registries rather than operator config.
- **Projects** are fully isolated in `secure/projects/`. Each has its own pages, translations, routes, and assets. When a project is copied, the generated Cookies table uses the copy's namespaced keys. Each project is served from its own folder under its own `/p/<projectId>/` view — no project is privileged. Change which one you are *editing* with the admin header picker.
- **A project has an id and a name.** The id is drawn when the project is made — nine characters, a letter first, then lowercase letters and digits — and is its folder, its `/p/<projectId>/` address and every command's marker; it never changes. The name is free text its owner chooses and can change, kept in the project's `config/project.json`; the panel shows a project as "Name #id".
- **Snippets live in three tiers.** `secure/snippets/core/` ships with the engine and is read-only. `secure/snippets/custom/<userId>/` is one author's own library — private to them, and available to them in every project they work on. `secure/projects/<projectId>/snippets/` belongs to that project alone. See [COMMAND_API.md](COMMAND_API.md) for how a snippet is saved to each and how reads resolve between them.

### Page repeat files

A repeat is stored with its tag in the authored page JSON under `templates/model/json/pages/`. Its route resolver is in `data/route-resolvers.json`. An export or backup carries those authored files. A build carries the resolver configuration and lists the routes that use repeats in `data/repeat-routes.json`. Compiled PHP draws the entries at request time.

## Folder customization

The setup scripts (`setup.sh` / `setup.bat`) handle all folder customization:

| Step | What it does | Example |
|------|-------------|--------|
| **1. Public folder** | Renames `public/` to match your vhost DocumentRoot. Updates `init.php`. | `public_html`, `www`, `www.example.com` |
| **2. Secure folder** | Renames `secure/` for obscurity, supports nesting. Updates `init.php`. | `backend`, `app`, `backends/project1` |
| **3. URL space** | Moves files into a subdirectory, adjusts `.htaccess`, `init.php`, and the nginx routes when setup installed them. | `mysite` → `http://domain/mysite/` |

All steps support renaming, nesting, un-nesting, and are re-runnable. On nginx the routes carry the URL space: changing it as root writes them again and reloads nginx when setup installed them (its nginx item, which keeps them in a file only root writes, outside the installation); otherwise run that item again. On Apache, `.htaccess` changes take effect immediately.

## See also

- [docs/ARCHITECTURE.md](ARCHITECTURE.md) — three-layer model and request lifecycle.
- [docs/COMMAND_API.md](COMMAND_API.md) — Management API surface.
- [docs/ADMIN_PANEL.md](ADMIN_PANEL.md) — admin panel internals.
