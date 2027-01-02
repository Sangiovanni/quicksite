# QuickSite Architecture

> Canonical high-level overview of how QuickSite is structured and how a request flows through it. For the admin panel internals, see [ADMIN_PANEL.md](ADMIN_PANEL.md). For the workflow engine, see [WORKFLOW_SYSTEM.md](WORKFLOW_SYSTEM.md). For the full command reference, see [COMMAND_API.md](COMMAND_API.md). For the on-disk layout, see [PROJECT_STRUCTURE.md](PROJECT_STRUCTURE.md).

QuickSite is a file-based, API-first website operations platform with a visual editor and workflow engine for deterministic and AI-assisted site changes. It is exportable and production-friendly, and while file-native by default, it is designed to integrate quickly with external client-side and server-side APIs when backend capabilities are needed.

---

## 1. Three-layer model

QuickSite separates concerns into three top-level layers. Each one has a clear boundary and is responsible for a different audience.

| Layer | Folder | Audience | Purpose |
|---|---|---|---|
| **Project** | `public/p/` + `secure/projects/<projectId>/` | Site owner | The actual website data: routes, page structures (JSON), translations, components, interactions, styles, assets. The public half is a single entry point, `index.php`, through which every project is served. |
| **Management** | `public/management/` + `secure/management/` | API client (admin panel, scripts) | The 160 commands that read or mutate project data, or say and change who belongs to a project, and the account door (`/management/account/<name>`), where a person signs in and manages their own account. The public half is again a single entry point: every command and the door enter through it. Who calls, and whether they may run the command, is checked before any command but `help` runs. AI calls bypass this layer entirely (browser-direct). |
| **Admin** | `public/admin/` + `secure/admin/` | Human operator | The browser UI that calls Management commands. Includes the visual editor, sitemap, theme editor, AI workspace, workflow runner. It also owns the things that are **not** about developing a project — the lookups that give its forms their options, the storage total of the signed-in account, and, where each project's pages have a host of their own, what lets the visual editor show them (§7) — which are served from a JSON endpoint of its own (`/admin/api`) rather than being commands. What a person chose of the panel (the project it edits, their stars, their menu) is no command either, nor are the search for somebody to invite and the list of the people one works with: they are the user interface's, and the panel asks for them at the account door (§3). |

```
            ┌──────────────────────────────────────────────┐
            │                  BROWSER                     │
            └──────────────┬───────────────────────────────┘
                           │
        ┌──────────────────┼──────────────────────┐
        │                  │                      │
        ▼                  ▼                      ▼
   Public site          Admin panel         Management API
   /p/<projectId>/…     /admin/…            /management/<command>
        │                  │                      │
        └──────────────────┴──────────────────────┘
                           │
                           ▼
               ┌────────────────────────┐
               │       public/          │  the document root — all a
               │  init.php              │  web server ever serves
               │  p/ · admin/           │
               │  management/           │
               └───────────┬────────────┘
                           │ require_once
                           ▼
               ┌────────────────────────┐
               │       secure/          │  never web-accessible
               │  management/           │  (commands)
               │  src/                  │  (Renderer, Compiler, Translator…)
               │  projects/<projectId>/ │  (sites)
               │  admin/                │  (templates + workflows)
               │  user-examples/        │  (who calls: the example)
               │  tools/ · deploy/      │  (operator + deployment
               │  snippets/             │   scripts and templates)
               └────────────────────────┘
```

Each of the three surfaces answers on more than one HTTP method, so the paths
above name no verb; §3 and §6.2 give the Management API's. All three answer on the
installation's one address, or, where it declares its hosts, the panel and the API on
the panel's host and each project's pages on a host of the project's own (§7,
*Previews on hosts of their own*).

The split between `public/` and `secure/` is the **security boundary** (see §8). `public/` is the document root and the only thing a web server ever serves — Apache and nginx alike, the difference being that Apache reads the `.htaccess` each namespace carries while nginx is handed the equivalent as **routes**: `location` blocks that the operator's setup script generates (`generate_nginx_config()`, the one generator) and, run as root, installs in a file only root writes, outside the installation, or prints to paste into the server block. No request writes them, and the account PHP runs as writes no file nginx loads: nginx loads its configuration as root. Everything in `secure/` is reached only through PHP `require_once` from inside `public/`.

`secure/` also gains directories as the engine runs that ship with nothing in them: `logs/`, `cache/` and `tmp/` (the sessions of a previewed site's visitors, `tmp/visitor-sessions/`, and what opens a project's pages where the panel's session does not, `tmp/preview-passes/`, §7). A deployer's own implementation of the user interface lives in `user/`, with the settings of the shipped one (`user/settings/`), and what an implementation writes in `data/` (the shipped one's accounts, sessions, limits, lists of contacts and who belongs to each project, in `data/user-examples/`): neither ships, and git ignores `user/` and `data/user-examples/` (§3, *The user interface*).

`secure/tools/` holds the operator's tools, run from a shell on the server and never through the API, because each acts on the whole installation and no project role could authorise it: `php secure/tools/tools.php` lists them, by the header each one carries, and runs one. Three keep the stores above small, each removing only what its store already ignores, under the store's own lock where it has one: `log-prune` (log days past an age, 90 days for the command log and 365 for the security trail by default), `cache-prune` (each cache by its own expiry rule) and `session-sweep` (§3). The folder's `README.md` gives each one's options and cron line.

---

## 2. Project layer — data model

A project is a self-contained website on disk. One QuickSite installation can host multiple projects; each is served independently from its own folder under its own `/p/<projectId>/` view, and the admin panel edits one of them at a time (§7).

```
secure/projects/<projectId>/
├── config.php           # languages, default lang, theme, etc.
├── config/              # Settings that are not page content;
│                        # project.json holds the project's name
├── routes.php           # A tree, a key for each segment:
│                        # ['home' => [], 'docs' => ['install' => []]]
├── templates/
│   ├── model/json/      # Source of truth: the JSON
│   │   ├── pages/       # One folder per route
│   │   ├── components/  # Reusable JSON components
│   │   ├── menu.json
│   │   └── footer.json
│   └── pages/           # One thin PHP loader per route, included per request
├── translate/           # en.json, fr.json, … (or default.json mono-lang)
├── data/                # Aliases, metadata, API endpoints, state stores, resolvers;
│                        # the two files of the project's keys (§8)
├── public/              # What /p/<projectId>/ serves
│   ├── style/           # Project CSS source
│   ├── assets/          # Project images / fonts / videos
│   ├── scripts/         # Generated client artifacts (the qs-*.js trio)
│   └── sitemap.txt      # Published sitemap
├── qs_build/            # The project's build (generated) — OUTSIDE public/,
│                        # so no URL reaches it; fetched via downloadBuild
├── exports/             # Export ZIPs (generated)
└── backups/
```

**How a project's files are written.** Whoever reads a project's file takes no lock:
a page served, a command that reads, a build. So a command never writes a file where
it stands. One function replaces it whole (`qs_write_file_whole()`,
`secure/src/functions/jsonIo.php`): the new text goes to a file of a name drawn at
random in `.writing/`, a folder at the project's top that is there for the moment of a
write, is put on the disk, and is renamed over the old file, whose mode it keeps. A
reader finds the old file or the new one. A link standing at the file's name is
replaced, never written through; one standing at `.writing/`'s name, or a file, stops
every write of the project until it is removed, and PHP's error log says so. What a process killed in the middle leaves is in
`.writing/`, which no page, listing, build, export, backup or clone takes for a part
of the project and no size counts; a later write takes away what has been there for
over an hour. Windows refuses to rename over a file somebody is reading: it is tried
again for a second, then the file is written where it stands, and PHP's error log
says so. A shorter text needs the old one shortened first: where Windows refuses that
too, nothing is written, and the command answers that it could not save. Windows can
also say, for the instant of a rename, that the file is not there. The readers of the
storage registry and of the sitemap's settings therefore open it without asking first
(`qs_project_json_read()`), and try again for a moment while it is there and does not
open, or while `.writing/` says that a write is under way in the project; a file that is
absent with no write under way costs no wait. Two commands that change a project at the
same moment are made one after the other (§6.2).

What a read makes in a project never replaces an edit. The empty registry of the APIs
or of the layouts, made where there is none, is made only while there is none; the
scripts a page served makes again are made once more when what they come from has
changed on the way.

A backup restore takes the project's place at once (`secure/src/functions/projectRestore.php`).
It copies the backup's files into `.restore/`, a folder at the project's top that no size
counts and no copy carries, then puts them in the place of the current ones by
renames, some milliseconds in all. Whoever reads a project, a page, a command or the
panel, holds its door meanwhile: a lock they share, `<secure>/tmp/.project_door_<projectId>.lock`,
taken where a request is given its project and let go before a file is sent or another
server is called. The restore holds it alone for those renames. So everybody meets the
project as it was before, or as it is after. It waits five seconds at most for those who
are inside, and is then refused with nothing changed; so is one on a server where the
lock can't be made, while whoever reads is served as ever.

A restore is whole or not made. One that is stopped halfway, by a file another program
holds or by the end of its process, goes back: whoever comes next finds the word it left
in `.restore/`, puts the former files back, and then reads. Where they can't be moved
yet, nobody is shown half a project: the answer is a `503` that says so. After a power
cut, whoever comes first compares the files a restore had just brought with its backup,
and copies again those that had not reached the disk; a file somebody saved or put there
since is left as it is. What is left in `.restore/` goes with the next command that
changes the project.

A rename is one step only where nothing is mounted. So a project with a folder mounted
inside it, `public/assets` on a disk of its own for instance, is not restored: the restore
names the folder and changes nothing. Unmount it, restore, and copy what was restored
there into it before you mount it again: mounted, it hides what stands under it.

Deleting a route writes the route table first and removes the page's files
after: a table that cannot be written leaves the route with its page, and a
file that cannot be removed is listed in the answer.

Interaction behaviour is not a folder: it is declared inline in the page JSON (§9).

**A project has an id and a name.** The **id** is drawn by the engine when the project is made (`createProject`, `cloneProject` and `importProject`): nine characters, a lowercase letter first, then lowercase letters and digits, leaving out the ones easily misread when typed (`0`, `o`, `1`, `l`, `i`), drawn again while it is taken. It is the project's folder, its `/p/<projectId>/` address, every project-scoped command's marker, its log bucket and its browser-storage prefix, and it never changes. Random and of fixed length, it cannot be found by trying names, and it holds no `_`, so two projects never build the same storage key (§9). A project made before ids were drawn keeps the one it has while it passes the one shape rule every id is read against: a letter first, then letters, digits and `-`, at most 50 characters — never `_`. The **name** is free text — 1 to 60 characters, no control character — that the owner gives and can change (`renameProject`). It lives in `config/project.json` and is read wherever the project is shown, as "Name #id"; nothing else keeps a copy, and two projects may share a name. It is the panel's label only: what a visitor reads as the site's name is the site's own `site.name` text, which a rename never touches.

### Page repeats

A page tag can hold a `repeat` declaration. It may contain a component call. The engine binds the component's data to its slots and checks the resulting tree in the caller's row scope, including through nested calls. The HTML renderer and PHP compiler bind those same slots and keep row values intact until they draw the final text or attribute. A row-driven enum chooses among authored class and text options when the row is known. Structure readers visit each template once and retain the possible enum classes and words. During a visit, the renderer and the compiled page use the same path lookup and request budget. A build compiles the template into a loop and records which routes use repeats in `data/repeat-routes.json`. Both runtimes identify those routes before fetching so they can stop oversized transfers.

In an editor view with live data, the page tells the panel how many entries a repeat's list has, and nothing of what an entry holds. The names of its fields and their values come from the server by `getRepeatEntry`, which runs the page's own source and answers the entry the editor draws. The endpoint's response description gives names alone, for a source that cannot be read. The panel reads a repeat's declaration from the saved page, and what it saves is one element, by `editStructure`.

The limits are four nested repeats, 4,096 entries across the page, 1 MiB of repeated HTML, 2 MiB per resolver answer and 4 MiB of resolver answers for the page. Cached answers count toward the answer limits. An oversized answer is a failed fetch. Failed transfers release their bytes before the engine checks whether a cached copy fits. If an entry or HTML limit is exceeded, the visitor gets the project's 500 page and the log records the limit and count. The `X-QS-Repeat` header reports repeated entries and rendered bytes with their limits.

A cacheable resolver can serve its last successful copy while the source is down, with `stale` in `X-QS-Resolver-Cache`. It waits 60 seconds before retrying. With no copy, a repeat page keeps its authored content and shows one notice per unavailable resolver, unless its miss policy is `render-empty`. The notice stands in the repeated element's own tag so that the page stays valid: a list's item, a table's row with its one cell. An element that shows no text of its own (an image, a video) gets it as text in its place. A `colgroup`, `col`, `source` or `track` can hold none: nothing is drawn there, and the notice waits for that resolver's next repeat on the page. The error log gets one line for a page, with the node and the source's name. The usual error response applies when a resolver returns a 4xx. A call that cannot be made because of a setting of the site, an address the outbound guard refuses included, gives the project's own 500 page, and its reason goes to the error log (§9.4).

### JSON structure format

Every page, menu, footer, and component is defined as a tree of nodes:

```json
{
  "tag": "section",
  "params": { "class": "hero" },
  "children": [
    { "tag": "h1", "children": [{ "textKey": "home.hero.title" }] },
    { "tag": "p",  "children": [{ "textKey": "home.hero.subtitle" }] },
    { "component": "cta-button", "data": { "labelKey": "home.hero.cta" } }
  ]
}
```

#### Why JSON, not HTML

Page structure is JSON rather than HTML for a handful of pragmatic reasons:

- **API-first contract.** Every external client — admin panel, CLI, AI agent — produces JSON natively. An HTML-to-JSON parser would be lossy and a security pit.
- **Deterministic AI output.** Validating that an LLM produced a tree with known keys is tractable; validating that it produced safe HTML is famously not.
- **Security by construction.** A single chokepoint applies the tag blacklist (see §8), requires an attribute name to be a well-formed identifier, and escapes attribute values. There is no path for raw `<script>` to slip through.
- **Translation separation.** `textKey` cleanly decouples content from structure. The same tree renders in any active language without template duplication.
- **Tree addressability.** Every node has a stable path (`data-qs-node="0.1.2"` in editor mode). The visual editor maps an iframe click back to the exact JSON node and back again — trivial on a tree, painful on free-form HTML.
- **Single source, two outputs.** The same JSON feeds the runtime renderer (`JsonToHtmlRenderer`) and the build-time compiler (`JsonToPhpCompiler`). Editing HTML twice is exactly the bit-rot we want to avoid.
- **Git-friendly diffs.** Tree-shaped JSON diffs tell you what changed semantically; HTML diffs are string diffs.

#### Node kinds

| Kind | Shape | Notes |
|---|---|---|
| Tag | `{ tag, params?, children? }` | Standard HTML element. |
| Text | `{ textKey: "…" }` | Resolved through the translator; the word may carry formatting markers (below). |
| Raw text | `{ textKey: "__RAW__…" }` | Literal, never translated. |
| Component | `{ component, data? }` | Inlines a component's JSON, with `{{var}}` interpolation. The reference is a bare component **name**, never a path — see §4.2. |

An attribute value is a scalar. An array is not a value an attribute can carry: the renderer and the compiler both drop it.

A node may also carry **`generatedBy`**, a key nothing draws: it reaches neither a served page nor a build. It marks a **block** a generator owns. The two policy pages (`generateCookiePolicy`, `generatePrivacyPolicy`) are written as blocks, each one node valued `<generator>.<block id>` (`cookiePolicy.table`, `privacyPolicy.who`). Generated again, a page has each block replaced where it stands, keeping the class the page gives it; a block with nothing left to say is removed, a missing one is added beside its neighbours, and every other node of the page stays. A copy of a block (a second node with the same mark) and a node whose mark was removed are the author's. `rebuild` writes the generator's whole page instead. Deleting the page (`deleteCookiePolicy`, `deletePrivacyPolicy`) takes the blocks out, and deletes the route only when nothing of the author's is left on it. The structure writers keep the key (`editNode`, `moveNode`, `editStructure`), and `duplicateNode` copies it.

#### Special prefixes & placeholders

A small vocabulary of markers controls rendering. They are described by intent — pick the one that matches what you mean.

- **`__RAW__`** — for **text content**. Marks a `textKey` value as literal: do not look it up in translations, just emit it (escaped). Use this when a textual node really is a fixed string, not a key. It is read where a value can be a translation key and nowhere else: in a text node and in the translatable attributes (below), where it is removed before any placeholder is filled. In any other attribute nothing is translated and nothing is removed: a `__RAW__` there is part of the value, drawn and checked as written. It is the one such marker. A raw text takes no formatting marker either.
- **Formatting markers inside a translated word** — a word may carry its own formatting, so each language's one sentence moves it with its words: English `my very <b>bold words</b>`, French `mes mots <b>vraiment gras</b>`. The markers are `b`, `i`, `u`, `strong` and `em` in pairs, and `br` alone (one engine list, `QS_TEXT_MARKERS` in `textMarkers.php`, not a project setting). A marker is written exactly so: lowercase, with no attribute and no space inside its angle brackets, the pairs properly nested (a closing marker closes the last marker opened and still open) and every one opened closed; anything else, an uppercase or misnested one included, shows as written. A backslash right before a marker keeps it as text and is not shown (a backslash before `<b>` shows `<b>`); backslashes right before a marker count in pairs, each pair showing one backslash, so a backslash can stand before formatted words; every other backslash shows as written. A marker becomes an element only in a text node, inside an element that can show formatting, and only from the translation's own word: the markers are read before any placeholder is filled, and each run of words between them is then filled and escaped, so a value a placeholder brings (an address's part, a resolver's answer, a system value) never becomes one, and a key's missing marker takes none. Everywhere else a word reaches, the markers are removed and the words kept, a line break becoming a space between two words: the translatable attributes, the page's `<title>` and description, the link-preview tags, the words handed to the browser's runtime (a call argument such as a toast, a count sentence), and the text inside an `option`, a `textarea`, a `select`, an `optgroup`, a `datalist`, an `svg` or an `iframe` (`TagRegistry::PLAIN_TEXT_TAGS`), where a marked backslash shows without its backslash. The admin panel shows the stored word, markers included.
- **`__enums__`** — a root-level metadata block on a component template that derives variables from a single source key. Each entry maps a derived variable name to a value map plus an optional default. Use `listComponents` at runtime to see what a component exposes.
- **`{{var}}` and `{{$var}}`** — placeholders interpolated from the caller's `data` when a component is inlined. Variable names accept letters, digits, underscores, and hyphens.
- **`{{__system__}}` placeholders** — request-time values (`{{__lang}}`, `{{__current_page}}`, `{{__current_route}}`, `{{__public_folder}}`, and the language-switch form `{{__current_page;lang=en}}`, which is read in an attribute alone). Substituted in text AND in attributes, identically on the served site and in a build, in one pass with the other placeholders — see §4.2 for why that matters. An address naming one of the site's files in the page's language (`/assets/images/shot-{{__lang}}.webp`) shows the default language's file when the page's language has none (§4.2, *A file in the page's language*).
- **`{{word:KEY}}`** — in an attribute alone, a word of the site: filled with the site's word at `KEY` in the page's language, in the same pass as the other placeholders and before the address is checked, identically on the served site and in a build (§4.2). An address that differs by language names its word this way, as a link to a site with one address per language does. A key with no word, and the form in a text, stay as written.
- **Translatable attributes** (`placeholder`, `title`, `alt`, `aria-label`, `aria-placeholder`, `aria-description`: one list, `TagRegistry::TRANSLATABLE_ATTRIBUTES`, which the renderer, the compiler and the commands that copy or remove a node's keys all read) auto-resolve their value as a translation key when it looks like one — two or more groups of letters, digits and underscores joined by dots and nothing else, e.g. `form.contact.placeholder`. A file's name (`Photo.JPG`) or a number with a point has that shape too: prefix with `__RAW__` to keep a value as written. Where an attribute is meaningful on a tag, the visual editor offers it as a translation-key picker rather than a text box — `alt` on `img` and `area`, `title` on `iframe`. Both commands that write nodes (`addNode`, `editNode`) treat these as ordinary optional params: whatever the author chose is stored verbatim, and choosing nothing writes no attribute.
- **URL attributes** (`href`, `src`, `data`, `poster`, `action`, `formaction`, `cite`, `srcset`, `imagesrcset`) get base-URL and language-prefix processing automatically. EVERY placeholder inside them is substituted before the URL policy inspects the value, so the policy sees what the browser will receive (§4.2). A `srcset`, and the `imagesrcset` of a `<link>` that preloads a picture, is a list of files: each file's address gets the same processing and the same policy, its descriptors (`2x`, `480w`) and the commas and spaces between files kept as written. A link's `ping` lists addresses with whitespace between them: each is held to the policy, and none is composed.

This is the single source of truth for page content. Everything the admin panel does ultimately writes back to one of these JSON files (or to `routes.php` / `translate/*.json` / `style/style.css`).

---

## 3. Management layer — the API

Every command runs through one HTTP entry point, at one of two addresses:

```
{GET|POST|PUT|PATCH|DELETE} /management/p/<projectId>/<command>   about a project
{GET|POST|PUT|PATCH|DELETE} /management/<command>                 about none
Cookie: qs_session=…               ← the session, from /management/account/signIn
Authorization: Bearer <token>      ← that session's token, from the same response
Content-Type: application/json
```

A command about a project sent without its marker, `p/<projectId>`, is refused
(`400 project.required`). What is about a person alone is no command: it is answered at
`/management/account/<name>` (*The account door*, below).

Each command declares the verb it is meant to be called with, and the catalogue in
[COMMAND_API.md](COMMAND_API.md) gives them per command. The distribution follows the
obvious convention: a read is a `GET` (`help`, `getRoutes`, `listMedia`), most writes are
a `POST`, and a handful of commands whose meaning maps cleanly onto another verb use it —
`DELETE` for the delete-a-thing commands, `PUT` for a whole-object replacement
(`editInteraction`, `editPageEvent`), `PATCH` for a partial one (`moveNode`,
`setDefaultLang`).

Parameters are read from the query string, the form body and a JSON body alike, but for a
command's secret parameters, read from the body alone and refused in the address (*Secret
parameters* in [COMMAND_API.md](COMMAND_API.md)).

The declared verb is the only one a command takes, with `HEAD` beside `GET`: the dispatcher
reads it beside the command's name, in `<secure>/management/routes.php`, and answers any
other `405 request.method_not_allowed`, with `Allow`, before it asks anything about the
project (§6.2). What every call but `help` must carry is a credential, as the
shipped implementation of the user interface recognizes a caller: the pair above for a
person or, for a program that calls for one, a token of its own in the header alone, with
no cookie (*The account door* and *The shipped implementation*, below).

### How a command is implemented

Each command is a single PHP file under `secure/management/command/`. The file:

1. Reads validated parameters via `TrimParametersManagement`.
2. Performs the operation against project files.
3. Returns an `ApiResponse` (status code + machine code + message + optional `data` / `errors`).

```php
// secure/management/command/addRoute.php
$params    = $trimParametersManagement->params();
$routePath = $params['route'] ?? $params['name'] ?? null;

if ($routePath === null) {
    ApiResponse::create(400, 'validation.required')
        ->withMessage('Route path is required')
        ->withErrors([['field' => 'route', 'reason' => 'missing']])
        ->send();
}
// … validate, create folder + JSON, update routes.php …
ApiResponse::create(201, 'route.created')
    ->withMessage("Route '$routePath' created successfully")
    ->withData($responseData)
    ->send();
```

**One command extends without new commands.** `addComplexElement` dispatches to a registry of **builders** auto-discovered from `secure/src/classes/complexElements/*.php` — each a `ComplexElementBuilder` subclass that turns a wizard config into a node spec (pure: config in, node out, no I/O), which the command splices into the structure under one lock using `addNode`'s insertion helper. A new wizard kind is therefore one PHP file drop: no `routes.php` / `categories.php` / `help.php` edit, no new command, because the dispatcher globs the directory at request time and registers each subclass by its declared `kind()`. What it emits is indistinguishable from a hand-built subtree, so nothing at render time knows the element came from a wizard. A translation key the element names that has no text yet gets the builder's starting text, written where the key has none, its words read by key from `secure/src/translations/<lang>.json`. See [ADMIN_PANEL.md §8.7](ADMIN_PANEL.md#87-complex-element-wizard) for the per-kind catalogue and the client-side half.

The full list of 160 commands is registered in `secure/management/routes.php`. See [COMMAND_API.md](COMMAND_API.md) for the catalogue and a per-command reference (also obtainable at runtime via `GET /management/help`).

### Response shape

```json
{
  "status": 201,
  "code":   "route.created",
  "message":"Route 'contact' created successfully",
  "data":   { "route": "contact" }
}
```

(`data` is shortened here.)

Errors include a structured `errors` array with `field` / `value` / `reason`. Any file or directory the envelope names is relative to the targeted project where it lives inside one, written `<secure>/…` or `<public>/…` under the secure or the public folder, and relative to the installation root otherwise, so a response never discloses where the installation sits on disk nor what a deployment named its folders. A command that acts on a set can also answer `207` when some members succeeded and some did not. Both are specified in [COMMAND_API.md](COMMAND_API.md).

### The installation's configuration — `secure/management/config/`

Everything true of the **installation** rather than of one project lives in one directory. `setup.sh` / `setup.bat` writes the common ones from a menu; the rest are hand edits or machine-written.

| File | Holds | Who writes it |
|---|---|---|
| `cors.php` | which other sites may call the API from a browser (absent: the shipped `cors.php.example`, as it stands) | by hand |
| `categories.php` | every command's category, each category's scope, and which categories are asked of the user interface (*Roles and permissions*, below) | ships fixed |
| `environment.php` | `production` or `development` | setup |
| `hosts.php` | the panel's host and each project's, where the previews have hosts of their own (absent: one address; §7) | setup, or by hand |
| `quota.php` | per-account upload and write rates, small-file caps; and how many answers a project's pages keep (§9.4). How much disk a person may keep is the user interface's (below) | setup |
| `console.php` | whether the raw command runner is offered at `/admin/command` | setup |
| `embed-security.php` | whether the panel shows the Embed Security page (absent: shown); it hides a page, never the policy | setup |
| `import-policy.php` | archive-import limits and the publish allowlist | by hand |
| `embed-policy.json` | the install-wide iframe embed sandbox policy | setup, then by hand |
| `assetCategories.php` | the upload categories | ships fixed |

**No request writes any of them.** A file that is absent stands at what its `.example` says or at the engine's own default, and no request copies one into place; setup does, for `embed-policy.json` when it is missing and for the files its items write. They are code to the account PHP runs as: on a Linux server set up as root it reads them and cannot change them (§8, *Who writes the installation*).

No account, session or setting of a person lives here, nor what a role grants: those are the implementation of the user interface's (*The shipped implementation*, below).

### The user interface

Everything the engine knows about who calls, it asks of **the user interface**: a set of PHP interfaces (`<secure>/src/classes/user/`) that one implementation keeps, called in the same process. The contract is QuickEngine's, at its version 2, under QuickSite's own names (the namespace `QuickSite\`):

| Interface | Methods | Required |
|---|---|---|
| `UserCapabilities` | `contract()`, `offers()` | yes |
| `UserRecognition` | `identify()`, `describe()` | yes |
| `UserAccess` | `allowed()`, `projectCreated()`, `projectDeleted()`, `projects()`, `selectProject()` | yes |
| `UserAccounts` | `operation()` | no |
| `UserMemberships` | `membership()` | no |
| `UserStars` | `starProject()`, `stars()` | no |
| `UserPreferences` | `preferences()`, `setPreference()` | no |
| `UserStorage` | `storage()`, `mayGrow()`, `projectHolds()`, `personHolds()` | no |
| `UserAgentAccess` | `agentAllowed()`, `agentProjects()`, `disconnectAgent()` | no |

- **Which implementation runs.** `<secure>/user/implementation.php` when it is there, whatever it is, and nothing of the example then; otherwise the example's entry, `<secure>/user-examples/implementation.php`, which an installation runs as shipped. No setting chooses: the file being there is the choice. A deployer's folder that cannot be searched is never taken for one without an entry.
- **The one caller.** `QuickSite\People` is the only code that talks to an implementation. On every request it checks that the entry loads and returns an object keeping the three required interfaces and the engine's version of the contract; it then checks every answer against the schema declared beside its method. A wrong answer is never repaired: the request answers the crash answer of its surface (§8, *Error + path disclosure*), a public command included, and one line in the PHP error log names the method, each error's code and its place in the answer, never a value of it.
- **What every entry asks.** Each entry point asks `offers()`, then `identify()`, once, before it reads anything else of the request (`qs_user_boot()`); only what reads nothing about the caller comes before: the host the request is at, where the installation declares its hosts (§7), the HTTPS-only refusal, a CORS preflight and a refused origin, the refusal of another site's request at the panel's JSON endpoint (§8, *CSRF on admin*), and, at the account door, the door's own checks (*The account door*, below). It hands the implementation a read-only `UserRequest`: the surface (`api` for a command and the panel's JSON endpoint, `page` for a panel page and a project's view), whether the request came over HTTPS, its headers, its cookies and the client's address. A page's request holds no `Authorization`, whoever sent it and whatever it held: no page is decided by one, and what signs people in before the panel names them by a cookie or a header of another name. One place differs more, a project's own host: `identify()` is never asked there, a pass the engine made of its answer says who reads, and the `UserRequest` holds neither the cookies nor the `Authorization` sent there (§7, *Previews on hosts of their own*). On an installation of one address `identify()` is asked about a project's page as about any other, and speaks first: a pass is read only where it names nobody, and only an agent's (§7, *The pages an agent reads*).
- **Who calls.** The user id `identify()` answered, or nobody (`qs_caller_id()`). No user id, role or category a client sends is read for it, and a command is handed that id, never the account's record. The answer may name an agent beside the person, a program that calls for them (`qs_caller_agent()`; *An agent that calls for a person*, below).
- **What they may run.** `allowed()`, asked through the engine's one access check, each command with its category (*Roles and permissions*, below). The engine decides it from no role. For an agent `agentAllowed()` is asked too, and the lower of the two answers holds. It keeps each answer for its request, and asks the same again only once it had to wait before it changes a project (§6.2): an implementation answers as things are when it is asked, not from what it read earlier in the request.
- **Which projects are theirs.** `projects()`: the projects a person belongs to, and the one they selected. It is asked once a request (`qs_caller_projects()`), an id whose folder is not on the disk is left out, and everything that lists, opens or shows a project reads that answer: a project's own view (§6.1), the door's `selectProject` and `starProject`, `listProjects`, the panel's header and the project it edits (§7). An agent's are its person's, less every one it is not limited to, and none is selected. On a project's own host, and wherever an agent reads by a pass (§7), it is asked, at every request, about the person the pass names.
- **An agent that calls for a person.** An implementation may recognize one more kind of credential: one a person gives to a program so that it calls for them, and which counts for less than they do. `identify()` then names it beside the user id, which stays the person's: `agent`, with its `id`, its `name` and its `budget`. An optional part, `UserAgentAccess`, says what it was given: `agentAllowed()`, which of the commands named it may run, and `agentProjects()`, the projects it is limited to. **The engine itself keeps it under its person and inside its projects**, whatever the implementation answers. `allowed()` is asked about the person as for any caller, and `agentAllowed()` about the same commands, those open to anyone signed in with them: a command runs only when its person may run it and the agent was given it, in a project that `agentProjects()` names. So a role lowered, a project left or one deleted is true of the agent from its next call, with nothing told to anybody. That the person's account still stands is `identify()`'s alone to say: one suspended or closed has no agents. What it writes is written as its person: asked about and charged as theirs, counted in their windows, and in the history under their id. **What is a person's own is closed to it by the engine**, which asks the implementation nothing there:

  | Where | What an agent gets |
  |---|---|
  | a command | what both answers allow; never a member command (`403 auth.forbidden`, `membership()` not asked). The person's own snippets are not there for it: an id that only they have reads as one nobody has, and saving one there is refused. `switch_to` makes the project and does not select it; and a project it made is its person's, out of its reach until `agentProjects()` names it |
  | the history | a line for each of its commands but the reads that belong to no project, naming it beside its person, and one for each it was refused, 200 an hour at most, which holds nothing of what it sent ([COMMAND_API.md](COMMAND_API.md), *Command history storage*) |
  | the account door | `whoAmI`, which names the agent too, `accountOptions`, `allowance`, `guide`, what it reads to work here, and `disconnect`, by which it ends itself. Any other name, one a deployer adds included: `403 account.not_for_agents`, before `operation()` is asked |
  | the panel's JSON endpoint | `403`, whatever it asks |
  | a page of the panel | nothing: a page's request is handed to `identify()` with no `Authorization`, and to name an agent on the surface `page` is a wrong answer |
  | its projects' pages and files | nothing by its token, for the same reason. It reads them by a link it asks for, `getPreviewLink`: whoever opens the link has a pass to that one project's, for a short time (§7, *The pages an agent reads*) |
  | a command or a name of the door, sent by a page of another origin | `403 request.cross_site`, by any method, an origin the CORS settings allow included (§8); `help` alone is answered, as to anybody |

  The two answers come from the user id and the agent's id alone, as `allowed()` and `projects()` come from the user id. So `agentProjects()` is asked at every page and every file that an agent's pass asks for, up to an hour after the agent asked for its link: `identify()` named nobody in that request, or was not asked, and the two ids are all there is to answer from (§7). It is then the only one that can say that the agent ended with its person: it names no project for an agent whose person's account is suspended or closed, or whose agents ended with a sign-out, as `identify()` names nobody for one's command. An answer that names an agent is a wrong one with nobody, with a `token`, with a cookie to set or clear, on the surface `page`, or from an implementation that does not keep the part, so an agent is never taken for its person by being half understood. Nor by being forgotten: from an implementation that keeps the part, an answer that names a person and no agent for a bearer that begins with the mark below is a wrong one too, since such a bearer is read first and alone. The engine checks the shape of `budget`, how much the agent may spend in all, and holds the agent to it. The implementation says the number at each request, or `null` for none; the engine counts what each command weighs, one for each that is not a read, in the person's own rate file and in the same change as their windows, so that a command either refuses is counted in neither. Once the number is reached every change is refused, `403 quota.agent_budget_reached`, and reads go on ([COMMAND_API.md](COMMAND_API.md), *An agent's number of changes*). `disconnectAgent()` is handed the two ids `identify()` answered for that very request, never one a client sent. An agent's token is the implementation's own; one thing of one shape is the engine's to know: a token that begins with `qsa_` and ends with its check, the first six hexadecimal characters, in lower case, of the SHA-256 of all that stands before them (`qs_agent_token_check()`), is told apart when it was copied wrongly. Where nobody is recognized, a command and the names of the door the engine answers itself then say `401 auth.token_miscopied` in place of their usual `401`, from what was sent alone, so it says nothing of a token that exists. The shipped implementation keeps the part, and lets a person connect one (*Agents*, below).
- **What it tells the engine of an agent connected again.** The engine knows an agent by its id alone. An implementation that takes an agent's credential back, and lets the agent go on under the same id with another one, says so in between, once the former one is dead and before anybody has the next: it calls `qs_agent_previews_end($userId, $agent)` (`secure/src/functions/userInterface.php`), which closes at once the pages the former credential had opened, and takes away the links it had asked for (§7). Without that word they open again from the moment the new credential lives, for whoever held the former, until the agent's first request with the new one: the engine reads the `Authorization` header of each of an agent's requests, and closes then what another had opened. An agent known by something else than that header has the word alone. The credential is drawn at random, 128 bits at least, since a digest of it is kept for two hours after it calls (§7, *What is kept*). One that ends needs none: `agentProjects()` names no project for it, and its next page is refused. Of two credentials alive under one id, each closes what the other had opened as it comes: an agent has one at a time. The function answers nothing, never throws and may be called again. The shipped implementation calls it when a person connects an agent again (*Agents*, below).
- **Who belongs to a project.** An optional part, `UserMemberships`, answers the member commands whole, by one method, `membership()`, handed the command's name, its fields, who calls and the project: eleven act on a project's people, nine are a person's own, about the projects they belong to, are invited to or ask to join. Who belongs and with which role, who may change it, what a person must agree to and what they are told are the implementation's; so are its refusals. A member command is a name, a scope and the fields it takes (`QS_MEMBER_VERBS`, `secure/src/functions/memberVerbs.php`): once `allowed()` has let the caller run it, the engine checks that a required field is there and that each is of its kind, adds the project's name (`project_name`), hands them on, and sends the answer as the command's own. For a person's own, open to anyone signed in, `allowed()` is asked nothing and the method is handed no project: the one it is about is a field, checked for the shape of an id and never for whether it exists, which is the implementation's to say or to keep. Of that answer it checks the general shape alone, as of an operation's at the account door (below): a `status`, a `code` and a `message`, with `data`, `errors` or a wait (`retry_after`, sent as `Retry-After`) when it has any, and no cookie, since a command sets none; a status of 204, 205 or from 300 to 399, or `data` that is a list, is a wrong answer. The *Project members* page draws who is there, who waits and what it offers from the `data` of `listMembers` and `getProjectRoster`, as `help` describes them: what an implementation leaves out of them, the page does not offer. The panel asks `listMyMemberships` once for each page, before its first byte (`AdminRouter::myMemberships()`), and draws from its `data` the person's role and the menu's counts; a page is drawn all the same when that answer is a refusal, with neither. **Without the part**, each of the twenty answers `404 memberships.not_kept`, and the panel draws no menu entry, no count and no block on the Dashboard about members; the *Project members* and *My memberships* pages, opened at their address, say that this installation does not manage who belongs to a project.
- **What they chose of the panel.** Two optional parts keep what is a person's alone and grants nothing. `UserStars` keeps the projects they starred: `stars()` is read among the person's `projects()`, and a star on any other project is dropped. `UserPreferences` keeps what they chose of the panel itself, a list of `{name, value}`: the engine declares every name and the values it takes (`QS_PANEL_PREFERENCES`, `secure/admin/functions/panelMenu.php`: one, `menu_mode`, the menu the panel draws, `simple` or `advanced`), and the implementation stores short text under a short name and holds no rule. A name the engine does not declare, or a value its name does not take, in an answer is dropped and reads as not chosen; a name twice is a wrong answer. A panel page asks both once, before its first byte (`AdminRouter::panelChoices()`), and the door's `starProject` and `setPreference` write them. Without `UserStars` no page draws a star; without `UserPreferences` the panel draws its whole menu, with no Mode row and no chooser. What somebody may run is asked of `allowed()` as ever, whatever is chosen.
- **How much they may keep.** An optional part, `UserStorage`, holds a person to a total on the disk. The engine measures what a project takes and knows nothing more: whom those bytes are charged to, how much that person may hold and who may read their figure are the implementation's. `mayGrow()` is asked, for the caller, before a write that adds a copy's worth of bytes, with the project they land in and their net growth, or with no project for what is the caller's own: their snippets, and a project they are about to make. Zero bytes asks whether the person charged is over their total already: before a small edit, before a project is made, and of a build once it is on the disk. It answers whether the write goes on and, with a refusal, the figure of the person charged when this caller may read it. `storage()` answers a person's own figure: their total, or `null` for no limit; what counts against it, this installation's own entry first, then what other apps hold of the same total; and the projects charged to them, which *My total space* lists on the Dashboard and the *Builds* page reads. `projectHolds()` and `personHolds()` tell it what a project holds, once a command that added, freed or moved bytes has ended or a page has measured it again (after an upload, an edit or a file moved, the last measure and what was written since), and what a person's own snippets hold, once a command has changed them: the whole size, never a change. An implementation keeps those figures, or keeps none and asks the engine as it answers, by two functions of `spaceUsage.php`: `qs_project_size()`, which measures afresh the project a write being asked about lands in, and `qs_personal_snippets_space()`. No project is measured before a question unless it is asked for that way, but for the one a build has just been written in. One put in place on an installation that has projects has been told of none of them, and asks for each. A project or a person's snippets the engine cannot read whole are told as nothing at all, never as a smaller size: the figure told before stands. The limit is soft: nothing is reserved between the answer and the write. A `mayGrow()` that throws or answers wrongly refuses the command with the crash answer, and the command undoes what it did; a fault of `storage()` stops the request that asked; what `projectHolds()` or `personHolds()` throws changes no answer, and PHP's error log says it. **Without the part** there is no limit: nothing is asked and nothing told, and the panel draws no *My total space* and no space section on *Builds*. What each write is held to is in [COMMAND_API.md](COMMAND_API.md), *Per-user resource limits*. A small edit is asked about in the middle of the command, while the project is held (§6.2): an implementation answers from what it knows, and never by a request that changes the same project here, which would wait for its own answer.
- **What it is told.** `projectCreated()`, once every file of a new project is written; `projectDeleted()`, once the folder of a deleted one is set aside and before its files are removed. That says the id alone, so an implementation that keeps members is handed `deleteProject` by `membership()` just before, with the project's name and who deletes it, to tell the project's people; its answer changes nothing. Who belongs to a project is the implementation's to keep: nothing in the project's folder says it. If creation stops before the call, the engine removes the folder it marked when it made it at request shutdown. Once the call begins, shutdown leaves the folder in place because the implementation may already have recorded its owner. When the implementation faults there, the engine undoes what it did on the disk, the new folder removed or the one set aside put back, and the request ends on the crash answer.
- **What it asks of the engine, to delete a person.** The accounts, and who owns a project, are the implementation's; the engine keeps the projects' files and a few things of a person's outside every project. Three functions settle it, for a person who asks for it, or for another application of the same people, such as a hub, at an operation of the implementation's own that it authenticates itself:

  | Function | What it does | What it answers |
  |---|---|---|
  | `qs_person_kept($userId)` (`secure/src/functions/userInterface.php`) | *Can they go?* It changes nothing | what the engine keeps of them outside every project, as words: `snippets` (their own), `previews` (the passes and tickets that open them, their agents' included), `rates` (how much they sent lately). None when there is nothing. The words may grow with what QuickSite does: one you do not know is something kept |
  | `qs_projects_delete($projects, $deletedBy)` (`secure/src/functions/projectDeletion.php`) | deletes projects, as `deleteProject` does one: all are set aside before any goes, and the implementation is told of each (`projectDeleted()`) | `outcome`: `deleted`; `busy`, with the project in use, none deleted; `failed`, when the implementation threw as it was told, with those that had gone in `deleted`; `refused`, for what is no project's id, none deleted. `unknown` names the ids no folder has here, and `aside` a project that could not be put back under its name |
  | `qs_person_gone($userId)` | removes what the first one names | what is left of it, in the same words. None when all of it went; PHP's error log says where the rest is |

  **None of them asks whether it may**: whoever calls has decided it, and no address of the engine's reaches them. The order is the projects, then the person, so that no project is ever left to nobody, and asking again does no harm: what is gone already is no fault. Between the question and the deletion somebody may have come into a project, so the implementation looks again just before it deletes. A lock the implementation holds as it calls must not be one that its own `projectDeleted()` or `membership()` waits for. What stays, and is in neither answer: the lines of the commands' history, which hold the user id and no name of theirs, and the id and the name of an agent that called for them, those of the security trail, which hold the address and the browser of the request too, and, where the installation declares its hosts, for a few minutes the mark that ended their own passes, a time under the start of a hash.
- **What a person is called.** `describe()`, asked about user ids, once about everybody an answer of the engine's names: the history answers the name each has as it is read, and `null` for an id nobody has. The command log and the security trail say who acted by the id, never by a person's name; an agent that called for them stands beside, in the log by its id and the name it had then, in the trail by its id alone ([COMMAND_API.md](COMMAND_API.md), *Command history storage*).
- **What an implementation sends.** Nothing by itself: a header, a cookie, a status or a text it sets while it is called is dropped. The cookies its answer asks for are written by the engine, each with `Path=/`, `HttpOnly`, `SameSite=Lax`, `Secure` over HTTPS, and no `Domain`.

The shipped implementation answers from the accounts, the sessions, the projects' rosters and the roles this section describes next: it recognizes a page by the session cookie alone, and a call to the API by the cookie and the session's token together, or by the token of an agent, a program a person connected to their account, alone (*Agents*, below).

### The account door

What is about a person alone — signing in and out, registering, the first account, a password change, an account's deletion, the list of an account's sessions, the search for somebody by their name, the people a person works with — is no command. It is answered at one address, `/management/account/<name>`, the **account door**: `public/management/index.php` hands any address under it to `secure/src/functions/accountDoor.php` before the command dispatcher is reached.

```
POST /management/account/<name>   (GET for whoAmI, accountOptions, allowance and guide)
  │
  ├── the request's own checks, in a fixed order, nothing of the implementation loaded:
  │     a POST from a page of another origin       → 403 request.cross_site
  │     the method                                  → 405 request.method_not_allowed
  │     a POST with fields in its address          → 400 request.fields_in_address
  │     the body: dropped, of another type, not UTF-8, no JSON object → 413 / 415 / 400
  │     the address: one name of an operation's shape → 404 account.unknown
  ├── the user interface asked: offers(), then identify()
  ├── an agent that calls for a person: from a page of another origin → 403 request.cross_site
  │     any name but whoAmI, accountOptions, allowance, guide and disconnect → 403 account.not_for_agents
  ├── whoAmI, accountOptions, allowance, selectProject, starProject, setPreference, disconnect, guide
  │     → answered by the engine
  └── any other name → operation(), the implementation's answer, its shape checked;
        the cookies it asks for written by the engine
```

| Who | Answers |
|---|---|
| **The engine's door** (`accountDoor.php`) | the request's own checks; what an agent is refused; the eight names it answers from what the user interface answered (who calls, what is offered, how much they may keep, the selected and the starred projects, a preference, an agent's own end and its guide); the envelope, the cookies, `Retry-After`, `WWW-Authenticate: Bearer` on a 401. It knows none of the other operations, and compares no name a person asks with a list. |
| **The implementation of the user interface** (`UserAccounts::operation()`) | every other name: which it offers, what it takes, what it keeps, what each refusal says. Refusing a name it does not offer is its own answer. |
| **The shipped implementation** (`<secure>/user-examples/`) | twenty-three names: the thirteen the panel's pages ask, and ten about the agents a person connects (*The shipped implementation*, below). A deployer's own implementation answers its own. |

**A POST from a page of another origin is refused by the door, whatever the CORS settings allow** (an `Origin` naming another origin than the panel's, or `Sec-Fetch-Site` saying `cross-site` or `same-site`). An origin `cors.php` lists may call commands for a person, which also need the session's token; the door is where a session's cookie is set, and every operation an implementation answers takes POST so that this refusal covers each of them (the four names that take GET are answered by the engine). A script or another server sends neither header and passes; an operation meant for one authenticates it itself. Because nothing of the implementation is loaded before these checks, a request they refuse answers the same on an installation whose implementation cannot be used, sets no cookie and names nobody.

The door writes no entry in the command log. No command may be named `account` or `p`: those two path segments are the door's and a project's marker. Where the installation declares its hosts, an answer that clears a cookie of somebody the engine had recognized, as a sign-out's does, or replaces its value, as a password change's does, also ends their previews (§7). So does an operation of theirs that fails half way, which may have ended their session first. [COMMAND_API.md](COMMAND_API.md) (*Authentication*) gives every name and answer a client meets; `help`'s `authentication` entry says the same to a caller.

### The shipped implementation

An installation without `<secure>/user/implementation.php` runs the example the repository ships, `<secure>/user-examples/`. It keeps the accounts, the sessions, their settings, who belongs to each project and what each role grants, and **the engine holds none of them: no username, no password hash, no session, no project's members, no role's rights**.

| In `<secure>/user-examples/` (shipped) | Holds |
|---|---|
| `implementation.php` | the entry: the loader of its classes (`autoload.php`), then the implementation |
| `classes/` | the parts: `AccountsAndSessions` (what it offers, who calls, what it answers at the door), `AccountAnswers` (each operation's fields and refusals), `Accounts`, `Sessions`, `Passwords`, `Logins`, `Browsers`, `SignInLimit`, `RegistrationLimit`, `LookupLimit`, `ClientAddress`, `SetupKey`, `Settings`, `Files`, `Contacts` (each account's list of the people it works with), `AgentTokens` (the agents each person connected: their file, the steps of a connection, what a token is recognized as and what ends it) and `AgentOperations` (what the door is asked about them), `RolesAndMemberships` (what a person may run, from the role a project's roster gives them, the projects they belong to, and what is theirs alone: the project they selected, their stars and their preferences, kept in their own file beside their projects), `Memberships` (each project's roster and each person's side of it, the only code that opens those files) with `MembershipsFault` (why a change of a roster was not made), `MembershipAnswers` (what it answers each member command: who may do what to whom, what a person must agree to, the notices a change leaves, every refusal), `Roles` (the six roles, their order and what each grants), `Storage` (whom a project's bytes are charged to, its owner; what counts for a person, the projects they own and their own snippets; and the one figure everybody is held to, `storage_bytes`), and `Implementation`, which puts the parts together: the three required interfaces, `UserAccounts` (the door's), `UserMemberships` (the member commands'), `UserStars`, `UserPreferences`, `UserStorage` and `UserAgentAccess` |
| `settings/accounts.php.example` | the shipped settings, read as the defaults |
| `settings/roles.php.example` | what each role grants, and what an agent may be given at all, read as the lists that apply (*Roles and permissions*, below) |

| In `<secure>/data/user-examples/` (written as it runs; git ignores it) | Holds |
|---|---|
| `accounts.json`, `accounts.lock` | the accounts, in the order they were made |
| `sessions/<SHA-256 of a session's id>.json`, `sessions.lock` | one file per session |
| `memberships/` | who belongs to each project, and each person's side of it ([PROJECT_STRUCTURE.md](PROJECT_STRUCTURE.md), *Who belongs to a project*) |
| `contacts/<SHA-256 of a user id>.json`, `contacts.lock` | each person's own list of the people they work with (*The people one works with*, below); somebody who keeps nobody has no file |
| `agents/<the first 16 characters of the SHA-256 of a user id>.json`, `agents.lock` | the agents each person connected, and what their form starts from (*Agents*, below); somebody who connected none, and kept no default, has no file |
| `sign-in-limits.json`, `registration-limits.json`, `lookup-limits.json`, each with its `.lock` | the counts of the three limits |
| `setup-key.txt`, `setup-key.lock` | the first run's setup key, while no account exists |
| `trail-key.txt`, `trail-key.lock` | the key of the digest a refused sign-in records in the security trail |

A file is read whole and changed only under its lock file, written to a temporary file beside it and renamed over it, so a reader that takes no lock sees the old file or the new one. A file that is there and cannot be read, or does not fit its shape, stops the request with one line in PHP's error log naming the file, never a value: it is never read as absent, so an accounts file that cannot be read never opens the first run again.

**An account** is one entry of `accounts.json`. It holds these six fields and no other: an entry with one more, or without one, does not fit the file's shape and stops every request, PHP's error log naming the file and the field's place in it.

| Field | Means |
|---|---|
| `user_id` | `usr_` and 32 hexadecimal characters, drawn: the public, opaque id every roster and every request names |
| `display_name` | 1 to 100 characters: what other users see |
| `login` | the username, **assigned, never chosen** (four consonants, an underscore and six digits; no vowel, so that no username spells a word), private to its owner, kept in lower case and typed in any; `null` for an account with no username. One of another shape, 3 to 32 lowercase letters, digits, underscores and hyphens, signs in just the same |
| `password_hash` | bcrypt at cost 12; `null` marks an account with no password here, whose sessions are made by a platform that embeds QuickSite: it cannot sign in at the door, and a password change or a deletion answers `account.managed_elsewhere` |
| `generation` | the kill switch: each session records it, and so does each agent, and one whose account has moved past it is refused, so raising it by one ends every session and every agent of that account at once. Signing out everywhere and a password change raise it |
| `status` | `active` or `disabled`, a hand edit. Disabling **suspends**: the account's sessions and its agents are refused, not ended, so re-enabling lets any still within its limits carry on |

A credential is the username and the password; public identity is the display name plus the user id, and there is no email field — a system with no mailer could neither verify nor use one. Nobody chooses a username, so registering reveals no taken name, and the username is handed only to the person who made the account — in the door's answer, once, and kept by that browser until a sign-in there, 24 hours at most ([ADMIN_PANEL.md](ADMIN_PANEL.md) §9.14).

**Who belongs to a project** is no part of an account. Each project has a **roster**, a file of its own: its owner, its members with their role, the invitations and requests that wait, and whether anybody may ask to join (§7). It decides what each of them may run there. Each person has a file too, drawn from the rosters and never ahead of them, which lists their projects, so that a request reads one small file however many there are; it also holds what is theirs alone: their notices, the project they selected, the projects they starred, and the menu they chose, simple or advanced. None of these four gives anybody access, or takes it away. Every file, and how to correct one by hand, is in [PROJECT_STRUCTURE.md](PROJECT_STRUCTURE.md), *Who belongs to a project*.

**A session** is a file of its own: the user id, the generation, the session's token (32 random bytes in hexadecimal, what a client sends back as `Authorization: Bearer`), when it signed in, when it was last used, and the names of the browser and the system that signed in. Its id, 32 random bytes, is the cookie's value and is kept nowhere else: the file is named by its SHA-256, so the folder's listing grants nothing. The cookie is `__Host-qs_session` under HTTPS (a browser takes it only from this host, over HTTPS, with no `Domain`) and `qs_session` over plain HTTP, its `Max-Age` the idle limit.

- **Only a sign-in makes a session.** A cookie naming no session, a session past a limit, of an account gone or of a passed generation is nobody, and the answer clears the cookie: a caller that ignores cookies — a script, a scanner, a crawler — leaves no file behind.
- **Two limits**, each a setting: `session_idle_minutes` without a request (a day as shipped) and `session_lifetime_hours` from the sign-in (thirty days), however active the person is. There is no "remember me": every session survives a browser restart within them. A request writes the last use, and sends the cookie again, at most once a minute (or once in half the idle limit when that is shorter).
- **A page is recognized by the cookie alone, a call to the API by the cookie and the token together**: a page of another site can make a browser send the cookie, but can neither read nor send the token, which is what keeps a cookie-authenticated API safe from cross-site request forgery. An agent's token is in no cookie, so a browser attaches it to nothing by itself.
- **A password change** keeps the session that asked under a new id, given the new generation, so whoever had taken its cookie loses it, and every other session of the account ends, with every agent. **Signing out everywhere** raises the generation and ends this session too.
- **The sweep** removes the files of the sessions already refused, a thousand at most a pass: on one sign-in in `sweep_one_in`, once that sign-in is answered, where the server lets PHP answer first (PHP-FPM), and otherwise on demand from `php secure/tools/session-sweep.php`. It is a script rather than a command on purpose — clearing the session store is installation-wide, and authority in QuickSite is per project, so no principal could authorize it. The credential is filesystem access to the server. Each pass goes over the people's agents too, takes out those that ended more than thirty days ago, and writes down the ends that nobody had seen (*Agents*, below). The same tool sweeps the sessions of a previewed site's visitors (`<secure>/tmp/visitor-sessions/`, ADMIN_PANEL.md §9.5), and the tickets and passes to the previews (`<secure>/tmp/preview-passes/`, §7).

**The settings.** The shipped values are `<secure>/user-examples/settings/accounts.php.example`, read as the defaults; a deployer changes a key in `<secure>/user/settings/accounts.php`, which returns only the keys it changes. A key unknown, of the wrong type or out of its range, in either file, stops every request with a line in PHP's error log naming the file and the key, never the value.

| Key | Shipped | Means |
|---|---|---|
| `sign_in` | `true` | whether signing in is offered, once an account exists. Off, nobody signs in: a session opened before lives until one of its limits ends it, and signing out (everywhere too) stays offered |
| `sign_in_elsewhere` | `null` | where the panel sends a person nobody recognizes while `sign_in` is off: an address, or `null` |
| `account_elsewhere` | `null` | where a person's account is kept, when it is elsewhere: the panel's account menu leads there and its own account page is not shown |
| `register` | `false` | whether a person may register an account once one exists (setup's item 5 sets it) |
| `change_password` | `true` | whether a person signed in may change their password |
| `delete_account` | `true` | whether a person signed in may delete their account |
| `password_min_length` | 12 | from 1 to 72 characters; a password holds at most 72 bytes, all bcrypt reads, and no NUL character |
| `max_accounts` | 0 | the most accounts there may be; 0 is no limit |
| `storage_bytes` | 0 | how much one person may keep on the disk, in bytes: every project they own, with its backups, exports and build, and their own snippets. The same figure for everybody; 0 is no limit (setup's item 7 sets it) |
| `register_per_address_per_minute` | 3 | registration attempts per address in a minute; 0 is no limit |
| `register_per_hour` | 1000 | accounts registering may make in an hour, every address together; an attempt that makes none takes no place |
| `sign_in_failures_per_address` | 20 | failed sign-in attempts from one address in one window, whatever usernames they name; past them that address is refused until the window ends; 0 turns the count off |
| `sign_in_window_minutes` | 15 | the window, opened by an address's first attempt |
| `find_people` | `true` | whether a person signed in may search the accounts by a display name, to invite somebody. Off, whoever invites types the person's user id |
| `find_people_limit` | 30 | the searches one person may make in one window, whatever each finds; past them a search is refused until the window ends; 0 is no limit |
| `find_people_window_minutes` | 60 | that window, opened by the person's first search; 0 is no limit |
| `session_idle_minutes` | 1440 | from 5 to 43200: how long a session lasts without a request (setup's item 10 sets it) |
| `session_lifetime_hours` | 720 | from 1 to 8760: the longest a session lasts from its sign-in |
| `sweep_one_in` | 10 | a sign-in in this many also sweeps the sessions already refused, and the agents that ended long ago; 0 never |
| `agent_tokens` | `true` | whether a person may connect an agent. Off, none is offered, and those that exist are refused while it is |
| `agent_tokens_each` | 5 | from 1 to 50: the most agents one person has that live or wait to be connected |
| `agent_connect_minutes` | 10 | from 1 to 60: how long each step of a connection waits for the next one |
| `agent_idle_minutes` | `[60, 120, 240, 480, 1440]` | the times without a request a person may choose among, after which an agent ends: one to six, each from 5 to 43200. None counts for longer than `session_idle_minutes`: a longer one is cut to it |
| `agent_idle_minutes_chosen` | 240 | the one of them chosen for a person who has kept no default; one that is not in the list stops every request |
| `agent_changes` | 100 | the number of changes chosen for a person who has kept no default; cut to `agent_changes_most` |
| `agent_changes_most` | 10000 | from 1: the most changes a person may allow one agent, and the most one there is may make, whatever it was given; the least is 0, an agent that only reads |
| `agent_token_days` | 30 | from 1 to 366: how long an agent stays connected however much it is used. Never longer than `session_lifetime_hours`: it is cut to it |

**Sign-in attempts are counted twice**, each in one locked step before its password is checked, so simultaneous attempts get no more than what is left: per username (5 free, then a wait of 30 seconds doubling up to an hour) and per address (`sign_in_failures_per_address` in `sign_in_window_minutes`), whatever username an attempt names. A success clears its username's count and gives its address back its own attempt alone. An IPv4 address counts whole and an IPv6 one by its first 64 bits; a password change and a deletion count on the account's username, the first run's attempts on the caller's address, and the registration limit keys its addresses the same way. The address is the connection's own (`REMOTE_ADDR`): behind a reverse proxy the server restores the visitor's address from the proxy it trusts (nginx's `real_ip` module, Apache's `mod_remoteip`), or an installation that cannot sets `sign_in_failures_per_address` to 0, as every visitor would share the proxy's. While the store of these counts cannot be read or written, each attempt waits 2 seconds and goes on, and each such attempt goes to PHP's error log and the security trail. The registration limit's store is held to the same rule, and so is the search's (*The people one works with*, below). A deployer's own implementation brings its own limits.

**The first account** is made by the first run: while no account exists the implementation offers it alone (`first_run`), and every admin URL renders `/admin/setup`. The page asks the door for a **setup key**, which the implementation writes to `<secure>/data/user-examples/setup-key.txt` (32 random bytes in hexadecimal) and whose place it answers counted from the secure folder, so the secure folder's real name stays out of the answer. Being able to read that file is the authorisation — filesystem access to the install, strictly stronger than any account it can mint — so no default credential ships and no command line is required. The key is compared in constant time, a wrong one costs an attempt, and it is removed once the account is made; two first runs at once make one account. Registering never makes the first account, and the first run comes back, with a new key, only once every account is gone.

That first account belongs to no project: its first one is made with the Dashboard's **New Project**, left blank or from a site template ([ADMIN_PANEL.md](ADMIN_PANEL.md) §9.23). The project folder the download ships, `<secure>/projects/quicksite/`, is QuickSite's own site. It has no roster, so it belongs to nobody and is served to nobody.

**The people one works with.** Bringing somebody onto a project asks for their user id, and two things at the door give it, each answering only someone signed in.

- **The search** (`findPeople`, offered while `find_people` is on) answers the user id and the name of each account whose display name is the one typed, whole and in any case: never a username, and nobody for a part of a name. Every search counts before the accounts are searched, one that finds nobody included (a name that cannot be one is refused first, and counts nothing): a person may make `find_people_limit` in a window of `find_people_window_minutes` opened by their first, and the next is refused with the wait until it ends. Inviting a team takes a handful of searches, collecting who has an account thousands. A person is kept in that count by the SHA-256 of their user id. While its store cannot be used, each search waits 2 seconds and goes on, said in PHP's error log and the security trail.
- **Their own list** (`listContacts`, `addContact`, `removeContact`) holds the people a person put there, which the panel does once they have named somebody to a project, 200 at most, each a user id, the name as it was given and when they were added. Nothing is looked up when somebody is added nor when the list is read, and no answer says whether an id is an account's: a list tells its owner nothing they did not put there, which is what keeps a convenience from becoming the directory the search by a whole name exists to prevent. A name that changed since stays as it was until the person is added again.

**A deleted account leaves every list**: once it is out of the accounts' file, its own list is removed, and its line in every other. A list that cannot be read or written then is named in PHP's error log and left, and the account is deleted all the same; a line left there names nobody, and an invitation to it is refused. The file of their agents goes at the same moment: their tokens stand for nobody from the account's end on, whether it could be removed or not. What the engine keeps of the person outside every project, their own snippets first, is removed then too (`qs_person_gone()`, *The user interface*, above).

**An account that owns projects goes with them, or not at all.** A project nobody owns could never be deleted nor handed over, so the deletion is refused first, and says which projects may go with the account, those nobody else is in, and which are to be settled before, by hand, because somebody is, or because the person may not delete them. The person sees the list and agrees to it; what is sent back is that list, and it proves what they saw. The server makes its own again, and deletes nothing when the two differ. All of it is decided at once: the accounts' lock is held from that look to the account's end, and whoever makes a person the owner of a project (`projectCreated()`, `transferOwnership`) holds it too, so a project made or handed over meanwhile waits, and finds nobody; the rosters of the projects are locked together, so that nobody comes into one. What may have to be waited for comes before that lock, since everybody who registers or makes a project waits for it: the lists are made once, a change that was cut short is finished, and each roster that names the person is waited for, one still in use after ten seconds refusing the deletion with nothing deleted. Under the lock, what begins after that look is waited for still: a roster taken since, and for about a second a file in use, or another deletion of the same project. The projects are told gone, the account is removed, and the files go last. Whether the person may delete each project is asked of the implementation the installation runs, as for the command: an entry of a deployer's that hands everything to the shipped one, and says no to `deleteProject`, is followed here too. Cut short, it leaves the account with what it still owns, whole, and asking again ends it; or no account, and files nobody owns, set aside ([PROJECT_STRUCTURE.md](PROJECT_STRUCTURE.md), *A folder named `.removing-<projectId>`*).

Nothing anywhere creates, disables, or deletes an account **for someone else**. A person is parted with per project (`removeMember`, §7) or, at the operator level, by editing the accounts file — `status` and `generation` are hand edits with no operation behind either.

**Agents.** A person signed in may connect a program to their account, an AI assistant for one: it then calls the API for them with a token of its own, and never does more than they may (*The user interface*, above). The engine holds it to that. The shipped implementation keeps what its person chose for it (`AgentTokens`): a name, which the history of its projects shows; one role below the owner's; the projects ticked, never all of them by a word, so that one made or joined later is not among them; how long it may go without a request; how many changes it may make in all; and whether it may be used only from the address it connects from.

- **Its token never passes through the person.** A connection is four steps at the account door ([COMMAND_API.md](COMMAND_API.md), *Connecting an agent*). The person makes a connection code and gives it to their program. The program comes with it, and is answered a number of six digits and a value that proves, later on, that it is the same program. The person confirms the request whose number is the one their program tells them, or refuses it. The program comes back, and its token is drawn in that very request, answered that once, and kept nowhere. Each step waits for the next one for `agent_connect_minutes`. A code serves one program: another that comes with it is told that nothing waits under it, and the person is told that somebody else had their code, however late, until a new one is made.
- **Nothing that opens anything rests on the disk.** The token (`qsa_…`), the code (`qsc_…`) and the value that proves the program (`qsr_…`) are each drawn from 16 random bytes, end with their check, and are kept as the SHA-256 of the whole value. A token carries the 16 characters that name its person's file, so no folder is searched for it.
- **It is recognized on the API alone, and before anything else.** A bearer that begins as an agent's token does decides by itself who calls. Whether it lives, has ended or never was, a session's cookie sent beside it is not read, and is neither renewed nor cleared.
- **What ends it, each at once:** no request for as long as its person chose; `agent_token_days` since it connected, however much it is used; its person; itself, by `disconnect`, once its work is done; a password change or signing out everywhere; and its account's end. Neither of the two times is ever longer than a session's own, but they count from its own connection: an ordinary sign-out leaves it, and it may outlive the session that connected it, up to its last end. Signing out everywhere ends them all, as a password change does. A suspended account's agents are refused for as long as it is. The time of its last request is written once a minute at most, so it may end a minute early, never late. An end is written down the first time anybody sees it, and the token's digest goes with it, so that a clock set back afterwards does not bring it back. What it had opened of its projects' pages ends with it, from the next page or file (§7, *The pages an agent reads*).
- **What it may do** is asked beside what its person may do, at each request: in a project it was given, the categories its role grants among those the roles' file lists for agents (*Roles and permissions*, below).
- **Where it is used from** is kept for its person: the address it connected from, the one of its last request, and the last request that came from another address than the first. It is the address the web server gives: behind a proxy that does not restore the visitor's, every agent has the proxy's. An agent held to the address it connects from is nobody anywhere else, and its person is told that a request came from there; an IPv6 address counts by its first 64 bits. It is held so for its commands alone: a link to a page that it asked for opens from any address (§7).
- **One that has ended is kept thirty days,** fifty a person at most, with when and how it ended. Its person may connect it again until then, as they may one that lives: a new code is made, the former token is dead from that moment, with the pages it had opened (`qs_agent_previews_end()`, *The user interface*, above), and it goes on under the same id, so the history and what it has spent of its number go on too. Or its person may remove it before, and then nothing connects it again: decided under the agents' lock, so one connected again a moment before stays. What it did is the engine's record, and stays. A person's file that is edited by hand into something else leaves their agents to nobody until it is put right, and touches nobody else's.

**An agent reads how to work here from the installation itself,** `GET /management/account/guide`: one tracked text, `<secure>/admin/texts/agent-guide.md`, which the engine fills at each request (`agentGuide.php`). What it says the agent may run is asked of the one access check, command by command, with what a command asks for besides (`cloneProject` makes a project), so it lists no command whose call would be refused for want of a right, and it changes with its person's rights. An agent takes this text for its instructions, and a name in it is what somebody typed: each name stands between quotes on one line, and the text says that it is a name and no order.

**The panel shows them on every page.** The router asks the list once for each page, in the process, before its first byte (`AdminRouter::agentAccess()`), and puts beside it what each agent has spent, which the engine counts. While one is connected, asks to connect or has made its changes, the header says so, in both menus; and so it does of one that was connected with a code somebody else came with too, up to `agent_connect_minutes` after. A list that is refused, fails or has another shape draws no mark, and the page all the same; a slow one holds the page, as any answer of the user interface does. *Logout* leaves an agent connected, so it asks first what becomes of those that live. Where the interface offers the list and not `revokeAgentToken`, there is nothing to choose: the person is signed out, and the sign-in page says that an agent may still be connected. A session that is over, or a list that doesn't come within a few seconds, keeps nobody signed in: when the header said that an agent was connected, the sign-in page says that one may still be. *Logout everywhere* ends them, and asks nothing.

**The visual editor says that one is at work,** to every member of the project, whoever may not read its history included. Nothing is declared for it: a project's command log holds each change with the agent that made it, and the panel's endpoint reads the end of that log (`agentsAtWork.php`). An agent is at work from its first change of the project until two minutes after its last, or until it disconnects itself: the account door notes when beside what the agent has spent, and in a project that the agent changes after that, connected again or with a change that was still under way, it is at work again. An agent that its person disconnects is said for the rest of its two minutes, since that is an operation of the implementation's, which the engine doesn't tell from another. So is one whose person has just left the project, though it is refused already. A change is a command that succeeded and that the write rate counts, a backup or an export among them; what was refused starts nothing. What is answered is the agent's name, its person's, whether that is the caller, how much longer it is said to work, and when any agent last changed something: never a line of the log, a command, what was sent or an id. The day's file is never read whole: its last megabyte at most, from the end, and yesterday's when today's holds no change older than two minutes, so what a question costs does not grow with the day; and what was sent is passed over, not decoded, whatever its size. It is a courtesy and no guard: a member who writes more than that in the log within two minutes hides an agent from the editors until its next change.

Agents are offered, and their tokens recognized, only where the implementation that runs keeps `UserAgentAccess`. An entry of a deployer's own that hands everything on to the shipped implementation, written before that part, knows none: to have them it hands the part on too, and `identify()`'s answer as it is, `agent` included: an answer written again without it is a wrong one, and the program's requests stop.

### Roles and permissions

**What a person may run is asked in one place.** `qs_caller_allowed()` (`secure/src/functions/AuthManagement.php`) takes commands, and a project or none, and answers which of them the request's caller may run. It knows no role and takes no user id: the caller is the one the user interface recognized, and the answer is the user interface's.

```
command → its category, and that category's scope (categories.php)
        → a global category open to anyone signed in: allowed, nothing asked
        → any other: allowed(), asked about who calls, the project the address
          names or none, and each command with its category
        → for an agent (The user interface, above): agentAllowed() too, about
          all of these, in a project it is limited to; a member command, never
```

The dispatcher asks it before a command's file is included; `/admin/api` about every command an arm runs, a panel page about every command there is, a project's in the project being edited, and, in each of the person's projects, about `getBuild` for *My memberships* and `deleteProject` for the Dashboard, all before its first byte ([ADMIN_PANEL.md](ADMIN_PANEL.md) §1); a workflow about each command it reads the project with; and the commands that deal in a project's keys about the two that set them, `setOAuthCredentials` and `setApiKey`, as well: those that carry the real ones or remove what does (`build`, `exportProject`, `downloadBuild`, `downloadExport`, `deleteBuild`) and those that say where one stands (`listOAuthProviders`, `listApiEndpoints`, `getApiEndpoint`, `editApi`, `deleteApi`). What names a project's APIs outside those asks about `listApiEndpoints`: `getBuild`, for a build's, and a page in the editor's live-data mode, for a wrong setting (§9.4). Commands of one scope are one question, however many they are, and an answer is kept for that request alone. Nothing is asked about a call from nobody, of a command in no category, or of a project's command that names no project, misspells its id or names one that does not exist: each is refused, the last with the same `403 auth.forbidden` as a stranger's project, so no answer says which ids are real. Nor is anything asked, for an agent, about a member command or in a project it is not limited to.

`categories.php` gives every command exactly one category, and gives each category a scope:

| Key | Means |
|---|---|
| `scope` | `project` — its commands act in the project named in the URL, and are always asked about, in that project · `global` — they act on no project, or on one that does not exist yet |
| `access` | global categories only: `any` — anyone signed in may run them, and nothing is asked but about an agent · `grant` — the user interface is asked, with no project. Any other value, or none, counts as `grant` |
| `commands` | the command names in this category |

The global set is deliberately small: `help` (which answers before a sign-in too), `getLanguageList`, `listSiteTemplates`, `listProjects` and the nine commands about one's own memberships are `any`, `createProject` and `importProject` are `grant`. Nothing a person holds in one of their projects grants a global command, because "owner" is a fact about one project and cannot authorize an action that has no project. Anything installation-wide — applying an engine update, mapping a domain to a project — is therefore operator-side, or expressed as a project-scoped action on the project it affects. Global reads show a caller only the projects that concern them: `listProjects` and `listMyMemberships` those they belong to, `listMyInvitations` those that invited them, that they asked to join or that a notice is about; and `getLanguageList` returns the installation's language list, which names no project. There is no all-projects view. A global command runs with no project at all: none reads the one the caller selected in the panel (§7).

**The shipped implementation answers by role.** A person holds one role in each of their projects, read from that project's roster at every request, and a role grants categories, never a command by its name. While a roster is wrong nobody may run anything in its project, its owner included; the role that the panel and `listMyMemberships` then show is the one the person's own file holds, and it grants nothing ([PROJECT_STRUCTURE.md](PROJECT_STRUCTURE.md)). What each one grants is in `<secure>/user-examples/settings/roles.php.example`, which is read itself: its lists are the ones that apply. The six are **fixed** — no superadmin, no custom roles — and, as shipped, cumulative:

| Role | Adds, as shipped (cumulative) | In words |
|---|---|---|
| `viewer` | `content.read`, `project.roster`, `project.propose` | read structure, content, styles; see the project roster; propose new members, whom somebody else approves |
| `editor` | `config.read`, `content.write`, `translation.write`, `route.write`, `media.write`, `interaction.write`, `privacy.manage` | edit content, translations, routes, media files, interactions, privacy copy; read integration config |
| `designer` | `style.write` | styles, CSS variables, animations, theme |
| `developer` | `build`, `resolver.manage` | builds + server-side route resolvers |
| `admin` | `api.manage`, `api.keys`, `oauth.manage`, `project.data`, `history`, `project.settings`, `project.members` | API config, the keys of the project's APIs, its OAuth keys, backup / export / clone, command history; manage members (invite, adjudicate join requests, join policy) |
| `owner` | every other category of a project, one added later included: `project.ownership`, `project.delete` | rename the project; delete the project + transfer ownership; the single top of the project, cannot be removed by others |

Two other keys of the file are no role. `signed_in` lists what everyone signed in is granted of the global categories, `projects.create` as shipped. `agents` lists what a person's agents may be given at all: in a project, one of them has the categories of its role that are in that list too, and outside any, those of the list alone. As shipped it holds `documentation`, `projects.list`, and of a project's categories all that `admin` grants but the keys (`api.keys`, `oauth.manage`, and with them an export or a build that carries its secrets), who belongs to the project and its settings (`project.members`, `project.propose`, `project.roster`, `project.settings`) and its `history`; making a project is left out too. A category missing from it is no agent's, one a later version adds included, and what the engine closes to an agent itself no list opens.

**A deployer changes what a role grants** in `<secure>/user/settings/roles.php`, which returns only the keys it changes, each with its whole list; every other key keeps the shipped one, updates included. An empty `signed_in` leaves `createProject` and `importProject` to nobody, and `cloneProject` with them: granted in the source project (`project.data`), it asks for `createProject` as well, since a clone is a new project. The file adds no role and removes none, and `owner` is always `'*'`, every category. A key unknown, or a value that is no list of category names, in either file, stops every request with a line in PHP's error log naming the file and the key; the name of a category the engine does not have is no error, and grants nothing. An update can rename a category, and a role the deployer's file lists then loses it: each sign-in writes one line in that log while the file holds such a name, with the name and the keys that give it.

The order of the six, the lowest first, also governs role management: a person may only give, change or take away a role strictly below their own, which is the self-escalation guard.

A deployer's own implementation answers `allowed()` and `projects()` its own way, and keeps who belongs to a project where it chooses: the member commands, those about one's own memberships, and the *Project members* and *My memberships* pages ask it, by its own roles and rules (*Who belongs to a project*, above), as the panel's project picker, its stars, the role it shows of a person and `listProjects` do. The search for somebody by their name and the list of the people one works with are its own too, each offered at the account door or not: the *Project members* page offers what the door does ([ADMIN_PANEL.md](ADMIN_PANEL.md) §9.12). How much a person may keep, and whom a project's bytes are charged to, are its own as well, or nobody's when it keeps no storage (*How much they may keep*, above).

**People's own snippets stay under the ids the shipped implementation gave.** They are in `<secure>/snippets/custom/<SHA-256 of the user id>/`, which no implementation moves. One that gives the same people other ids leaves each of those folders to nobody: the operator renames it to the SHA-256 of the person's new id, or removes it.

> AI is no category: AI calls happen in the browser via `QSAiCall`, against credentials the person keeps there (`aiConnectionsV3`). Anyone signed in can set up a connection; the commands an AI answer then sends are checked as any other.

Who holds which role on which project — and how somebody comes to hold one — is a property of the project rather than of the installation, and is covered in §7.

## 4. JSON → HTML pipeline

### 4.1 Two implementations, one source

Page structure JSON becomes HTML in two ways depending on context:

```
              JSON structure (templates/model/json/*.json)
                            │
              ┌─────────────┴─────────────┐
              ▼                           ▼
   JsonToHtmlRenderer            JsonToPhpCompiler
   (runtime / dev / editor)      (build step)
              │                           │
              ▼                           ▼
     HTML string per request      Compiled .php template
     ?_editor=1 adds              No JSON parsing on
     data-qs-* attributes         hot path
```

- **Runtime** (`secure/src/classes/JsonToHtmlRenderer.php`): parses JSON on every request. Used in development and inside the editor preview iframe (which appends `?_editor=1` so the renderer also emits `data-qs-node` / `data-qs-struct` attributes for click selection).
- **Build** (`secure/src/classes/JsonToPhpCompiler.php`): emits a self-contained PHP template per page. Translation calls remain dynamic, but the structural traversal happens at build time. This is what production sites serve.

Components are inlined at parse time. `{{var}}` placeholders inside a component are interpolated from the caller's `data`.

### 4.2 Render parity — one contract, two implementations

`JsonToHtmlRenderer` renders a page from JSON on every request;
`JsonToPhpCompiler` turns the same JSON into PHP once, at build time. They are
two implementations of a single contract: **the same node must produce the same
HTML on both surfaces**, minus editor-only emissions, which a build has no use
for.

A differential harness holds them to it. Each rule below is shared outright or
mirrored on both sides, and each says where its single definition lives.

**Placeholders.** Six kinds. A translation key is looked up first; the other
five are then filled together, in one pass.

| Kind | Value known at | Substituted in |
|---|---|---|
| `{{__lang}}`, `{{__current_page}}`, `{{__current_route}}`, `{{__public_folder}}` | request time | text and attributes |
| `{{resolved:NAME}}` | request time (a server-side fetch) | text and attributes |
| `{{param:NAME}}` | request time (the URL) | text and attributes |
| `{{word:KEY}}` | request time (the language) | attributes alone |
| `{{row:NAME.value}}`, `{{row:NAME.key}}`, `{{row:NAME.position}}` | request time (an entry of a list) | inside a `repeat` alone (§2, *Page repeats*): a text, and the attributes a repeat may fill |
| a translation key | request time (the language) | text and translatable attributes |

⚠ **One pass is a security property.** Every placeholder of a text or an
attribute is replaced at once, from the value as its author wrote it, and no
filled value is ever read again: an address's part, a resolver's answer or the
page's own address that holds placeholder braces is drawn as it is. Filled one
kind after another, a value filled early would be read by a later kind, and
whichever kind came first could bring a placeholder in for the next: an address
carrying `{{resolved:…}}` would show a field of the page's data. One function
fills them, `qs_fill_placeholders()` in `runtimePlaceholders.php`, which the
renderer and a built page both call: for a text, a raw text, a translated
attribute and any attribute that holds a placeholder.

⚠ **And substitution precedes the URL policy.** `UrlPolicy` has to inspect the
value the browser will actually receive. Sanitising the literal placeholder and
substituting afterwards would let a route param carry a scheme past the check:
`xlink:href="{{param:slug}}"` served from `/products/javascript:alert(1)` would
emit the raw value, while the same literal authored directly is refused. Only the
base sitting in front of an injected value protects a path-rewritten attribute,
which is protection by accident rather than by policy.

The one exception is `{{__current_page;lang=xx}}`, the language switch: it
resolves to a COMPLETE URL, so both surfaces recognise it *before* substituting
and exempt the result from being composed against the base a second time. It is
read in an attribute alone; in a text it stays as written.

**A word in an attribute.** `{{word:KEY}}` is filled with the site's word at
`KEY` in the page's language (`Translator::lookup()`, the words the surface
loaded), in an attribute alone and in the same pass as the others, so an address
that differs by language names its word and the URL policy judges what the word
holds as it judges a written address: a word holding a refused address is
refused. A key with no word, and the form in a text, stay as written. A built
page makes the call for any value holding one
(`JsonToPhpCompiler::hasPlaceholder()`). The key has a translated attribute's
shape, and the site's words count it as used (§5).

**A file in the page's language, or the default's.** An address attribute (`src`,
`href`, `poster`, each file of a `srcset` or an `imagesrcset`, any attribute `UrlPolicy` reads as an
address) whose value names the page's language with `{{__lang}}` falls back: on a
page in a language other than the project's default, an address that names one of
the site's own files (under `/assets/`) the site does not hold is filled with the
default language instead, when that file exists; when neither exists, the page's
language stays. So a picture uploaded once per language needs no copy for a language
added later: that language shows the default language's, as a language with no word
file of its own reads the default language's words. One function decides it,
`qs_fill_address_placeholders()` in `runtimePlaceholders.php`, which the renderer
and a built page both call where an address attribute is filled; a component's data
is kept as written until it lands there. It reads the site's public folder
(`PUBLIC_CONTENT_PATH`: the project's when served, the build's own in a build, which
holds the files of `assets/` that it publishes, §11.3), never an address with a `..` segment,
and nothing on a page in the default language. A `{{__lang}}` in a `style` attribute
or a stylesheet, and an address a page's script builds, are not read.

**Where an address leads.** One more rule with a single home, asked by the engine's
readers and by the panel rather than by the two renderers. An address is read once
into its form by one function, `qs_address_form()` in `siteSources.php`, whose twin
in the panel is `QSAddress` (`core/address.js`); the two answer alike for every
address. An attribute's address is first trimmed at both ends as a browser trims it.

| Form | The address |
|---|---|
| empty | holds nothing |
| fragment | starts with `#` |
| absolute | starts with `http://` or `https://` (in any letter case) or `//`; its server is read in lower case, a port kept |
| scheme | names any other scheme (`mailto:`, `tel:`, `data:`), or `http:` / `https:` not followed by two slashes |
| root | starts with one `/` |
| relative | anything else (`contact`, `./a.png`, `?page=2`) |

Every question about where an address leads is asked of its form. An address
**leaves the site** when it is absolute and its server is not one of the site's own
(`qs_address_outside()`; the site's own servers are those its privacy registry declares
`site`): a root or a relative address never does. It is **one of the
site's routes** only when it is root (the reachability analysis, the editor's route
picker). `listSiteSources` reads by this rule every address a visitor's browser may
ask a server for because of the site — what a page, the menu, the footer, the
consent layer, the stylesheet and the head load, and where their links and forms
lead — where a page draws it, at each call, and stores nothing. An address naming
a word of the site (`{{word:KEY}}`) is read in each of the site's languages: listed
once for each address a language draws, with the languages that draw it, and as
written when no language has the word. The privacy helper's outside servers are
the servers it names, with the API registry's and the legal notice's, leaving out
what a generated policy page writes itself
(§2, *Node kinds*; [ADMIN_PANEL.md §9.11](ADMIN_PANEL.md); [DESIGN_DECISIONS.md](DESIGN_DECISIONS.md),
*One reader of an address's form, and each question asked of it*).

**Component slots.** `{{var}}` and `{{$var}}` are a separate mechanism from the
five above and are bound earlier — when a component is inlined, from the
referencing node's `data` (§2, §4) — so the request-time substitutions see a
node that already reads like any other. A slot name may hold letters, digits,
underscores and hyphens. `{{var}}` reads the key `var` of `data`; `{{$var}}`
reads the key `$var`, and when `data` has no such key, the key `var`, so a
component written with either spelling binds a reference whose `data` says
`"var": …`. A slot with no matching key in `data` keeps its placeholder
verbatim. A slot given a value never shows it: a number is drawn as itself; a
null, a list or an object draws nothing, and so does a yes or a no where words
are drawn (a text, an attribute that can hold a translation key), with a line in
PHP's error log. In any other attribute a yes is `1` and a no leaves the
attribute out. A text
node whose key is such a slot alone is no translation key: it is shown as
written, on a served page and in a build alike (`qs_component_is_lone_slot()`,
by the same rule).

The rule has one home, `qs_resolve_component_placeholders()` in
`componentPolicy.php`, beside the rule for what a component *reference* is
(below). Whoever reads a component asks it: the renderer, the compiler, the two
preview commands (`getSnippet`, `getComponent`), the site-keys reader, which reads a
placed component's keys as the renderer draws it, the reader of a site's sources,
the check of a repeat's component, and the snippet CSS
extractor, which binds slots so the rules it captures are the ones the
rendered page will use.
Both spellings bind on both surfaces. A surface accepting only `{{var}}` would
bind a component written with `{{$var}}` in the editor preview and ship it
unbound in the build. A workflow step that writes a component leaves a
placeholder of this shape as written, for the page that calls the component to
fill (`WORKFLOW_SYSTEM.md`, *`steps`*).

**A call's own params.** A reference may also carry `params`:
`{"component": "card", "data": {…}, "params": {"class": "extra"}}` gives this
one placement attributes of its own on the component's root (an extra class, a
style, the hidden list template's `data-list-template`). Once the slots are
bound they are merged into the root: the root's class tokens, then the call's,
each once; the root's style, then the call's, joined by `; `; any other name,
the call's value. A root that is itself a call passes them on to that call's
root. The merge has one home, `qs_component_call_params()` in
`componentPolicy.php`, which the renderer and the compiler both ask, so a served
page and a build give a placed component the same root, and which the readers of a
site's keys and sources and the check of a repeat ask too. Each surface then writes the merged params by its own attribute rules, as
it writes the root's own.

**Attribute names.** A name is an *identifier*, not text. It may hold letters,
digits, underscore, colon and hyphen and nothing else — `class`, `data-id`,
`aria-label`, `xml:lang`. Anything else is **dropped**, on both surfaces, and
logged.

The rule has one home, `TagRegistry::isRenderableAttributeName()`, reading the
`html_attribute_name` pattern from `RegexPatterns`. Three writers ask it: the
renderer, the compiler, and the node writers on the way in
(`addNode` / `editNode` / `editStructure`), where a malformed name is refused
with an error rather than silently dropped later.

A malformed name is dropped rather than escaped, because there is no encoding of
one that means anything as an attribute. It matters more than tidiness: the
compiler writes the name into a PHP string literal, so a name carrying a quote
would close that literal and turn the remainder into executable PHP inside the
compiled page — code that runs when the built site serves the route. The gate is
the same on both surfaces precisely so the build cannot be the weaker one.

The same principle governs every identifier the compiler emits. A component name
and a page-title key are written as data — logged, or `var_export`ed into a
literal — never interpolated into generated code, not even into a comment.

**Component references.** `{ "component": "lang-switch" }` names a file in the
project's own `templates/model/json/components/` directory. The reference is a
**name, not a path**: it starts with a letter, then letters, digits, hyphens and
underscores, up to 64 characters. It holds no separators, no dots, and no
traversal, so it can only ever name a component of the project being rendered.
A reference that breaks the rule resolves to nothing and the reader reports the
component as not found — refused, not repaired, for the same reason a malformed
attribute name is dropped: there is no rewriting of a path that means anything
as a component name.

Both the containment and the rule live in one place, `qs_resolve_component_path()`
in `src/functions/componentPolicy.php`, and every reader asks it: the `/p/<projectId>/`
renderer, the compiler, and the commands that expand a component for a preview or
read its variable list. The resolver applies the rule, then confirms that the
file it is about to return really sits inside that project's components
directory, so the two checks fail independently.

The write side is the second layer, not the first. `editStructure`,
`createSnippet`, `addComplexElement` and `importProject` walk a structure before
storing it and refuse a malformed reference with an error, the same way they
already refuse a blocked tag. The read-side jail is what actually protects a
render or a build, because a project may already hold references written before
the rule existed.

**The shape of a node.** Both implementations read a node's `tag`, `textKey` and `component` as texts, and its `params`,
`children`, `data` and `__enums__` as lists or objects. A structure where one is of another kind, or that holds a child
that is no node, is refused when it is saved, whatever saves it, an import included, with the node named
(`qs_node_shape_error()`). One a project holds already stops neither a page nor a build: the page, the editor and a build
draw the rest, leave out what cannot be read, and write it in the error log, with the node's address
(`qs_node_to_draw()`). The console's lists of nodes name such a node, so that it can be deleted, and a deletion is never
refused for a fault that was there before it, only for one it makes.

**Attribute values.** An attribute carries a string, a boolean, or nothing.

| Authored | Emitted |
|---|---|
| `""` on `alt` / `aria-label` | `alt=""` — empty is the meaning there; it marks an image decorative, and dropping it makes a screen reader announce the file name |
| `""` anywhere else | attribute dropped |
| `null` | attribute dropped |
| `true` | the bare attribute name |
| `false` | attribute dropped — **not** `=""`, which HTML reads as TRUE |
| an array | attribute dropped, and logged; refused when a structure is saved |
| a translation key in a translatable attribute | the translation, its formatting markers removed and its words kept (§2) |
| a `__RAW__` prefix on a translatable attribute | the prefix stripped, no translation |
| a `__RAW__` prefix on any other attribute | kept: part of the value |

Arrays are dropped rather than interpreted. The whole class goes, not one shape
of it: no command writes an array attribute, no project authors one, and the
editor has no control for it, so interpreting any single shape would leave the
two surfaces free to disagree about every other. Interpreting none is also what
keeps a compiled page safe, since the compiler would otherwise emit
`htmlspecialchars(array(…))` — a TypeError at REQUEST time, answering `200` with
a fatal in the body and everything after the offending tag missing.

**The system placeholders have one source**, `runtimePlaceholders.php`, which
both surfaces call, and one moment: a component's `data` is filled where each
value lands, in a text or in an attribute, live as in a build. Both call it rather than deriving the values for themselves. A compiled
page that re-derived them would carry its own rules for stripping the URL space
and the language prefix, and its own idea of what counts as a language code —
three chances to drift from the live surface. The language question has one answer
in `projectLanguage.php`, which travels into a build, so both surfaces ask it —
which is also what makes a mono-language project safe: it answers "no language
here", so a route legitimately named `en/` is not mistaken for a language prefix
and stripped.

`{{__current_route}}` is always the leaf of `{{__current_page}}`, never a
caller-supplied value: the renderer's context is populated differently by
different callers (a page loader passes the whole route path, `PageManagement`
passes the leaf), so honouring it would make the same nested route report two
different things.

---

## 5. Translation system

```
project/translate/
├── en.json
├── fr.json
└── default.json   # the words of a one-language site
```

Files are nested JSON objects. `{ "textKey": "home.hero.title" }` resolves at render time via `Translator::translate('home.hero.title')`. Interpolation supports `{{name}}` placeholders.

**What is a word.** A text, or a number, which is drawn as it is written (`Translator::isWord()`). A yes, a no or a null is none: a key that holds one shows as missing, and none is written in the first place: `setTranslationKeys` and an import leave it out, name it in their answer, and keep the word that was there. A list is a group whose words are named by their place (`steps.0`, `steps.1`), which is also how a file stores keys that are numbers.

**Multilingual vs monolingual.** A project with two or more languages in `LANGUAGES_SUPPORTED` is multilingual, a project with one is not: the switch is the language count (`qs_project_is_multilingual()`), made the constant `MULTILINGUAL_SUPPORT` where the project is bound (the project context, a build's front controller), and nothing else is stored — a `config.php` that still holds a `MULTILINGUAL_SUPPORT` key is not read. On a multilingual project `Translator` loads `{active-lang}.json`, or `default.json` when that language has no file of its own; a key missing from the file it loads shows as missing. On a one-language project `Translator` loads `default.json` exclusively — the language's own file is NOT consulted at render time. The admin's Translation Manager mode is `default.json`-aware in monolingual mode (the language picker hides and writes target `default.json`). When a write copies the project language's words into `default.json`, replacement also removes the words it dropped. The named `keep` groups survive in both files.

### 5.1 Which language a request is

One function answers it, in `secure/src/functions/projectLanguage.php`:

| function | answers |
|---|---|
| `qs_project_is_multilingual()` | is this project multilingual at all: two or more languages? |
| `qs_project_languages()` | the supported codes — empty when it is not |
| `qs_project_default_language()` | the configured fallback (never empty) |
| `qs_is_project_language($segment)` | is this URL segment one of them? |
| `qs_project_language_from_path()` | the language this request's URL names, or `null` |
| `qs_resolve_project_language($candidate)` | **the answer** |

`qs_resolve_project_language()` takes, in order: the project default on a
monolingual project; an explicit candidate the caller already resolved, if the
project declares it; the language segment leading the request path; the project
default. An undeclared candidate is discarded rather than trusted, so a value
that reached a caller from the request cannot select a translation file the
project does not declare. The return is always a non-empty code — a caller that
needs to tell "this URL names no language" from "the default" asks
`qs_project_language_from_path()` instead.

`TrimParameters` and `Translator` both call it and neither decides anything on
its own. `TrimParameters::lang()` reports `null` on a monolingual project,
because such a site's URLs carry no language segment and there is nothing to
report.

The path it reads has the site's base taken off the way `TrimParameters` takes
it off — once, by `qs_path_without_base()`: the optional URL space
(`PUBLIC_FOLDER_SPACE`) in a build; on `/p/<projectId>/` serving, everything up
to and including the project marker, the space with it, and nothing more once
that surface has rewritten `REQUEST_URI` to the page part. The marker matters
because the rewrite happens part-way through a request — without the strip, the
same request would resolve to different languages depending on when the question
was asked.

**This is the author's site's language, not the admin panel's.** The panel runs
a separate system — `AdminTranslation`, files under
`secure/admin/translations/`, chosen by `?lang=`, then the choice this
browser keeps in a cookie (`qs_admin_lang`), then `Accept-Language`, else English. The two share no code, no files and no configuration. See
[ADMIN_PANEL.md](ADMIN_PANEL.md) for the panel's own language handling.

Health is checked by dedicated commands — four of the translation set, which [COMMAND_API.md](COMMAND_API.md) lists in full alongside the read/write ones:

- `validateTranslations` — keys missing from a language.
- `getUnusedTranslationKeys` — keys defined but that nothing on the site uses.
- `analyzeTranslations` — full report.
- `getTranslationKeys` — the keys the site uses, grouped by source (`keys_by_source: { 'home': [...], 'menu': [...], 'component:reassurance-item': [...], 'site:media': [...] }`). Drives the Translation Manager's scope picker.

The four share **one answer to which keys a site uses**, `qs_site_translation_keys()` in `translationHelpers.php`, and `deleteNode` reads it too. A key is used where the engine looks it up for something the site shows, by the renderer's own rule, in these places: each page (a page kept in a folder and a special page such as 404 included) with its title, `page.titles.<route>`, its description, `page.descriptions.<route>`, and its page events; the menu; the footer; each component; the consent layer's banner and popup once generated; a text of any of these structures (never a `__RAW__` text nor an unfilled slot); a translated attribute (`alt`, `placeholder`, `title`, `aria-label`, `aria-placeholder`, `aria-description`) holding a key; a word an attribute names, `{{word:KEY}}` (§4.2); a component's data where it lands in a text or a translated attribute, its enum's chosen option included; a call argument that is looked up, in an event attribute or a page event; an API's count sentences; the key each picture's description holds in Media; the site's name in link previews, `site.name`; and the words the Storage and Privacy registries own, including declared third-party server names. Policy generation and deletion use the same scan before taking back unused starting words. If a source cannot be read, the words stay.

What each one needs follows what a visitor sees. A key a page shows is needed in every language, and a language without its word is missing it: a page's title, every structure's text, translated attribute and word an attribute names, the consent layer, a picture's description in Media, an API's sentences. A page's description, the site's name, a call argument that falls back to its own text, a component's own words and its enum's other options, and the registries' words are optional: used where a language holds them, never missing.

`deleteNode` removes a key the deleted element named only when, once the element is gone, nothing else on the site uses it; a key still used elsewhere, such as a picture's description another page or Media holds, is kept in every language and named in its answer.

The admin panel reads a site's words through one list, `QSSiteWords` (`public/admin/assets/js/core/site-words.js`): `getLangList` and `getTranslations` (every language's words, each under its language), and, where a surface shows the states, `getTranslationKeys` + `validateTranslations` + `getUnusedTranslationKeys`, partitioned into `{used, unset, unused}` per language by the rule of the `translation-keys-grouped` helper arm (`public/admin/api/index.php`), which composes the same three for the console. Every panel write of a site's words is announced to the page and its other tabs (`quicksite:translations-changed`). See [ADMIN_PANEL.md §8.9](ADMIN_PANEL.md) for the Translation Manager UI.

Key-format validation lives in `secure/src/functions/translationHelpers.php`'s `isValidTranslationKey()` — single source of truth, permissive (is_string + non-empty + no null byte). Translation values are user-controlled UTF-8 strings; the panel uses `textContent` everywhere (no `innerHTML`) to keep XSS off the table.

---

## 6. Request lifecycle

### 6.1 Public site request

Every project is served under `/p/<projectId>/`, from its own folder — in development and
for preview, which is the whole of a project's life on the authoring install. The path is the same
on every installation, after its URL space when it has one; the host is the installation's one address, or a host of the project's own
where the installation declares its hosts (§7, *Previews on hosts of their own*). The web root is
deliberately **free**: QuickSite installs no fallback there, so an operator can put their own
site at the domain root. Production is a **build** (§11): a project reaches the public as a
self-contained deliverable with its own deployment, never by pointing a domain at the
authoring install.

```
GET /p/mysite/fr/about
  │
  ▼  the web server funnels /p/ to public/p/index.php
     (Apache: the .htaccess there; nginx: the routes the setup script wrote)
init.php  (install-wide constants — shared by every entry point)
  ├── defines PUBLIC_FOLDER_ROOT, SECURE_FOLDER_PATH, ADMIN_ASSET_ROOT
  ├── holds the request to its host, where the installation declares its
  │     hosts (§7): one that does not answer this address refuses it here
  ├── answers the routes check and ends there, when the address asks it
  │     (<namespace>qs_routes_check — below the diagram)
  └── project context is deferred; the request binds its own project
  │
fatal handler  (registered as soon as SECURE_FOLDER_PATH resolves, so the
                gate below is already covered — §8, "Error + path disclosure")
  │
surfaceB  (runs before the rest of init.php)
  ├── binds the project from the /p/<projectId>/ URL marker
  ├── asks the user interface who calls, then whether the project is among
  │     theirs (§3); a pass says who reads on a project's own host, and,
  │     where nobody is recognized on one address, that an agent does (§7)
  └── sets BASE_URL from the validated request origin
  │
qs_load_project_context(<projectId>)
  ├── loads project config.php → CONFIG
  ├── loads project routes.php → ROUTES
  └── binds PUBLIC_CONTENT_PATH to that project's own public/
  │
renderBootstrap
  └── defines QS_PUBLIC_BASE, the root-relative base all in-page URLs
        compose against: always derived from the request (/p/<projectId>/).
        The QS_PUBLIC_BASE_URL env var feeds only the absolute forms: the
        one a sitemap is written with, and the full addresses of a page's
        link-preview tags (§6.4). The same derivation answers on the
        management path, where the editor renders page FRAGMENTS (see
        below); only the constant is specific to this entry point
  │
public/p/index.php
  ├── a request for a static file is served here and the request ends
  │     (the passthrough of §8 — jailed to this project's public/)
  ├── checks aliases (data/aliases.json) → may redirect
  ├── TrimParameters parses URL → (lang, route, params)  ── see §6.3
  ├── validates route ∈ ROUTES (else the project's own 404 page)
  ├── fires the route's resolvers, if it declares any (§9.4) — a
  │     side-effect kind may redirect and end the request here; a data
  │     kind publishes what {{resolved:NAME}} will read, or answers the
  │     project's own 404 / 500 rather than render a page missing its data
  └── includes templates/pages/{route}/{leaf}.php
  │
Page template
  ├── new Translator($lang)
  ├── new JsonToHtmlRenderer (or in build mode, the compiled PHP runs directly)
  ├── renders structure → HTML body
  └── PageManagement::render() (in a build, Page::render()) emits <!doctype>,
        <head> with the page's <title> and its link-preview tags (§6.4),
        then the menu, the page and the footer with no element around them:
        one body on both, the author places the landmarks
```

**The routes check.** Every entry point loads `init.php`, and `init.php` answers one fixed
address before anything else, on every server, writing nothing: a `GET` (or `HEAD`) of
`<URL space><namespace>qs_routes_check` — `/admin/api/qs_routes_check`, `/p/qs_routes_check` —
that reached **that namespace's own entry point** is answered `204` with the header
`X-QuickSite-Routes: 1`. It is how the panel learns, from the browser, that the web server
sends each of QuickSite's four namespaces where it belongs: on nginx a route missing from the
server block sends such a request to nginx's own 404, or into the entry point of another
namespace, and neither answers it. The same address under a stylesheet's name
(`qs_routes_check.css`) is answered the same way; the panel asks it under `/p/`, since a
project's stylesheets, scripts and pictures are served through PHP and a server block that
answers such files itself never hands that request over. The name carries an underscore, so
no project id, panel page or command can ever have it. The page that asks is the panel's
routes page ([ADMIN_PANEL.md §9.14](ADMIN_PANEL.md)). Where the installation declares its hosts
(§7), the panel's host answers it for each namespace and a project's host for `/p/` alone, where the
panel's pages may read the answer: the visual editor asks it there to tell an address that does not
answer from a browser that holds back a cookie ([ADMIN_PANEL.md §8.5](ADMIN_PANEL.md)).

Emitted URLs are **root-relative**: a page links to `/p/mysite/about` on the authoring
install and to `/about` once built and deployed — the same rendered HTML carries no scheme or
host, so it survives domain moves, HTTPS switches, and reverse proxies. The absolute base
exists only where a spec demands one (`sitemap.txt`, and the link-preview tags of a page's head,
which Open Graph asks to be full addresses: §6.4).

That base is a property of the **project**, not of the request that happens to ask for it. The
visual editor renders single nodes through the management API rather than through this entry
point — an element added, edited, duplicated or inserted from a snippet comes back as a rendered
fragment the editor drops straight into the preview — and those fragments compose their URLs
against the same base, resolved the same way. An `/assets/videos/intro.mp4` written by the author
therefore reads `/p/mysite/assets/videos/intro.mp4` whether it arrives as part of a whole page or
as a freshly inserted node, and in a deployed build it reads `/assets/videos/intro.mp4` in both.
The rule holds for every URL attribute the renderer rewrites — `href`, `src`, `srcset`, `imagesrcset`,
`poster`, `action`, `formaction`, `cite`, `data` — and for the language prefix a multilingual project adds
to non-asset URLs. In a list of files it holds for every file, not the first alone. Which codes count as a language is the project's own declared set, so a site
that speaks `es` and `de` is treated exactly as one that speaks `en` and `fr`.

One value is exempt from that rewriting: `{{__current_page;lang=xx}}`, the language-switch link.
It resolves to a **complete** URL — base, language and route already in place — so composing it
against the base again would produce a doubled path. Both writers, the live renderer and the
compiler, recognise it before substituting and leave the result alone, which is what makes a
language picker resolve to the same address in the editor's preview, on the per-project view and
in a deployed build.

A request for a **static sub-resource** under `/p/<projectId>/` — an image, a stylesheet, the
shared `qs.js` runtime, or the three files the editor's version of a page loads
(`scripts/qs-editor.*`, ADMIN_PANEL §8.5) — is served by the same entry point. `qs.js` and the editor's three are the engine's and the
panel's own files, each answered by that fixed name, so a project's file of the same name is never
served. Every other goes through a prefix-checked passthrough that cannot escape that project's
`public/` folder (§8). The passthrough serves the website as it
is: **hidden paths are never served** — no path segment may begin with a dot, so neither a hidden
file nor anything inside a hidden directory is reachable. A deployment that needs to publish
something at a hidden path, such as a TLS challenge under `/.well-known/`, places it in its own web
root, where the web server serves it directly.

Because PHP is the one sending those bytes, it is also PHP that answers the questions a browser
asks about them: the response carries a validator (`ETag`, `Last-Modified`) so a stale copy can be
revalidated into a `304` rather than refetched, and `Accept-Ranges: bytes` with `206` responses to
`Range`, so media can be seeked. The size, the date, the `ETag` and the bytes sent come from one opening of the file, so that an edit made meanwhile
never gives a browser the length of one text and the bytes of another. The `ETag` describes the content and never the filesystem — no path
and no inode: for a file up to 1 MiB it is a hash of the bytes, so it changes exactly when the
content does, and above that it is the modification time and size, the pair Apache and nginx also
use by default, because re-reading a large video on every conditional request would cost more than
sending it. A range starting past the end of the file is refused with `416` and the file's true
length; a range that is malformed, inverted, or names a unit the engine does not implement is
ignored and the whole file sent, which is always a correct answer. None of it is
deployment-specific — it behaves the same on Apache and on nginx, and needs no server module or
configuration. Who may *keep* one of these copies is a per-project question, answered in §7.

The panel does not draw a project's files from here. Its own documents (Media, the editor's pickers,
the cards of a shared link) ask them at `/admin/files/<projectId>/…`, an address the panel's entry
answers before it makes a page: the same membership gate, the same resolver and the same sender, for
the kinds a browser cannot run and no other (`secure/admin/functions/projectFiles.php`; §8,
[ADMIN_PANEL.md](ADMIN_PANEL.md) §9.15).

### 6.2 Management API request

```
POST /management/p/<projectId>/addRoute   Cookie: qs_session=… + Authorization: Bearer <token>
  │
public/management/index.php
  ├── an address under /management/account/ → the account door (§3), and no further
  ├── asks the user interface what it offers and who calls (§3). The shipped
  │     implementation resolves the cookie → its session file → the account, and
  │     checks the header token matches the session and the account's generation
  │     still matches the session's
  ├── sent by another site's page → 403 request.cross_site (§8); nobody → 401
  │     auth.unauthorized, or auth.token_miscopied for an agent's token copied
  │     wrongly (§3)
  ├── finds the command in secure/management/routes.php → 404 route.not_found if it
  │     is not there
  ├── reads there the method the command takes → 405 request.method_not_allowed,
  │     with Allow, if the request is no POST
  ├── asks the user interface whether the caller may run 'addRoute', of the category
  │     route.write, in that project (§3) → 403 auth.forbidden if not
  ├── takes the project's lock, since the command changes it, waiting for whoever
  │     holds it → 409 project.being_changed after ten seconds
  ├── reads the project's settings and routes
  └── includes secure/management/command/addRoute.php
  │
addRoute.php
  ├── validates params (route format, length, charset)
  ├── ensures route does not exist
  ├── creates folder + JSON template
  ├── updates routes.php (via varExportNested — string keys preserved)
  └── ApiResponse::create(201, 'route.created')->send()
```

Every command that changes a project follows the same pattern — parse → validate → mutate files → `ApiResponse`. A read changes no file, a command about who belongs to a project hands the rest to the user interface (§3), and a download sends its file in place of the `ApiResponse`.

**One project, one change at a time.** A command reads a file, changes it and writes it back, so two of them side by side would each read the same text and the second would undo the first. A command that changes a project therefore holds it (`secure/src/functions/projectLock.php`) from before it reads anything of it to its last write, what a refused command takes back included. There is one lock a project, never one a file, taken in one place, the dispatcher: every command that counts against the write rate takes it, but the few the file names, which read the project for long and write elsewhere, write nothing in it, or call another server; `uploadMedia` takes it itself, once its file is there. A read does not take it. The lock is let go just before the answer is sent: the line of the history, the measure of the project's size and a slow caller keep nobody waiting, and a process that dies lets it go. What the caller may run is asked before the wait, and again after it, or after a file that `uploadMedia` fetched by its link: somebody who left the project meanwhile, or lost the right to the command, and an agent ended or given less, is answered `403 auth.forbidden` and changes nothing. Who calls is not asked again: the change of somebody whose session ends while it waits is made.

It is an empty file, `<secure>/tmp/.project_<projectId>.lock`: outside the project's folder, which could otherwise not be renamed on Windows while a command is at work. It stays for the next command and goes with its project. It comes before every other lock: a command takes the small ones of the write rate, the sizes, the logs and the user interface while it holds this one, and whoever holds one of the user interface's never waits for this one. `createSnippet` also takes that of its caller's own snippets, which belong to no project, and gives up after two seconds, `500 server.lock_failed` with nothing changed, since the project's other edits wait meanwhile. So a deletion does not wait for a command at work: it sets the project's folder aside, or says that the project is in use. A command that was waiting then answers `403 auth.forbidden`, as for any project that is not there, and none makes a `config.php` again under the name of a project deleted while it was at work.

**A restore and a copy, one at a time.** A command that copies a project, or makes a site of it (`build`, `exportProject`, `backupProject`, `cloneProject`), does not hold it: its edits go on meanwhile. A second lock keeps it apart from a restore alone, `<secure>/tmp/.project_copies_<projectId>.lock`, which the copies share and a restore holds by itself, each from before it reads anything to its answer. So a copy is the project from before a restore or from after it, never files of both. Whoever waits for it waits ten seconds at most, and is then refused with what was at work: `409 project.being_changed`, its `data.busy_with` being `restore` or `copy`. An export that is sent rather than saved lets it go before the first byte.

The dispatcher asks for the copies' lock first, then the project's. The third, the door a restore closes while it puts the restored files in place, comes last, and is let go by whoever has to wait for the project's. Nobody asks for one of the three while holding a later one, so two commands never wait for each other. The head of `projectLock.php` gives the three and what each is for.

### 6.3 Routing — exact and parameterised routes

A route declared in a project's own `routes.php` is one of:

- **Exact** — a literal path like `'about'` or `'blog/2026/announcement'`. Matches the URL bit-for-bit. The historical default; still the right choice for one-off pages.
- **Parameterised** — a path with one or more `:name` segments, like `'products/:slug'` or `'users/:id/posts/:post_id'`. One template serves many URLs; the captured values are exposed to PHP (`TrimParameters::routeParams()`) and to qs.js (`QS.routeParams.slug`).

#### Param syntax

`:name` follows the Express convention. The identifier rules match the addRoute validation:

- starts with a lowercase letter or underscore
- continues with lowercase letters, digits, or underscores
- no hyphens, no uppercase, no special characters inside the identifier

NTFS reserves `:` in filenames, so the on-disk page folder stores the segment as a doubled-underscore prefix (e.g. `pages/products/__slug/__slug.php`). The translation between the URL form (`:slug`) and the on-disk form (`__slug`) lives in `secure/src/functions/routeHelpers.php`. Always require that file from consumers — never inline the pattern.

#### Matching algorithm

`ROUTES` is a tree: each segment is a key, and its children are the segments that may follow it. `secure/src/classes/TrimParameters.php` descends that tree one segment at a time, preferring the **more specific** branch at every level:

1. Split the URL path into segments. Drop the language prefix if present.
2. At each level, try the literal first: a key equal to the URL segment wins, and the walk descends into it.
3. Failing that, take the first `:name` key declared at that level and capture the segment as that param.
4. A level offering neither ends the walk, and so does a URL with segments still unconsumed — both are a 404. Routes are at most five segments deep, which `addRoute` enforces when the route is created.

The walk does not backtrack. Once it descends into a literal, a dead end further down is a 404 rather than a second attempt along that level's `:name` branch. So declaration order decides only between two `:name` siblings at the same level; a literal beats a param wherever the two compete, whichever was declared first.

Worked example — three registered routes: `shop/sale/clearance`, `shop/sale/:item` and `shop/:cat/:item`.

| URL | How the walk goes | Serves |
|---|---|---|
| `/shop/sale/clearance` | `shop`, `sale`, `clearance` — literal at every level | `shop/sale/clearance` |
| `/shop/sale/red-vase` | `shop`, `sale` literal; no literal child for `red-vase`, so `:item` captures it | `shop/sale/:item` |
| `/shop/winter/jacket` | `shop` literal; no `winter` child, so `:cat` captures it, then `:item` | `shop/:cat/:item` |

Captured values are URL-decoded before exposure, matching PHP's `$_GET` convention: `/products/red%20vase` exposes `slug = 'red vase'`. A value that is not valid UTF-8 once decoded names no page: the address is a 404, on `/p/` and in a build alike. An address whose last part holds a dot (`/products/v1.0`) is taken for a file's on `/p/`, and is a 404 there when no such file exists; in a build it is the page.

#### How captured params flow

- **Server (PHP)** — The router captures each value (`TrimParameters::routeParams()`). Inside JSON pages a `{{param:NAME}}` placeholder is substituted in raw text, translated text and attributes, on both the served site and a build (§4.2). A page's title (`page.titles.<route>`) takes `{{param:NAME}}` and `{{resolved:NAME}}` too, through the same definition: both page shells — `PageManagement::render()` on `/p/`, `Page::render()` in a build — replace them just before the title is escaped into `<title>`, so every page has it, whenever its template was written. A name with no value stays as written, as in a page text. A page with no title of its own in the language served shows the last part of its address instead, readable: its words separated by spaces, its first letter capitalised — `get-started` reads *Get started*; on a parameter route, the value the address carries (`/products/red-vase` on `products/:slug` reads *Red vase*); the home page reads *Home*, an address no route matches *404*. That title takes no placeholder: it comes from the address, and a `{{resolved:…}}` written in an address shows as written (`qs_page_title()`, which both shells call). The literal `param:` prefix is required so it doesn't collide with component-variable patterns.
- **Client (qs.js)** — The page hands `qs.js` the route the server resolved for it: the runtime handoff (§9.5) writes `window.QS_ROUTE` — the matched pattern, the captured values and whether a route was found — from the same router call the page was rendered with. qs.js's synchronous IIFE exposes it on load as three globals: `QS.routeParams` (a dict of captured values), `QS.routePath` (the matched pattern), `QS.routeFound` (a boolean; when it is false the other two are `null` and empty). The browser does no matching of its own, so it agrees with the server under any base the page is served at — the `/p/<projectId>/` preview, an installation's URL space, a build's space — and on everything the rules above decide, a multilingual site's language segment and internal aliases included. `window.QS_ROUTE` also carries the base the page is served under (`/p/<projectId>/`, a URL space, `/`), exposed as `QS.basePath`, and what the page composed its own site addresses with: the page's language (`lang`) and the project's languages (`languages`, empty on a site in one language), which `qs.js` composes a bound address with (§8). State stores can initialise a field from `init: 'param:slug'` — a fifth source kind alongside the existing `query:` / `localStorage:` / `sessionStorage:` / literal. The project's own `public/scripts/qs-route-schema.js` (`window.QS_ROUTES`) lists every route's pattern + param shape; for a deeper URL → live data loop (server-rendered authed pages, SEO) the server data resolver builds on the same schema.

#### Conflict detection

`addRoute` inspects the existing route set as it creates a route. It **blocks** exact duplicates, and **warns** in two cases:

- Param route added at a level that has exact siblings — e.g. registering `/products/:slug` when `/products/featured` already exists. The legitimate "curated landing + param catch-all" pattern every CMS supports. Runtime is safe because the literal wins at that level; the warn surfaces intent.
- Two param routes at the same depth — e.g. `/products/:slug` and `/products/:id`. Ambiguous which name captures a given URL segment; declaration order decides at runtime.

The response carries a `warnings` array of `{ type, message }` entries. The sitemap UI renders each warning as a toast after the success toast.

#### Limitations

- **Wildcards** (`:*`, `**`). A param captures one segment.
- **Per-param type matching** beyond string. The schema's optional `type` field is reserved for a future `'integer'` form but unused by the router today.
- **Param defaults**. No value stands in for a missing segment: an address that stops earlier is the page of the route above. `addRoute` makes the routes above that are missing (`data.cascade_created`), each with an empty page that answers `200`. So `/products/:product/:variant` brings `/products` and `/products/:product` with it, and their pages are the author's to fill.
- **Case-insensitive matching**. Paths are case-sensitive, matching Unix filesystem + HTTP convention.

### 6.4 Link previews — the tags a shared link's card is drawn from

A platform that draws a card for a shared link (Facebook, X, LinkedIn, WhatsApp, Discord, Slack,
Telegram, iMessage) reads the page's `<head>` as the server sends it: its crawler runs no script.
So every page carries, right after its `<title>`, the description, Open Graph and X tags, written by
one function both page shells call (`socialPreview.php`: `PageManagement::render()` on
`/p/<projectId>/`, `Page::render()` in a build, which carries the file). A page has one set of tags:
each platform draws its own card, on a phone and on a computer, from the same tags.

Each tag is written only when it has a value, in this order, escaped as the title is (a line break
or another control character becomes a space):

| Tag | Its value |
|---|---|
| `<meta name="description">` | the translation key `page.descriptions.<route>` in the page's language (`default.json` on a one-language site, as the title), with the title's placeholders (`{{param:NAME}}`, `{{resolved:NAME}}`) filled; none, no tag |
| `og:title` | the page's `<title>` |
| `og:description` | the description above |
| `og:type` | `website` |
| `og:url` | the address the page was served at, without its query string, each segment encoded, written as the site links its pages: no trailing slash but on a language's home (`fr/`) |
| `og:site_name` | the translation key `site.name` |
| `og:locale`, `og:locale:alternate` | the page's language and its territory (`fr_BE`): the one the author gave the language, else the language's usual one (`fr_FR`). A language's territories are the regions where Unicode CLDR has it, each an officially assigned ISO 3166-1 alpha-2 code, its usual one CLDR's likely one, in one table in `socialPreview.php`; a language CLDR gives none (Esperanto) writes none. On a multilingual site, each other language is an alternate, by the same rule |
| `og:image`, `og:image:width`, `og:image:height`, `og:image:type`, `og:image:alt` | the page's picture, else the site's: a file of Media's images, with the size, the type and the description Media's metadata holds; a picture no longer in Media writes none. A description Media holds as a translation key (its alt text per language) is read in the page's language from the word file that language's pages read; a language with no text, or an empty one, writes no `og:image:alt` |
| `twitter:card` | the page's card type, else the site's, else `summary_large_image` for a page with a picture and `summary` without |
| `twitter:site` | the site's X account |
| `theme-color` | the site's theme colour |

The values are the project's `data/social-preview.json`: the site's picture, card type, X account,
theme colour and territories, and each page's picture and card type. `setSocialPreview` writes them
and a page's description; `getSocialPreview` answers them with what each page's tags say, each
language's territories, the warnings per platform and the platform table they come from (for each
platform: the picture's sizes, shape, file size and formats and whether a picture missing one is
still shown small, the texts' lengths, and the lines a computer and a phone show, each figure with
its source and the date it was read). The panel's Social previews page draws each platform's card
from that table
([ADMIN_PANEL.md](ADMIN_PANEL.md) §9.19). A response that is not a page of the
site (a 404) carries the theme colour alone.

**Every address in these tags is a full one**, composed when the page is served by one function,
`qs_full_address()` (`requestRuntime.php`, which a build carries), on `/p/<projectId>/` and in a
build alike:

- the scheme: `https` when the server says so (`HTTPS`, or port 443), or, where the deployment
  declares `QS_HTTPS_ONLY` (§7), when a proxy in front says `X-Forwarded-Proto: https`;
- the host: the validated one (`qs_request_host()`: its shape check and `QS_TRUSTED_HOSTS`, §7),
  or, where the installation declares its hosts, the project's own (§7, *Previews on hosts of their
  own*);
- the base: the address the deployment declares in `QS_PUBLIC_BASE_URL` (§7) when it declares one
  (an absolute address is taken whole, its scheme included; a path is completed with the scheme and
  the host above), otherwise the base the request derives: `/p/<projectId>/`, or a build's `/` or
  `/<space>/`;
- the path.

No request header reaches an address any other way: a malformed `Host`, a host outside
`QS_TRUSTED_HOSTS` or an `X-Forwarded-Host` changes none.

---

## 7. Multi-project model

One QuickSite installation hosts any number of projects, each with its own config, routes, templates, translations, interactions, assets, and backups:

```
secure/projects/
├── k7m2p9xq4/       # named "Portfolio" in its config/project.json
├── h4w8tn3ra/       # "Client website"
└── r3d6bwx2m/       # "Documentation"
```

**A project always has exactly one owner, and may have any number of members.** Whoever runs `createProject` owns the result from its first moment; no project is made without an owner, and there is no way to walk away from one without handing it on first. Everybody else who works on it is a **member**, holding one of the shipped implementation's six roles (§3) on that project and nowhere else — the same account can be an owner here, an editor there and a stranger to a third. The shipped implementation keeps one roster a project, outside the project's folder, and that roster is the only place a person's role is read from ([PROJECT_STRUCTURE.md](PROJECT_STRUCTURE.md), *Who belongs to a project*). So a clone, an export, a backup or a build says nothing of who belongs to the project it came from.

Who may change a membership, and how, is the user interface's to answer, each member command being handed to it whole (§3, *Who belongs to a project*). The shipped implementation's rules are a **consent model**: a member granted `project.members` (as shipped, an admin or the owner) *invites* an existing account to a role (rank-checked at send), the invitee sees the offer in their own invitation inbox, and the grant materializes only when the invitee accepts — where the inviter's authority is **re-validated** (an offer is void once its inviter has left the project, or no longer holds a role above the one offered). The offer is the project's decision and the answer the person's: `acceptInvitation` and `declineInvitation` are global commands open to anyone signed in, since an invitee belongs to no project yet, and each acts on the caller's own invitation alone. Pending invitations live in a separate `invitations` block of the roster, so a pending entry is structurally unable to grant access — a role is read from `members` only. Users are targeted by their opaque `user_id` (found by their whole display name, an operation of the account door, `findPeople`, where it is offered, or given by the person, who reads it on their own account's page); membership output references people as `{user_id, name}` and never exposes the private login username. Ownership rotates atomically via `transferOwnership` (owner-only, member-only target, confirmation required); removals and project deletions leave the affected person a dismissable notice, and a proposal refused leaves one to whoever made it, while self-initiated exits (leave, decline, withdraw) leave none. A notice is part of the change it tells of: both are written, or neither. A role changed by someone else (`changeMemberRole`, and the new owner of a transfer) leaves a dismissable notice too, beside any other the member has about that project: the project, the role they were last told of, the new one and the account that changed it; the one who made a change is never told of it.

Membership can also start from the **other side**. With the project's `join_policy` set to `open` (`setJoinPolicy`, default `closed`), an authenticated outsider may knock (`requestToJoin`) — a mandatory-note ask, fixed at the lowest role, `viewer` — that a member granted `project.members` answers with `approveJoinRequest` (for the role asked for or another the approver names, below the approver's own either way; joins immediately: both consents now exist; a dismissable notice names the role given) or `denyJoinRequest` (mandatory reason, dismissable `refused` notice; re-asking is blocked until the notice is dismissed). Separately, a member granted `project.propose` (as shipped, every one) may `proposeMember` — vouch an outsider with a mandatory note, at a role no higher than the sponsor's own rank (a viewer proposes viewers, an editor up to editors); the proposal grants nothing, the person is told nothing, a refusal is told with its reason to the sponsor alone (one notice for each person they proposed), and on validation it *converts into a normal invitation* carried by the approver's rank (`sponsored_by` preserved), which the person accepts or declines like any invite — membership always materializes on exactly two consents: the person's and a ranking authority's. Enumeration posture: a project with a closed policy answers a knock identically to a nonexistent one; opening the policy deliberately makes it knockable-by-id (flagged by the command). A requester's own inbox shows the project's *id*, never its name, until they are a member. Two read surfaces complete the picture: `getProjectRoster`, in a category of its own which every shipped role grants (`project.roster`), answers the active members (no pending queue — adjudication data is `listMembers`', in `project.members`), and a sponsor reads their own outgoing proposals with `listMyProposals` (pending validation, or approved and awaiting the person's answer).

**Project visibility.** Every project's `/p/<projectId>/` view requires membership, whatever the role: a site reaches anyone else as a deployed build (§11). The gate asks one thing, whether the project is among the caller's (§3, *Which projects are theirs*), at every request, for a page and for each of its files: somebody taken out of a project is refused from the next one. On an installation of one address, identity is the user interface's answer on a page's surface (§3), where the example reads the panel's own session cookie and nothing else: a preview iframe is a plain browser navigation and can carry no header of its own, and the cookie is scoped to the whole origin so `/p/<projectId>/` receives it. Every request this gate sees is therefore same-origin with the panel, since `/p/<projectId>/` is the only way a project is served here — the credential that is available is the credential that is required. Where each project has a host of its own, the panel's session never reaches it: a pass says who reads, and the same question is asked about them (*Previews on hosts of their own*, below). An agent has no session: on every installation it reads the pages of its projects by a link it asks for, and a pass (*The pages an agent reads*, below).

A refused `/p/<projectId>/` request answers `404` with a plain, engine-owned status page — the **same status, headers and bytes** an id that names no project at all gets. Whether the visitor is anonymous or signed in as a non-member makes no difference: a project is indistinguishable from one that does not exist, so `/p/` cannot be used to discover which project ids are real. (The cost is deliberate: on one address, a signed-out member of a project also sees `404` rather than a prompt to sign in. On hosts of their own, a page opened in a tab leads to the sign-in page, for every name alike.) The page borrows no project's templates — rendering the requested project's own error page would hand a non-member that project's styling — and it names nothing. A deployment can substitute its own static pages for these engine-owned statuses by declaring `QS_ERROR_PAGE_<status>` (e.g. `SetEnv QS_ERROR_PAGE_404 /404.html`): the value must be a root-relative `.html`/`.htm` file inside the document root, is served with the real status code, and an invalid value is logged and ignored. (A missing *page* inside a project that did resolve is different — that renders the project's own 404 template, no configuration involved.)

**Reaching a project, and choosing one to edit — two different questions.** Every project is live-rendered at its own `/p/<projectId>/`, out of its own `secure/projects/<projectId>/public/` folder. No project is privileged: they are served the same way, from their own folder, with nothing materialised elsewhere. Whether a given visitor gets in is decided by the membership rule above and by nothing else.

**Selection is per user, and is not access.** The project a user selected (kept for them by the user interface, §3, and written at the account door's `selectProject`, as the panel does) is the one their admin panel opens; with none selected, or one that is not among their projects, it opens the first of theirs, by name, then id. The visual editor edits one project at a time, previewing it through that project's own `/p/<projectId>/` view in editor mode. The selection is a preference, **never an authorization input**: every request is authorized afresh in the project it names (§3). So two users can edit two different projects at once without colliding, and a project nobody has selected is still reachable at its own URL by everyone the gate admits.

Static sub-resources under `/p/<projectId>/` are served by PHP through a jail that cannot leave that project's `public/` folder (§8). How long a copy of one may be reused, and by whom: everything is cacheable for five minutes and marked `private`, which lets the visitor's own browser keep a copy and forbids a shared cache — proxies and CDNs included — from holding one it could hand to somebody the gate never admitted. `private` and not `no-store`: a member is entitled to the bytes they just fetched, and refusing them a stored copy would also throw away revalidation, making every navigation refetch in full to prevent something `private` already prevents.

**Production is a build.** The authoring install serves projects at `/p/<projectId>/` and
nowhere else; a project reaches the public by being **built** (§11) and deployed as a
self-contained site with its own web root and its own vhost. A domain is never pointed at the
authoring install to serve a project directly out of it (a project's own host, below, shows it to
its members and their agents alone). That means the public gets compiled
pages rather than JSON re-parsed on every request, and it means the authoring install's other
projects are not reachable from a production domain at all — there is no path between them to
secure.

Beside `QS_ERROR_PAGE_<status>` (above), three per-vhost variables remain, and none selects a project:

- `QS_PUBLIC_BASE_URL` declares the public base that absolute-by-spec artifacts (`sitemap.txt`)
  are generated against. A sitemap has to name the URL the site will be *deployed* at, which the
  authoring install cannot derive from the request it is answering, so the deployer declares it.
  It also covers sub-path mounts and reverse proxies, where the request-derived origin would be
  wrong. In-page links, scripts and stylesheets are root-relative, need no declaration and are
  never moved by one: a page composes them against the base it is served under. The full
  addresses of a page's link-preview tags (§6.4) are composed against it too, on
  `/p/<projectId>/` and in a build, which reads it from its own vhost.
- `QS_TRUSTED_HOSTS` (optional) pins the Host header: a request presenting any other host has
  its URLs composed against the first listed host instead. Where the installation declares its hosts
  it is not read: their file is the pin, and any other host is refused (below).
- `QS_HTTPS_ONLY` (optional, off by default) declares the site served over HTTPS only: `1`, `on`,
  `true` or `yes` turn it on; `0`, `off`, `false`, `no` or nothing leave it off; any other value
  reads as on, logged.

**A request's scheme is one test** (`qs_request_is_https()`): `https` when the server says so
(`HTTPS` on, or port 443). A proxy that ends HTTPS in front of the server is heard in one of two
ways. The server passes `HTTPS on` to PHP (nginx: `fastcgi_param HTTPS on;`), or the deployment
declares `QS_HTTPS_ONLY`: then a proxy's `X-Forwarded-Proto: https` counts as well, and every
request that did not arrive over HTTPS is turned away at the installation's entry points, the
panel, the management API and `/p/<projectId>/` alike — a `GET` or `HEAD` redirected (302, never
kept by a cache) to the same address in `https` on the validated host, with its port left out,
and any other method refused with 403. Without either, `X-Forwarded-Proto` is not read, since any
sender can write it: behind such a proxy the request reads `http`, the panel's own writes are
refused as another origin's, signing in first (their `Origin` is `https://…`, §8) and OAuth's `redirect_uri` reads
`http`. No `Strict-Transport-Security` header is sent; a deployment that wants one sets it in its
server.

That scheme is the request's origin (`qs_request_origin()`): the installation's own base address,
a project's `/p/<projectId>/` base, a sitemap's default base, and the origin the CORS check and
the refusal of another site's request (§8) compare a browser's `Origin` with. The full addresses
of a page's link-preview tags (§6.4), OAuth's `redirect_uri` and the `Secure` attribute of every
cookie QuickSite sets ask the same test. A build carries the test and reads the same variable; the
HTTPS-only refusal is the installation's alone. Where the installation declares its hosts, every
address of a project is under that scheme too, on the project's own host (below).

Copy-paste vhosts for both servers ship in `secure/deploy/apache-vhosts.conf.example` and
`secure/deploy/nginx-vhosts.conf.example` (shared hosting can put the same `SetEnv` lines in a
`.htaccess`). A malformed `QS_PUBLIC_BASE_URL` is logged, and the derived base used in its place. An
entry of `QS_TRUSTED_HOSTS` that is no host is left out, with no line in the log; with none left, no
host is pinned. A mistyped `QS_HTTPS_ONLY` turns it **on** (above): an install served over plain HTTP
then answers nobody until the value is corrected.

The **web root carries no QuickSite fallback**: it serves real files only. Nothing is rendered
there, so an operator can place their own hand-made site at the domain root without QuickSite
squatting it (the shipped `.htaccess` also disables directory listings there). Where the
installation declares its hosts, those files are answered on every one of them (below).

**Generated client artifacts are per-project.** The compiled `qs-api-config.js` / `qs-enums.js` / `qs-route-schema.js` are written into each project's own `public/scripts/` when its API / enums / routes change — one copy, in the folder that project is served from. Serving `/p/<projectId>/` regenerates any missing or stale artifact on demand, checking the dates of individual component files as well as their folder, and an import makes all three from the imported data (an archive carries none).

The accounts and what each role grants (the user interface's, §3), the command categories, command code, interaction schemas, and the admin panel are shared across all projects.

### Previews on hosts of their own

On one address, the panel and every project's pages are one origin to a browser: a script that ran
in a page could act in the panel as the person who opened it, and read what any other project keeps
in the browser. No project can put a script of its own in a page (§8). An installation that declares
its hosts has the browser's own wall behind that rule: a project's pages answer on that project's
host and nowhere else, the panel and the API on the panel's host and nowhere else.

The hosts are declared in one file, `<secure>/management/config/hosts.php`, written by the setup
script (its item 14, *Preview addresses*) or by hand from the example beside it:

| Key | Holds |
|---|---|
| `panel` | the panel's host as a browser's address bar shows it, with its port when it shows one: `quicksite.example.com` |
| `projects` | a project's host, with one star in the place of the project's id, alone in the first part of the name or at that part's end: `*.preview.example.com`, `p-*.example.com`, 54 characters at most before the star. It has the panel's port, and the panel's own host is none of the names it stands for |
| `pass_minutes` | how long a pass lasts (*How a project's host knows its reader*, below): a whole number from 1 to 60, 15 when left out |

- **With no such file the installation has one address**, and everything is as the rest of this
  document says it.
- **A file that is there and wrong stops every request**, the panel's included: one that cannot be
  read, or where a key is missing, unknown or holds something else. One line in PHP's error log names
  the file and the key, never the value. Read as absent, a typing error would put everything back on
  one address without a word.
- **The file is the installation's.** No command writes it, and no archive, export or build carries
  it: a built site answers on whatever host serves it.
- **Setup writes it whole, in one move,** and only a text this rule found right: it asks the rule
  (`previewHostsSetup.php`, which calls the one function every request is held to), as the account PHP
  runs as when it is run as root. In a file the operator wrote it changes the two names and leaves
  every other line. On a Linux server `setup.sh check` says which of the kinds below the installation is,
  whether the file is right, and whether the panel's host and a project's answer.

**What each host answers.** Every entry point holds the request to its host (`qs_hosts_bind()`,
`previewHosts.php`), before the HTTPS-only refusal, before anybody is asked and before anything is
written. The host is the request's own `Host` header, compared without its capitals, a dot at its end
or a port an address does not show. No header about another host (`X-Forwarded-Host` and its kind) is
read, and neither is `QS_TRUSTED_HOSTS`.

| The request is at | What is answered |
|---|---|
| the panel's host | the panel, `/admin/api/`, `/management/` and the account door. A `GET` or a `HEAD` of `/p/<projectId>/…` is redirected (302) to that project's host, its path and its query as they came, for every id a host's name can hold, whether a project has it or not |
| a project's host | that project's pages and files, at `/p/<projectId>/…`, and the routes check of `/p/` (§6.1), which says nothing of anybody; nothing else |
| any other host | nothing; one line in PHP's error log names it |

What a host does not answer gets the `404` of *Project visibility* (above), the same page whatever
the reason. **A real file under the document root never reaches QuickSite, so the web server answers
it on every host:** the panel's scripts and stylesheets, which say nothing of anybody, and an
operator's own site placed at the web root, its PHP included. That site is then at the same origin as
every project's pages: give it a virtual host of its own.

**Three kinds of installation**, by the names its operator has:

| The previews are | For instance | What the browser keeps apart | For |
|---|---|---|---|
| on another domain than the panel's | `quicksite.example.com` and `*.example-preview.net` | the panel, wholly; and each project's pages, with what each keeps in the browser. A page can still write a cookie for the domain the projects share, which another project's pages then receive | people one does not know |
| on names under the panel's domain | `quicksite.example.com` and `*.preview.example.com` | the pages, and what each keeps in the browser. A page can still write a cookie for the domain they share, which the panel then receives beside its own | one's own people |
| on the installation's one address | `example.com/admin/` and `example.com/p/<projectId>/` | nothing | people one would give one's own password |

**The panel says which kind it is where somebody is let into a project** (the Members page's *Invite*
form and its approvals, and My memberships, where an invitation is accepted): on one address, to
share a project only with people one trusts as oneself; with hosts of their own, only with people one
trusts, since whoever can change a page still decides what it shows.

The names need a record (a wildcard one holds every project's), a web server that answers them from
the installation's public folder, and over HTTPS a certificate that covers them; no route of the web
server changes. A server in front of that one hands on the host the browser asked for, its port with it:
otherwise every request is at a host the file does not name. The panel and the projects answer under one scheme. On one's own computer, names that
end in `.localhost` need no record and no certificate.

**How a project's host knows its reader.** The panel's session is a cookie of the panel's host, which
no other host receives. So the engine carries what `identify()` answered there to one project's host,
for a short time (`previewPass.php`):

1. A **ticket** is made at the panel's host, for somebody `identify()` has just named and a project of
   theirs. It opens nothing. It serves once, within a minute, at that project's host alone; and a tab's,
   which travels in an address, in the browser that began the way alone. The project's host gives that
   browser a short cookie before it sends it to the panel, and the panel a digest of it, which the
   ticket keeps.
2. There it becomes a **pass**, a cookie of that host. It opens that one project's pages and files, to
   read, for `pass_minutes`, and never past the end of the session it came from, when `identify()`
   gave one (`ends_in`). A ticket that serves no more gives none: a tab goes round again, and the
   editor is answered a `403`.

Each is of one of three kinds, written in it: for a page opened in a tab, for the visual editor and its
frame, or for an agent, a program that calls for the person (§3). An agent's holds the agent's id beside
the user id, and comes by a link (*The pages an agent reads*, below).

| The pass of | Over HTTPS, and on `localhost` names | Over plain HTTP on any other name |
|---|---|---|
| a page opened in a tab | `__Host-qs_preview`: `Secure`, `SameSite=Lax` | `qs_preview`: `SameSite=Lax` |
| the visual editor and its frame | `__Host-qs_preview_e`: `Secure`, `SameSite=None`, `Partitioned` | `qs_preview_e`: `SameSite=Lax`, which reaches the frame only between names of one domain |
| an agent | `__Host-qs_preview_a`: `Secure`, `SameSite=Lax`, over HTTPS alone | `qs_preview_a`: `SameSite=Lax`, on `localhost` names too |

An agent's is `Secure` over HTTPS alone: a program may hold it in the place of a browser, and most programs
that keep cookies send none marked so over plain HTTP, on a computer's own names either.

What answers for a browser on its way to the panel is `qs_preview_ask_…`, kept ten minutes at most, with
the prefix and the attributes of a tab's pass; its name ends with the start of its digest, so that tabs
opened at once have one each, and a browser holds ten at most. All are `HttpOnly`, with `Path=/` and no `Domain`. They are cookies of the engine's, which no call to
an outside API carries (§9.4).

**Nothing of a project is shown under an address that holds a ticket.** The panel puts it first in the
query. The project's host looks for one in the query as it came, not in what PHP read of it, whatever the
address names, a page, a file or an address of the editor's; it is spent before anybody is asked, and the
answer is a redirect to the same address without it. That is the wall against whoever wrote the link
that is followed. The short cookie ties a ticket to a browser and not to a person, since its digest
travels in an address too: it is a second wall, against everybody else who reads the ticket's address,
and the redirect is never loosened on its account. An agent's link has the first wall alone: it opens for
whoever opens it first (below).

**What the user interface is asked there:** `offers()`, then `projects()` and `describe()` about the
user id the pass names, at every request, a page's and each of its files'. Somebody taken out of the
project is refused from the next one, and an id nobody has any more reads nothing. One page asks a
fourth question about that id: the visual editor's, shown with live data on a route that reads an API,
asks `allowed()` whether they may be told why an answer did not come, since the reason names the API.
For an agent's pass `agentProjects()` is asked too, about that id and the agent's.
`identify()` is never asked. The implementation is handed a request with no cookie and no
`Authorization`, both being the site's own there, and no cookie it asks for is written. So it answers
`projects()`, `describe()` and `allowed()` from the user id alone, and `agentProjects()` from the two ids,
never from what `identify()` remembered in the same request.

**A page opened in a tab with no pass** leads to an address of the panel's host, `/admin/open`, for
every name alike, so that no answer says which ids are real:

| Who opens it | What they get |
|---|---|
| somebody signed in whose project it is | the page, with nothing to see of the way |
| nobody signed in | the sign-in page, whatever the name, then what somebody signed in gets. Where people sign in elsewhere (`sign_in_elsewhere`, §3), they sign in there, then follow the link again |
| somebody signed in whose project it is not, or who asks for a name no project has | the `404` |
| a browser that keeps no cookie of the project's host | after two tries, a page of the panel's that says so |
| an agent's program, whose pass opens nothing more | the sign-in page, as nobody signed in: the agent asks for another link |

A tab's pass past half its time takes the same way at the next page, unseen while the session lasts.
Whatever is no page opened in a tab gets the `404`: a picture, a stylesheet, a form sent, and what a
script asks for, where the browser says what it asks for (over HTTPS, and on `localhost` names; over
plain HTTP on any other name it does not, and a page a script asks for is taken for a tab's). The
visual editor takes its pass itself, before its frame asks for a page
([ADMIN_PANEL.md](ADMIN_PANEL.md) §8.5): an address of its frame's (`_editor`, `_component`) with no pass
never leads to the panel, and gets a `404` that also says so to the editor.

**When a preview ends:**

| What happens | It ends |
|---|---|
| the person is taken out of the project or leaves it, or the project or the account is deleted | at once |
| they sign out in the panel, or change their password, here or in another browser: an answer of the account door that clears or replaces a cookie of somebody recognized, or an operation of theirs that failed half way (§3) | at once, in every browser of theirs; one where they are still signed in takes another pass, unseen |
| their session ends another way: one of its limits, an account disabled | within `pass_minutes`, one minute more at most: a ticket made just before may still become a pass |
| an agent ends, whatever ends it, or the project is taken from it | at once, for what that agent had opened. Its person's sign-out alone leaves it, as it leaves the agent |
| an agent goes on under its id with another credential, as one connected again does | for what the former credential had opened: at once when the user interface says so (`qs_agent_previews_end()`, §3), as the shipped one does; otherwise at the agent's first request with the new one |

**What is kept** is one small file for each ticket and each pass, in `<secure>/tmp/preview-passes/`,
never their value: reading the folder opens nothing. A person has twenty tickets and fifty passes at
most, and the oldest goes first; an agent's are counted apart (below). A pass is for one project in one
browser, the editor's apart from a tab's, and one that is renewed stays until its own end. A sign-out or a
password change also leaves one mark for the person, whether or not they ever opened a preview, kept five
minutes, so that a request under way beside it makes no pass; an agent's former credential leaves one in
the same way, for that agent, kept two hours. Of each agent that calls, a digest of the credential it last
called with is noted, with the moment of that call: for about two hours after its last one. It goes at
once with an agent its person disconnects, or that disconnects itself, in the shipped implementation, and
with the person in any. One ticket spent in twenty also removes what is past its time, and so do an agent's
first call and `php secure/tools/session-sweep.php` (§3). With `<secure>/tmp/` closed to PHP no preview can be
opened there, and whoever asks is told so (§8, *A data folder that is closed*).

| The file | What it is |
|---|---|
| `t-<SHA-256 of the value>.json` | a ticket |
| `p-<person>-<SHA-256 of the value>.json` | a pass, a person's own or one of their agents' |
| `e-<person>` | the mark of a person: when their own passes were last ended |
| `a-<person>-<agent>` | the mark of one of their agents: when those of its former credential were |
| `c-<person>-<agent>.json` | the credential that agent last called with: a digest of it, never itself, and the moment of the call that noted it |
| `.lock` | held while one of these is noted, one at a time |
| `w-<random>` | a file being written, or a ticket being spent |

`<person>` and `<agent>` are the first 16 characters of the SHA-256 of the id, so no name holds an id.

**A project's own address is composed in one place** (`qs_project_origin()` and `qs_project_base()`).
The panel's links and the editor's frame, a sitemap's default base, a page's full addresses (§6.4) and
the return address shown for a sign-in provider all follow it. A project answers on its host when its
id can be a host's label: lowercase letters, digits and inner hyphens, a letter first, and no more than
63 characters with what the pattern has before its star. Every id the engine draws is one. A folder
named by hand may not be, and its pages are then shown to nobody.

**For whoever declares the hosts of an installation in use:** each sign-in provider's return address,
registered for a project's pages, is registered again with the project's host, and an outside API that
lists the origins it accepts is told the project's.

### The pages an agent reads

An agent, a program that calls for a person (§3), reads the pages of its projects as they are now,
unpublished ones too, on every installation, whether or not it declares its hosts. Its token opens no
page, and goes in no address and in no browser. So the agent asks for a **link**, by the command
`getPreviewLink` ([COMMAND_API.md](COMMAND_API.md), *Looking at a page*): a page's own address, with a
ticket in it (`qs_preview_link()`, `previewPass.php`). It opens once, within a minute, for whoever opens
it first, with a program that keeps a cookie or with a browser. They are redirected to the same address
without the ticket, and have a pass, the cookie `qs_preview_a`. A link is opened as a page: a picture, a
frame or a script that asks for it, where the browser says so, spends it and gets no pass.

- **What the pass opens** is that one project's pages and files, to read, for `pass_minutes` (a quarter
  of an hour on an installation of one address), and never past the agent's own end, when `identify()`
  gave one (`ends_in`). It opens no other project, not another of the agent's either, nothing of the
  panel, and no address of the visual editor's (a page drawn for its frame, a component by itself, live
  data asked for a trial, the editor's own files). Nothing can be sent with it. It is never renewed: the
  agent asks for another link.
- **Whoever opens the link first reads the project.** The program that asks and the browser that opens
  are two, and the engine cannot know whose the second one is, so it ties the link to neither: whoever
  reads the link first, within its minute, reads that project for as long as the pass lasts. The link is
  in the command's answer and in no log of QuickSite's: the project's history says that the agent asked
  for one, and to which page. And an agent held to the address it connected from (§3, *Agents*) is held
  to it for its commands, not for a link, which opens from any address.
- **Whoever opens a link sees a page its author made.** On an installation of one address that page stands
  at the panel's own address, before somebody who may be no member of the project and accepted nothing from
  them. No script of the author's is in it, but they decide what it shows, and where what is typed in it
  goes. So nobody types a password in a page that a link opened. And there a link gives no pass where the
  browser says that another page led to it (`Sec-Fetch-Site`): it is made for a program, and for a browser
  that is given its address. Its ticket is spent all the same. A browser says nothing over plain HTTP, but
  on a computer's own names; and it names no page where an address that somebody typed, or opened from
  another program, redirects to the link. The rule on passwords is all that holds there. On a project's own
  host the page stands apart from the panel's, and a link serves wherever it is followed from.
- **The pass ends with the agent, from the next page or file.** It holds the agent's id beside its
  person's, and one that holds none opens nothing: an agent is never taken for its person. The user
  interface is asked whose the project is for the two of them, `projects()` and `agentProjects()`, at
  every request, a page's and each of its files'. So whatever ends the agent, or takes the project from
  it or from its person, closes what it had opened (*When a preview ends*, above).
- **It ends with the credential too.** An agent connected again goes on under the same id, with another
  credential. What the former one had opened is closed at once when the user interface says so, as the
  shipped one does (`qs_agent_previews_end()`, §3), and otherwise at the agent's first request with the
  new one: each link and each pass holds a digest of the credential it was asked with, and opens only while
  that is the one the agent last called with, which the engine notes as it calls
  (`qs_agent_passes_follow()`). A request of the former one that was still under way then is given no link,
  and changes nothing.
- **Its links and passes are counted apart.** Each agent has five links waiting and ten passes at most:
  one more, and its own oldest goes. It never ends a tab of its person's, nor another agent's pass.

**On an installation of one address the session speaks first,** and an agent's pass is the only kind there
is. The user interface is asked who calls, as for any page, and the pass is read only where it recognizes
nobody, for a project's pages and files alone:

| What is asked under `/p/<projectId>/` | Where nobody is signed in | Where somebody is signed in |
|---|---|---|
| a link that serves | the redirect, with the pass | the redirect, and no pass: the link is spent, and they read by their session |
| a link that serves no more: opened already, late, or another project's | at once what its address answers without the ticket, with no redirect | the same |
| a page or a file, to read, with the pass | the page or the file, for as long as the pass lasts | what their session reads |
| anything sent, or an address of the visual editor's, with the pass | the `404` | what their session reads |

So a pass left in a browser opens nothing for somebody who signs in there and closes nothing to them, and
nothing they do is taken for the agent's. The cookie goes to that project's addresses alone (its `Path` is
`/p/<projectId>`, after the installation's URL space when it has one): neither the panel, nor a command, nor
another project receives it. It has no `__Host-` prefix there, which is for a cookie of a whole host. The
panel's own reader of a project's files (`/admin/files/<projectId>/`, §8) asks the session alone, and no
pass opens anything there.

**On a project's own host** the person's own pass is read first, and the agent's only where there is none.
A browser that holds a living pass of the person's own as it opens an agent's link is given none: they read
by theirs, and nothing is left there once they sign out. In a browser where the agent opened its link and the
person had no pass, the agent's stays when they sign out, until its own time is over.
Once the agent's opens nothing more it is as if it were not there: a page leads to the sign-in page (*A
page opened in a tab with no pass*, above), and a file gets the `404`.

---

## 8. Security boundary

The single most important architectural rule:

> **`public/` is the only thing the web server serves. Everything in `secure/` is reachable only via PHP `require_once` from inside `public/`.**

This puts auth tokens, project sources, command implementations, builds, backups, and logs out of reach of any direct HTTP request, even with directory traversal.

Other layered protections:

| Concern | Protection |
|---|---|
| Path traversal | All file paths normalised and checked against `..`; whitelisted base directories; helpers in `secure/src/functions/PathManagement.php`. |
| XSS in JSON content | Only allowlisted tags render: a tag must be on `TagRegistry::ALLOWED_TAGS` and off the blacklist (`script`, `noscript`, `style`, `template`, `slot`, `object`, `embed`, `applet`) — anything else is dropped. The two lists answer different questions, and a tag can be on neither: the blacklist names tags that would be a *security* problem, while a tag that is merely unusable is simply absent from the allowlist and refused as unknown. URL attributes (`href`, `src`, `xlink:href`, `ping`, `srcset`, `imagesrcset`, …) accept only `http` / `https` / `mailto` / `tel` schemes plus relative / anchor / protocol-relative values; everything else becomes `#`. An attribute that lists several addresses (`srcset`, `imagesrcset`, `ping`) is held to it address by address, a refused one drawn `#` in its place, and a structure holding one is refused on write (`UrlPolicy::mapAddresses()`, `refusedAddress()`). All attribute values are HTML-escaped, and an attribute *name* must be a well-formed identifier (letters, digits, underscore, colon, hyphen) or the attribute is dropped. The renderer and the compiler enforce all of this identically (`TagRegistry::isRenderable`, `TagRegistry::isRenderableAttributeName`, `UrlPolicy`), so preview and built output agree. A binding (a list item's `data-bind-attr`, an endpoint's response binding) sets an attribute in the browser after the page is served, and `qs.js` holds it to the same rules: a malformed name, an event handler, `srcdoc`, and an iframe's `src` or `sandbox` are not written, and a URL attribute's value keeps to the same allowlist, a refused one written as `#`. Nor does a binding write any `data-consent-*` name, which the consent banner and popup read to decide what a click records, or a `meta`'s `content` or `http-equiv`, which together make a refresh. A `meta` refresh's address (the address its `content` holds when its `http-equiv` is `refresh`, found where a browser finds it) is a URL sink too: it keeps to the same allowlist, a structure holding a refused one is refused on write, and both render paths draw one already stored, or filled in when the page is served, with `#` in its place. |
| Inline JS injection | `on*` attributes only accept the `{{call:fn:args}}` syntax (see §9), transformed to allowlisted `QS.*()` calls (`CallTransformer`); raw JS is rejected. The tag policy is also enforced by the commands that take a tag or a whole structure from the request (`addNode`, `editNode`, `editStructure`, `addComplexElement`, `createSnippet`) and by `importProject` over every structure in an archive, and the attribute-name, URL-scheme and `on*` policies by every command that writes a structure file, so unsafe values are refused on write, not just dropped at render. The write-side check is a second layer, never the only one: projects can already hold structures written before a rule existed, and only the render/compile gate protects a page built from those. The same structure writers refuse a `data-bind-attr` that names what a binding cannot write, and `editApi` refuses a response binding's attribute by the same rule; the browser refuses both again, as the row above says. A `meta` refresh is judged on its `http-equiv` and its `content` together, by the same writers. |
| File upload | MIME sniffed from content. For a `.svg` upload MIME sniffing misses, the XML root must be `svg` in the SVG namespace. Every file stored under `.svg` is cleaned before it enters the project's public folder, and so is a drawing sent under another picture's name (next row). Per-category size caps apply and JS uploads are disallowed. A file fetched by link comes over HTTPS only, its certificate always checked: against the list `php.ini` names (`curl.cainfo`, else `openssl.cafile`), else the system's own (on Windows, its certificate store). |
| Drawings (SVG) | A drawing opened by itself is a document, and a document can run script. What an SVG may keep is one class's rule (`secure/src/classes/SvgSanitizer.php`), applied where one enters a project (an upload, a template's drawing, an import) and again where a build publishes it. **Removed:** script, `foreignObject`, `set` and `handler` elements; every element of the web page's language (XHTML), whatever its name and wherever it stands; `on*` attributes; a link's address whose scheme could run something, or that carries data other than a raster image; an animation of a link's address or of a handler, and any animation whose `attributeName` is not a plain word (letters, digits, hyphens); a `<use>`, an `<image>` or a `<style>` that loads from another site. **Kept:** the shapes and their styles, the animations of every other attribute, `<animateMotion>`, and what a drawing program writes beside the drawing (its own elements, the licence, the author). A file is refused when it does not read as XML, when its cleaned text would not read by itself (it uses an entity its own DTD defines, as some older drawing programs write), or when its root is one of the elements removed: an upload answers `400`, an import skips it and names it, a build leaves it out and names it. One that lost something says so: an upload's answer (`cleaned`), a build's (`cleaned_drawings`). A clone and a restored backup copy a drawing as the project holds it; the build cleans it. On `/p/<projectId>/` and at the panel's address for a project's files a drawing is also answered with the sandbox policy of the rows below, and a built site's web server sends the same for its `.svg` and `.xml` files (§11.1). Cleaning needs PHP's DOM extension: where it is missing, an upload of a drawing, an import whose archive holds one and a build of a site that holds one are refused before anything is made (`500 server.missing_extension`), and everything else goes on. |
| AuthN / AuthZ | Who calls is asked of the user interface on every request, and nothing a client sends is taken for it (§3, *The user interface*); a project's own host alone reads instead a pass the engine made of that answer, and on one address, where that answer is nobody, a project's pages are open to an agent's pass (§7). Signing in is no command: it is answered at the account door, whose POSTs a page of another origin cannot send whatever the CORS settings allow (§3, *The account door*). As shipped: a username and a password → a session the shipped implementation keeps in a file of its own (an HttpOnly cookie) plus a per-session token, both required on every Management call of a person's; or, for a program they connected, an agent's token alone, of which only the digest is kept (§3, *Agents*). What a caller may run is asked of the user interface too, for each command that needs a grant, in the project the call names (§3, *Roles and permissions*): as shipped, the role they hold there decides. A program that calls for a person, where the implementation knows any, may do less than they may and never more, and nothing of what is their own (§3, *An agent that calls for a person*). A refusal is logged. A generation counter on the account ends every session of it, and every agent, at once. Failed sign-ins are limited per username and per address, each attempt counted before its password is checked (§3, *The shipped implementation*). The panel's own JSON endpoint (`/admin/api`) demands a session's pair, and refuses an agent, through the one gate such an endpoint has (`secure/admin/functions/adminJsonEndpoint.php`): it runs engine code on the caller's behalf, so it must not be reachable on a weaker credential than the commands themselves. A request from nobody gets a `401` with `WWW-Authenticate: Bearer`, the scheme alone, on a command, at the account door and on that endpoint. |
| A project's keys | The keys of its sign-in (§11.2) and those its APIs ask for (§9.4) are in two files of its `data/`, each written whole, one change at a time (§6.2), and, where the system keeps file modes, readable by the account PHP runs as alone. **No command answers one**, only whether it is saved. A clone copies neither file; an export and a build carry the build keys alone, the real ones only when somebody who may set each kind the project holds asks for them. An export and a clone also leave out any other file of `data/` named for one of the two, such as a copy somebody kept beside it (`api-keys.old.json`); a backup keeps it. What carries real keys goes only to somebody who may set each kind it holds, judged by what its own files of keys hold (§11.2), and nobody else deletes such a build. An API's key goes to the one server it was saved for, whatever the registry says at the moment of the call. |
| CSRF on admin | **The engine refuses a request another site's page sent, whatever the implementation of the user interface checks.** A browser says so itself: an `Origin` that is not the panel's (a project's own host is another, §7), or a `Sec-Fetch-Site` of `cross-site` or `same-site`. A command refuses such a request under any method, `403 request.cross_site`, unless its `Origin` is one the CORS settings (below), read first, allow; `help`, which reads nothing of anybody, never does; the panel's JSON endpoint refuses every one, and the account door every POST. An agent's request (§3) is refused by the first two whatever those settings allow, and by the door under any method: what it sends works alone, with no cookie a browser would keep to itself. A script or another server sends neither header, and passes. Over plain HTTP to a real host, a browser sends neither with a followed link or a picture's address: there the implementation alone refuses it. **The shipped one does, by the token**: the session cookie alone never authorizes, a call must also carry the per-session token, which is page-embedded and unreadable to another origin. A cross-site request can make the browser send the cookie but cannot supply the token. The panel posts no form: its sign-in, registration, first-run and account pages, and the menu's two sign-outs, send their requests by script to the account door, which refuses a POST a page of another origin sent, and an operation for someone signed in needs the token there too. |
| CORS | Configurable per deployment, in `<secure>/management/config/cors.php`; the account door refuses a cross-origin POST, the panel's JSON endpoint any cross-origin request, and a command but `help`, and the door, any one an agent sent, whatever it says. Its `allowed_methods` holds, as shipped, every method a command takes, for the origins it lists alone. Turned off, it allows no origin. A refused origin gets the API's ordinary envelope, `403 cors.origin_not_allowed`, which repeats nothing of its `Origin` header. |
| What the panel shows | The panel's mode (simple or advanced) and the setup switches (`console.php`, `embed-security.php`) decide which entries the menu draws and whether two pages are offered. **None is a permission:** a page left out of the menu opens at its address for anyone who may run what it needs, a page switched off says so, and every command answers on `/management/` exactly as before. They remove reach, never access, and nothing that authorizes reads them. |
| Previews on hosts of their own | **Where the installation declares its hosts (§7), the browser keeps a project's page apart from the panel and from every other project's.** The page is of another origin: it can read neither the panel's pages nor what the panel keeps in the browser (the keys of the AI providers), nor what another project's pages hold or keep, and it can call no command with the person's session, its request being another site's (*CSRF on admin*, above). The engine holds each request to its host before anybody is asked, so no panel page and no command is ever answered at a project's origin. On a project's host the policy's `frame-ancestors` names that host and the panel's, whose editor shows its pages; `X-Frame-Options`, which can name no other origin, is not sent; and `Cross-Origin-Resource-Policy: same-origin` keeps another project's page from drawing its files with the reader's cookie. The panel's host keeps `X-Frame-Options: SAMEORIGIN`. **On one address there is no such wall:** what holds is that no project can put a script of its own in a page (the rows above), and such an installation is for people one would give one's own password. |
| Per-project serving (`/p/<projectId>/`) | A project's own files are served **only** from its `public/` subtree (beside them, four fixed names of the engine's and the editor's: §6.1) via a `realpath` canonicalisation + prefix check (a jail): any path resolving outside `…/public/` is refused, so `config/`, `data/` (api-endpoints.json), `routes.php`, `config.php`, `templates/`, `translate/` are unreachable, and encoded / backslash / absolute traversals are rejected. Hidden paths are refused as well — no segment of a served path may begin with a dot, so neither a dotfile nor anything inside a hidden directory such as `.git/` is reachable (§6.1). HTML is always live-rendered, never served as raw project files; the view runs the same render/compile sanitisation as the built site, plus the Content-Security-Policy described below — the same one a built site sends, from the same writer. Every project requires membership, asked of the session on an installation of one address and of a pass on a project's own host (§7). An agent reads by a pass of its own on either, and only a project that is both its person's and its own. A link gives that pass to whoever opens it first, once and within a minute: the engine cannot know whose program or browser that is (§7, *The pages an agent reads*). Who reads is decided before a single byte is read: conditional and range requests are answered inside the same passthrough, so `Range` and `If-None-Match` reach no file the caller could not have fetched whole. |
| A project's files in the panel (`/admin/files/<projectId>/`) | The panel draws a project's files at an address of its own, answered through the row above: the same gate, asked first and of the session alone, so that no pass opens anything here; the same jail, the same sender. These answers are on the panel's origin, so they are fewer and more closed. **The kinds are a list fixed in the code** (`QS_PANEL_FILE_KINDS`: the pictures, fonts, sounds and videos Media accepts as shipped, and stylesheets), never the installation's import policy, which may be wider; the kind judged is the found file's own. **Every answer**, a `206`, a `304` and a `416` included, carries `Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; sandbox`, `X-Content-Type-Options: nosniff` and `Cross-Origin-Resource-Policy: same-origin`: opened by itself, a file has an origin of its own and runs nothing, and no page of another origin can draw it. A sound's and a video's policy differs by two words, `media-src 'self'` and `sandbox allow-same-origin`: opened by itself, one is a document that asks its own file again, which a browser refuses to a document of another origin. It runs no script either: `allow-scripts` is given to none. Every refusal, whatever its reason, is the gate's own `404`, the same bytes and headers. |
| Error + path disclosure | A PHP fatal happens outside every `try` a program can write, so all four entry points (`/management`, `/admin/api`, `/admin`, and the per-project view at `/p/<projectId>/`) register a shared shutdown handler (`secure/src/functions/errorHygiene.php`) that discards the partial output and answers `500` — as a JSON envelope on the API surfaces, as a plain page on the panel and on the per-project view. An implementation of the user interface that cannot be used, or an answer of it that does not keep the contract, is answered the same way on every one of them (§3). The error's type, message, file and line reach the response **only** on an install that declares itself development (`environment.php`); otherwise they go to the PHP error log. The project view registers it inside `init.php`'s `/p/` block rather than in its own entry file, because that entry file cannot name `secure/` until `SECURE_FOLDER_PATH` has been resolved; registering there also puts the membership gate itself inside the handler's reach. Separately, no response publishes where the installation lives: paths in a response body are rewritten before the envelope is assembled (`secure/src/functions/publicPaths.php`): relative to the project or to the installation, the secure and the public folder written `<secure>` and `<public>` whatever a deployment named them and however it is reached, so neither the disk layout nor the folders' names are disclosed by an ordinary success either. See the note below on `display_errors`. |
| Who writes the installation | On a Linux server set up by `setup.sh` run as root, **the account PHP runs as writes in six folders of the secure folder and nowhere else**: `projects/`, `data/`, `logs/`, `cache/`, `tmp/` and `snippets/custom/`. Everything else is the code, the top folder's owner's (root, when root cloned): the engine, the settings, `<secure>/user/`, the workflows, the starter project, what QuickSite ships in the public folder, the setup scripts, `.git`. That account reads it, through its group, and cannot change it. So whoever makes PHP write a file where it should not changes nothing of the engine or its settings, nor anything root, the web server or the next update reads or runs. **It is no wall around the data:** that account still writes every project, whose pages, `config.php` and `routes.php` are PHP it runs itself, the accounts and the logs. `projects/` is the code owner's, open to that account's group with the sticky bit, so that it makes and removes its projects there and cannot move the starter, which an update writes. `./setup.sh check`, as root, asks that account itself what it can read and write, and changes nothing. What stays open is said rather than hidden: a folder above the installation that belongs to that account (a hosting panel's site folder) lets it move the whole installation aside, and where one account does everything nothing can be separated ([README](../README.md), *Linux servers: who owns the files*). |
| A data folder that is closed | A folder PHP cannot use (a copy put back as root, a tool run as root) is met before the work, not in the middle of it: `<secure>/src/functions/dataFolders.php` asks for the installation's folders once the caller is recognized and before their rights, since a `projects/` that cannot be searched would read as "you may not"; and for the project's own folder after their rights, since the answer would otherwise tell which projects exist (for its `data/` too, when the command carries the project away: a build, an export). A command that needs a closed one is refused, one that does not goes on, and PHP's error log has one line a request, with the folder and what repairs it ([COMMAND_API.md](COMMAND_API.md), *A folder the server closed*). A panel page, and a list of `/admin/api` about a project, answer their own 500 with the same words when `projects/` cannot be searched; so do, when `tmp/` is closed, the two that write there what opens a page on a project's own host (`/admin/open` and `preview-ticket`, §7), and the editor shows the words in the page's place. `data/` closed, nobody can be recognized: every request gets the crash answer, which says nothing of the server, and the shipped user interface says the file and the repair in the log. On Windows the log says it and nothing is refused beforehand. The account door asks for `projects/` when a project a person selects or stars is not among theirs. A file closed on its own is said where it is met: a file of the project's keys that cannot be read is never taken for one that holds none (the lists say `keys_unreadable`, and what needs a key is refused), a personal snippet's library that cannot be searched refuses what looks in it, and a visitor's sign-in that could be kept nowhere ends on the site's own error page before they leave for the provider. Pages of the project's site at `/p/` go on, and the log names the folder: a pass that could not be written, or taken away at a sign-out, is said there too |
| What root loads and runs | **The account PHP runs as writes no file the web server loads as root:** on nginx the routes are generated and installed by the operator's `setup.sh`, in a file only root writes, outside the installation (refused inside it, or wherever another account could replace it), or printed to paste; no request writes them, and nothing in the engine reloads a server. **And `setup.sh`, run as root, never acts on what that account controls:** `.quicksite.conf` is read as settings, each value held to its shape, never run, and the account it names is not taken from a file that account could have written; nothing is given before the folders that file names are known to hold QuickSite, and to be the only ones; ownership is changed from the top folder down, each folder closed before what it holds is named, through no link, and each file taken back is put back as a copy of itself, so that neither a second name nor a process keeps hold of the code's; every file the script writes, and every shipped example it copies, is reached as the code's owner, and only where no folder on the way to it is a link or can be written by anybody else; the routes generator, the engine's PHP, runs as the web account, cut off from root's terminal, and what it prints is installed only when every line is a comment, a blank or one of the routes' own directive lines for the URL space and the body size the script passed. **Nor do the operator's tools:** the three that tidy a store refuse root, and the two for the site templates, which run a project's PHP, refuse a project of another account's. The panel's routes page checks the routes from the browser and writes nothing ([ADMIN_PANEL.md §9.14](ADMIN_PANEL.md)). |

### 8.1 Content-Security-Policy — one policy, every surface that serves a page

`secure/src/functions/contentSecurityPolicy.php` composes it; `/p/<projectId>/`
and a built site both call it, and a build carries the file. One writer, so the
artifact a visitor actually reaches is protected exactly as the preview is.

The line is drawn by what a resource can **do**, not by where it comes from.

| Directive | Value | Why |
|---|---|---|
| `default-src` | `'self'` | the floor for anything not named |
| `script-src` | `'self' 'unsafe-inline'` | `script` is a blocked tag, so a project ships no JavaScript of its own; the inline allowance is for the engine's own output (theme toggle, state-store hydration, compiled page-event handlers) |
| `style-src` | `'self' 'unsafe-inline'` | an external stylesheet can exfiltrate through selectors |
| `img-src` / `font-src` / `media-src` | `'self' data: https: http:` | passive, and `UrlPolicy` permits http/https in URL attributes — an author referencing an external image is doing something the engine supports |
| `frame-src` | `'self' https: http:` | external embeds are a shipped feature; `IframeSandbox` exists to give them per-domain sandbox rules, none of which ever covers a host of the installation's own, each one it declares included (§7) |
| `connect-src` | `'self'` + registered API origins | **derived** — see below |
| `object-src` | `'none'` | free: `object`, `embed` and `applet` are blocked tags |
| `base-uri` | `'self'` | an injected `<base>` silently re-points every relative URL |
| `frame-ancestors` | `'self'`, and the panel's origin beside it on a project's own host (§7) | agrees with the `X-Frame-Options: SAMEORIGIN` both surfaces already send; a project's own host sends none, as it could not name the panel, and this directive says it alone |

`form-action` is deliberately **not** set: a form posting to an external endpoint
is something an author can legitimately build, and the directive does not fall
back to `default-src`, so omitting it leaves current behaviour unchanged rather
than tightening it silently.

**`connect-src` is derived from the project's API registry** — `'self'` plus the
origin of every registered API with at least one client-callable endpoint, and
nothing else. Registering an API is what declares that the site talks to it; a
server-only API, whose endpoints never reach the browser, never widens the
policy, because the same `qs_api_effective_callable_from()` filters both the
allowlist and the compiled client config. Only the origin is emitted, and a base
URL that does not parse to an http(s) origin is skipped rather than guessed at.

⚠ **A policy that blocks a shipped feature is a bug, not a hardening.** Both of
the permissive rows above are there because the tighter value was measured, in a
browser, to block content the engine renders.

**Deployment requirement — `display_errors` must be off in production.** The fatal handler
above can only replace a response that has not started going out. On a full admin page the
layout is flushed early, so by the time a late fatal happens the status and headers are already
on the wire and no handler can take them back; the visitor gets a truncated page under a `200`.
What stops PHP printing the failing file's absolute path into that page is `display_errors`
being off — which the engine sets for itself on every request, as part of registering the
handler, whenever the install is not declared development.

Two cases fall outside that, and both are the deployment's to close:

- **A fatal raised before the engine has started.** The handler registers within the first few
  lines of each entry point, but a failure in the bootstrap that precedes it — a corrupt
  `init.php`, a broken PHP extension — runs on whatever `php.ini` says. Set `display_errors =
  Off` (and `log_errors = On`) in the php.ini your production install actually loads, so the
  window is closed before PHP hands control to any application code.
- **An install left declared as development.** With `environment.php` saying `development`, a
  page keeps PHP's error output as `php.ini` sets it, on top of the outbound-fetch rules being
  relaxed, letting an API's key go over plain `http` and telling anybody why a page cannot call its
  API (§9.4). That is a local-authoring setting; a reachable deployment must run as `production`,
  which is also what it does when the file is absent.

An answer in JSON carries no PHP output on any install: `/management` and `/admin/api` turn
`display_errors` off for themselves in development too, because a warning printed in front of
the answer leaves its reader with none. The warning is in PHP's error log.

---

## 9. Interactions (v2)

Behaviour is declared **inline in the JSON structure** rather than injected as raw JavaScript:

```json
{
  "tag": "button",
  "params": {
    "class": "close-btn",
    "onclick": "{{call:hide:#contact-modal}}"
  }
}
```

The renderer turns `{{call:fn:arg1,arg2}}` into a namespaced call to a registered function. Only registered functions can be called; arbitrary inline JS is rejected. The keyword `event` passes through unquoted so handlers like `oninput="QS.filter(event, '.card')"` work.

A single argument can contain literal commas by escaping them with `\,`. For example, `{{call:filter:event,.cmd-card,.cmd-name\, .cmd-description,hidden}}` passes `.cmd-name, .cmd-description` as a single `matchAttr` value (a comma-separated child-selector list, see `QS.filter`), not two separate args. Both the JSON-side parser (`interactionHelpers.parseCallSyntax`) and the shared transform (`CallTransformer::transform`) honour the escape and unescape it before quoting.

**Reserved class names.** `qs.js` self-injects `<style id="qs-hidden-style">.hidden{display:none!important}</style>` into the document head at script-load time so projects without a `.hidden` rule still get a working hide. This makes `.hidden` a **reserved QuickSite class**: do not redefine it in your CSS — the `!important` will win regardless and the override won't apply. To get animated/custom hide behaviour, define your own class (e.g. `.fade-out`) and pass it as the `hideClass` arg to `QS.show`/`QS.hide`/`QS.toggleHide`/`QS.filter` instead.

The core registry exposes 27 built-ins, grouped by what they act on: element visibility and classes, form fields and validation, navigation, fetching and rendering data, user feedback, browser storage and the auth-token verbs, and the state-store verbs of §9.3. The catalogue with every verb, its arguments and the picker UI each argument gets is in [ADMIN_PANEL.md §9.9](ADMIN_PANEL.md), and `listJsFunctions` returns the same data at runtime.

Use the live `listJsFunctions` command for the authoritative list. The catalog itself is declared **once** in `secure/src/functions/qsVerbCatalog.php` (the single source of truth) and is read by the `listJsFunctions` command (picker payload), `JsonToHtmlRenderer` (runtime `{{call:fn:...}}` allowlist), `JsonToPhpCompiler` (build-time allowlist) and the check of an interaction command's arguments. Add a new QS.* verb by writing it in `secure/src/runtime/qs.js`, then its entry in that catalog file — the picker, the renderer, and the compiler all pick the entry up automatically. One that the rest of a chain must wait for, or that must stop the event, goes in a list of `CallTransformer` too (§9.0.1). An unknown verb wired anyway is dropped with a `console.warn('[QS] unknown verb …')` in the rendered page. (The renderer allowlist also accepts `applyAuthState` for hand-authored manual re-scans; it is intentionally not surfaced in the picker.)

Beyond the `{{call:…}}` verbs, the auth-flows runtime adds **declarative bindings** read by `qs.js` on load + on `qs:auth:*` events — `data-auth-show` (with four modes: `in` / `out` for token presence, `connecting` / `failed` for the Tier 3 magic-link exchange lifecycle) / `data-auth-source` and the generic `data-storage-show` / `data-storage-value` (any storage key) and `data-consent-show="granted|denied:<category>"` (visibility gated on cookie-consent state) and `data-consent-action` (the consent controls: every action inside the banner and the popup, only `customize` — which reopens the preferences — anywhere else) — plus the `QS.isAuthed(source)` query. Of the Tier 3 magic-link verbs (`exchangeMagicLink`, `requestMagicLink`, `logoutServer`), `exchangeMagicLink` alone dispatches `qs:auth:exchange-started` / `qs:auth:exchange-failed`, which drive the connecting/failed modes. All documented in `ADMIN_PANEL.md §9.5`.

**An API's `auth` block travels into the client config, so it may hold no secret.** `auth.type` is one of `none` / `bearer` / `basic` / `cookie` / `apiKey`; `apiKey` is the shape whose credential belongs server-side, in a file of the project's own (*An API's key*, §9.4), and endpoints deriving it are filtered out of `qs-api-config.js` entirely (see *callableFrom*, §9.4). `cookie` accepts one optional extra: `csrf: {from: "cookie:NAME", to: "header:NAME"}`, which makes `QS.fetch` echo the named cookie into the named request header — the double-submit token most session-cookie APIs require. A cookie name and a header name are not secrets; the token itself is read from the browser at call time and never stored in the config. This is the **author's API's** auth, never QuickSite's own session. Details in `ADMIN_PANEL.md §9.5`. The block keeps the keys a runtime reads and no other (`QS_API_AUTH_KEYS` in `apiRegistry.php`), where it is saved and again where it is written into `qs-api-config.js`, so a key an author adds beside them is never published; and the CSRF cookie's name never starts with `qs_` or `qsp_`, in any letter case: those are QuickSite's own cookies.

A project clone or import updates the copied Cookies page's generated key cells to use its own browser-storage names. The recorded fingerprint still compares the settings of the last generation.

**Browser storage is namespaced per project.** Storage is scoped by origin and a path is not part of an origin, so on an installation of one address every project served at `/p/<projectId>/` shares a single `localStorage`; where each project has a host of its own (§7), each has a store of its own. On either, `qs.js` writes and reads each key as `qsp_<projectId>_<key>` — the storage verbs, the `data-storage-*` / `data-auth-source` bindings and a state store's `localStorage:` / `sessionStorage:` init source all resolve through the same helper, so they always address the same slot. Everything an author writes names the bare key; the prefix exists only inside `qs.js`. The project id arrives from the server as `window.QS_PROJECT`, emitted before `qs.js` by `PageManagement::render()` (live) and `Page::render()` (built): at `/p/<projectId>/` the id is a URL segment, but a deployed build is served from its own root and the path carries no id at all, so deriving it client-side would give development and production different prefixes. The prefix is never stripped at build time — the two must agree on key names. Because every key goes through that helper, a project page cannot address panel state whatever a key is called: `qs_x` on a page is `qsp_<projectId>_qs_x` in the browser.

**`QS.redirect` enforces a scheme allowlist** (`http`, `https`, `mailto`, `tel` — the same set as the server-side `UrlPolicy` that guards URL *attributes*), refusing anything else with a `console.warn`. Assigning a `javascript:` URL to `location.href` executes in the page's own origin, and the surface-B CSP cannot prevent it because engine pages require `script-src 'unsafe-inline'` for their own handlers. Three callers reach the sink with values the page did not choose: the `redirect` verb, the magic-link verbs' `returnTo` argument, and the `?return=` query parameter they fall back to. That `?return=` value is followed only when it is a path on this site, and it is composed as a site address is: the base the page is served under and, on a multilingual site, the page's language. A binding's URL attribute is held to the same allowlist by the same check (§8, the *XSS in JSON content* row). In an attribute the server composes a written address in (`href`, `src`, `srcset`, `poster`, `action`, `formaction`, `cite`, `data`), a bound value starting with one `/` (in a `srcset`, each file) is then composed as a written one is: the base the page is served under and, on a multilingual site, the page's language, from what `window.QS_ROUTE` hands `qs.js`. Anything else a binding writes there (`https://…`, `//…`, `#…`, a relative path) is written as it comes, as a call target is (below).

**A call target on this site is composed by the server, as a link to it is.** In the arguments the verb catalogue marks `siteUrl` — `redirect`'s URL, both magic-link `returnTo`s, and a direct-URL `fetch`'s URL — a value starting with one `/` names this site: a page gets the base and, on a multilingual site, the page's language (the same function as an `href`), a fetch's URL the base alone. The live render composes it as it renders; a build writes a call that composes it each time the page is served, against the base the site is deployed under. Anything else (`https://…`, `//…`, `#…`, a relative path) is written as authored. The `?return=` fallback, which the server never sees, is followed only when it is a path on this site, and `qs.js` composes it against `QS.basePath`; code an author writes by hand composes its own targets the same way.

`QS.filter` accepts a polymorphic `matchAttr` (3rd arg): omit it (or pass `textContent`) to match the element's text; pass a `data-*` name to match an attribute; pass a CSS selector starting with `.`, `#`, `>` or space to match the concatenated `textContent` of one or more **descendant** elements (e.g. `.cmd-name, .cmd-description` for "search across both"). The descendant-text and textContent modes also highlight matches in place via an XSS-safe DOM walk (skipped above a 500-node budget).

Custom logic is expressed by composing the core functions or, for richer client behaviour, registered API endpoints (see `addApi` / `testApiEndpoint`).

#### 9.0.1 Chain execution & ordering

Calls in a handler attribute (`{{call:a}};{{call:b}};…`) are compiled by `CallTransformer::transform` (shared by the renderer and the compiler) with three rules:

1. **Sync prelude** — verbs in `CHAIN_SYNC_PRELUDE` (`prevent`, `validate`) emit first as plain `QS.foo(...)` statements. They run inside the event tick and can still call `event.preventDefault()` or `throw` to abort the rest.
2. **Async wrap** — if the remaining body contains at least one verb from `CHAIN_AWAITABLE` (`fetch`, plus the Tier 3 magic-link verbs `exchangeMagicLink` / `requestMagicLink` / `logoutServer`), the body is wrapped in `(async()=>{await A;await B;…})().catch(e=>console.warn('[QS] chain aborted:',e))`. Every call gets `await`'d, so "fetch then hide" — or "exchangeMagicLink then saveToken then redirect" — actually waits for the response. One awaitable verb is enough: a handler holding only `{{call:fetch:…}}` is wrapped too, which is why a failing lone fetch surfaces as `[QS] chain aborted` in the console rather than an unhandled rejection.
3. **No wrap without an awaitable verb** — a chain of purely synchronous verbs stays as-is and doesn't pay the microtask cost.

Side channel: `QS.fetch` also dispatches `qs:fetch:loaded` / `qs:fetch:error` DOM events (with `detail.{ref, data}` or `detail.{ref, error}`) and caches the latest result per ref in `QS._fetchCache`. Use this when an action must react to a fetch fired from another handler of the same page, with `QS.after(eventSuffix, handler)`, which waits for the next event, or `QS.onceCached(eventSuffix, handler)`, which first replays the answers kept since this page loaded (both in `qs.js`). The chain rules above stay the default UX; events are the escape hatch.

`event.preventDefault()` caveat: after the chain enters its async IIFE, calling preventDefault is a no-op (the default action has already fired). `prevent` and `validate` are in the sync prelude precisely for this reason. Any future verb that needs preventDefault must be added to `CHAIN_SYNC_PRELUDE`.

**A form's submit keeps the page when its chain sends something.** On an `onsubmit` handler the renderers write `QS.prevent(event)` first when the chain holds a verb the catalogue marks `sends` (one that makes a request: `fetch`, `fetchState`, `onScrollFetchState`, `refresh`, `requestMagicLink`, `exchangeMagicLink`, `logoutServer`), or when the element is a `<form>` with no `action` of its own. Otherwise the form's own submit would leave the page while the request is out, on a `GET` with every field in the address, and the answer would be lost. `CallTransformer::submitKeepsPage()` decides it once, for the live render and a build alike, from what the node authored; on an element other than a form only the first reason is read. A form with its own `action` whose chain only acts on the page (a `toast`) goes on posting there once the chain has run. `validate` stops a submit only when the form is invalid, or when it cannot be checked (no form found): a valid form goes on. `prevent` is the verb for a link: `{{call:prevent:event}}` keeps it from leaving, and the rest of its chain runs on the page. A `GET` or `HEAD` fetch puts a form's fields in its address, so one whose `body=` source holds a password field is not sent at all, and the console says why. The form tool and `addComplexElement` refuse to make such a form: a password field in a form whose `method` is `GET` or sent by a `GET` submit, and one placed in a form whose own `method` is `GET`.

#### 9.0.2 Translation resolution when serving a page

The live renderer and the built page resolve translation keys on the server when each page is served, so the HTML carries the per-language string.

`CallTransformer::transformSegments()` identifies translatable arguments and `resolveSegments()` resolves them for live rendering:

1. **Keyword-arg path** — a `TRANSLATABLE_KEYWORD_ARGS` const lists per-verb kwarg names; its only consumer is `fetch`'s `toastSuccessKey` / `toastErrorKey`. Pattern: `{{call:fetch:@api/ep,toastSuccessKey=form.contact.success}}` → resolved kwarg value substituted in the rendered call.

2. **Positional-arg path** (catalog-driven) — reads `qsVerbCatalog()` and collects positional indices flagged `inputType: 'translationKey'` per verb (cached per verb on first lookup). For each such arg in the chain, `Translator::translate(value)` is called; if the result is the missing marker (`{translation missing: <key>}`), the value passes through unchanged (the `allowFreeText` fallback path for raw Custom Text inputs).

Today's positional users: `toast.message` (with `allowFreeText: true`). Future verbs declaring `inputType: 'translationKey'` on a positional arg are picked up automatically — no renderer code change required.

The build path (`JsonToPhpCompiler`) walks the chain with the same `CallTransformer` (`transformSegments()`), so render and compile stay in lockstep. Multi-language sites work natively: source JSON is identical across languages; each per-request render produces a per-language compiled chain, and a multilingual build writes each translatable argument as a lookup the built page makes when it is served, through `qs_translated_call_argument()`, the function the live render calls.

See [ADMIN_PANEL.md §9.9](ADMIN_PANEL.md) for the authoring UX (translationKey picker + Custom Text sentinel in §9.9.7) and the full inputType taxonomy (§9.9.4).

### 9.1 External API registry (`QS.fetch`)

`QS.fetch('@<apiId>/<endpointId>', 'name=value', …)` resolves the
target against `window.QS_API_ENDPOINTS`, a registry compiled
server-side from per-project `data/api-endpoints.json`.

| Concern | Where |
|---|---|
| Storage (per project) | `secure/projects/<projectId>/data/api-endpoints.json` |
| Server class | `secure/src/classes/ApiEndpointManager.php` |
| Public bundle | `secure/projects/<projectId>/public/scripts/qs-api-config.js` (auto-regenerated on every `addApi` / `editApi` / `deleteApi`) |
| Runtime | `secure/src/runtime/qs.js` → `QS.fetch` |
| Admin UI | `/admin/apis` — see [ADMIN_PANEL.md §9.1](ADMIN_PANEL.md). |

**Path templating**: endpoint `path` may contain `:placeholder`
segments. At runtime, `QS.fetch` substitutes each `:name` with
`opts.name` (URL-encoded). A missing **required** placeholder makes
the call reject, and the browser console names it; a visitor sees
nothing. An omitted **optional** one is dropped from the path rather
than sent literally. Remaining (non-reserved) opts become
query-string parameters.

**Path templating example**:
```
endpoint.path: /users/:id/posts/:postId
call:          QS.fetch('@my/get-post', 'id=42', 'postId=7', 'expand=author')
result URL:    GET <baseUrl>/users/42/posts/7?expand=author
```

**Import** accepts the native shape the page exports, an OpenAPI 3.x document, and a legacy file-manager format, detecting which by its top-level keys and converting before anything is stored — see [ADMIN_PANEL.md §9.1](ADMIN_PANEL.md) for the per-format field mapping and what each conversion drops.

### 9.2 Enum sync (`qs-enums.js`)

A small runtime registry keeps client-side `componentList` bindings
type-aware without re-fetching component templates. The picker UX is
documented in [ADMIN_PANEL.md §9.2](ADMIN_PANEL.md#92-component-list-binding);
this section covers the back-end synchronisation.

**The invariant**

```
qs-enums.js contents  =  the enums a binding references  ∩  the enums a component defines
```

- Components' `__enums__` blocks (in `<projectId>/templates/model/json/components/*.json`) are the source of truth. Each entry: `{ source, map: {key: '__RAW__TEXT' | 'a.translation.key' | 'value'} }`: a raw text, a translation key, or a value written as it is (an attribute's, a class).
- Each project's own `public/scripts/qs-enums.js` is its runtime registry. Contains **exactly** the enums that at least one binding references and a component defines — no more, no less. Loaded by every page (when present) as `window.QS_ENUMS`.
- Bindings reference enums by fully-qualified name: `<componentFilename>.<shortKey>` (e.g. `component-command-card.method_text`). Resolved at runtime via `QS.enum(name, value, fallback)`.

**The helper**

`secure/src/classes/EnumSyncHelper.php` has one method to call:

```php
EnumSyncHelper::sync($projectPath = null, $publicScriptsPath = null)
```

Algorithm (per call):
1. Scan all endpoints' `responseBindings.fieldMap.*.enum` → set of referenced fully-qualified names.
2. Scan every `<projectId>/templates/model/json/components/*.json` for `__enums__` → map of available names.
3. Validate: every referenced name has a definition. Missing references become **warnings**, not errors — the runtime gracefully degrades via `QS.enum`'s fallback (`fallback ?? value`).
4. Build output: only entries that are BOTH available AND referenced. Sort keys for stable diffs.
5. Strip the `__RAW__` marker from values (a renderer-only prefix; the runtime reads plain strings).
6. Write the project's `public/scripts/qs-enums.js` with:
   ```js
   window.QS_ENUMS = { "component-command-card.method_text": { post: "POST", get: "GET", ... }, ... };
   ```

Forgiving by design: a bad binding doesn't block the save. The
helper returns `{ ok, written, count, warnings, unreferenced, targetPath }` so
the calling command can surface warnings in the API response.

**Hooks**

| Caller | When | Effect |
|---|---|---|
| `editApi` | after `writeCompiledJs` | Resyncs on every endpoint add/edit/delete. Response includes `enumSync` block. |
| serving `/p/<projectId>/` | when an artifact is missing or stale | Rebuilds that project's registry from its own components + bindings before the page renders. |
| `importProject` | once the project is rebuilt | Writes the imported project's `qs-enums.js`, with its other two scripts. |
| `build` | after `writeCompiledJs` to the build folder | Writes `qs-enums.js` into the build's `scripts/` so deployed sites have the registry. |

Nothing resyncs when a component's `__enums__` block itself
changes, so a change there takes effect on the next binding edit
or the next serve.

**Naming convention**

`<componentFilename>.<shortKey>` is the rule, enforced by the helper
(it prefixes on write). Filenames are unique within a project, so
two components can't collide on the same qualified name even if they
declare `__enums__` keys with the same short string.

Components keep declaring `__enums__` with **short** keys:

```json
"__enums__": {
  "method_text":  { "source": "method", "map": { ... } },
  "method_class": { "source": "method", "map": { ... } }
}
```

The runtime `QS.enum` lookup uses the **long** (qualified) name —
bindings store the qualified form; the helper provides the prefix.

### 9.3 State stores (`QS.setState` / `QS.fetchState`)

Interactions are otherwise stateless — a fetch fires, a response renders, nothing
is remembered. A **state store** gives them memory: a named, **page-scoped** client
view-model bound to **one** endpoint, whose fields seed from somewhere, mutate on
triggers, and update from responses. It underpins pagination, search, filters and
infinite scroll, and is the client's counterpart of the server-side data resolver
(§9.4), which can read the same endpoint but is declared in a shape of its own.

| Concern | Where |
|---|---|
| Storage (per project, keyed by route then store id) | `secure/projects/<projectId>/data/state-stores.json` |
| Server class | `secure/src/classes/StateStoreManager.php` |
| Read / write commands | `getStateStores` (read) / `setStateStores` (write) |
| Runtime | `secure/src/runtime/qs.js` → `QS._stores`, `QS.setState`, `QS.getState`, `QS.fetchState` |
| Page emit — live | `secure/src/classes/PageManagement.php` → `window.QS_STATE_STORES` |
| Page emit — built | `secure/src/classes/JsonToPhpCompiler.php` → `Page.php` (baked inline at build) |
| Admin UI | `/admin` visual editor → JS mode → "State stores" — see [ADMIN_PANEL.md §9.6](ADMIN_PANEL.md). |

Definition shape:

```json
{
  "home": {
    "commandsList": {
      "endpoint": "@help-api/list",
      "fetchOnLoad": true,
      "fields": {
        "page":  { "dir": "request",  "init": "query:page", "default": 1 },
        "total": { "dir": "response", "from": "meta.total" },
        "items": { "dir": "response", "from": "data", "append": false }
      }
    }
  }
}
```

Each **field** declares a **direction** vs the endpoint — `request` (sent only),
`response` (set from the response only), or `both` (sent from its current value,
then updated from the response). Sent fields (`request` / `both`) carry an **init**
(a literal, or a `query:`, `param:`, `localStorage:` or `sessionStorage:` source) and a
**default** fallback for when that source is missing. Received fields (`response` /
`both`) carry a **from** response dot-path plus an optional **append** flag so a
list field grows (infinite scroll) instead of replacing. The field name *is* the
request parameter key. `both` is the canonical pagination cursor (`init` 0, `from`
the response's next-cursor field).

Verbs:
- `QS.setState(storeId, field, value)` — set a field to a literal, or to the live
  value of a `#id` / `.class` selector (e.g. a search box); re-renders the store.
  Also clears the store's exhausted flag (see below) — a fresh search re-arms
  scroll triggers.
- `QS.fetchState(storeId)` — build the request from the store's `request` / `both`
  fields, call the bound endpoint (reusing `QS.fetch`, so auth / refresh-on-401 /
  path templating all apply), apply the response into the `response` / `both` fields
  (appending where flagged), then re-render. Skipped while a previous call for
  the same store is in flight (`_inFlight` guard) — overlapping triggers are a
  no-op until the first settles. After settle, marks the store **exhausted**
  if any of: the call failed · explicit `hasMore:false` in the response · any
  append-mode field returned 0 items, or something that is no list · a `both`
  cursor came back unchanged. Compose them for real
  flows, e.g. `{{call:setState:results,q,#searchBox}};{{call:fetchState:results}}`.
- `QS.onScrollFetchState(storeId, triggerPx=200, debounceMs=100)` — register
  (once per store) a debounced window-scroll listener that fires `fetchState`
  only when the viewport is within `triggerPx` of the page bottom — and STOPS
  once the store is exhausted. Used as a page-event `onload` action for
  infinite scroll: `{{call:onScrollFetchState:list,200,100}}`. Raw
  `onscroll → fetchState` thrashes the API (one call per scroll tick); this
  verb is the safe equivalent. Also fires once 200ms after register to handle
  the "list shorter than viewport, can't scroll" case.

**The store drives the DOM through `data-state-*` attributes**, re-applied on init and on every `setState` / `fetchState`. An element's text can mirror a scalar field, a container can render one item per array entry, an element can be shown or hidden on a field's truthiness (or its falsiness, which is what a resolver's `onMiss: 'render-empty'` page uses), and a `<nav>` can render itself as a numbered-page navigator that writes the page field back and re-fetches. The bindings are hand-authorable; the complex-element wizards emit them but nothing depends on having used one. Each attribute, its value shape and its companions are catalogued in [ADMIN_PANEL.md §10](ADMIN_PANEL.md) — generated from the same `qsDataAttributeCatalog.php` that `listDataBindings` returns and the in-editor autocomplete reads, so there is one list rather than three.

**The store owns rendering.** `fetchState` passes a `noBindings` opt to `QS.fetch`
so the endpoint's own `responseBindings` are skipped on store fetches — otherwise an
append would flicker (bindings replace, then the store appends). Drive a store's
list via `data-state-list`, not via that endpoint's `responseBindings`.

### 9.4 Server-side data resolvers

The server-rendering layer. Where state stores (§9.3) give interactions memory
on the **client** post-load, a **resolver** declares "before this page renders,
fetch from API X and expose its response as template variables." The initial HTML
goes out with API data already baked in — SEO + AEO + first-paint win that state
stores alone couldn't deliver (crawlers see empty content until JS runs; AI
crawlers are even more conservative about running JS).

| Concern | Where |
|---|---|
| Storage (per project) | `secure/projects/<projectId>/data/route-resolvers.json` |
| Server-side execution | `secure/src/classes/DataResolver.php` → `resolveMany()` (handles single- and multi-resolver routes uniformly) |
| Server-side fetch | `secure/src/functions/serverFetch.php` → `serverFetchMulti()` (parallel via `curl_multi_*`). Endpoint lookup goes through `secure/src/functions/apiRegistry.php`, the read half of the API registry. |
| Outbound SSRF guard | `secure/src/classes/OutboundUrlPolicy.php` — every server-side fetch is restricted to `http`/`https`, and in `production` the target is refused if it resolves to a loopback, private, or cloud-metadata address; the validated IP is pinned so DNS cannot rebind between check and connect. `development` (see `secure/management/config/environment.php`) lifts the internal-address block so a local/LAN API can be reached while building. Resolver fetches do **not** follow HTTP redirects. |
| An API's key | `secure/src/functions/apiKeys.php` → `qs_api_key_for()`: the project's own key for the API, and only when the finished address of the call is on the one server it was saved for (below, *An API's key*). |
| What a `cookie` API forwards | `qs_api_forwarded_cookies()` (`secure/src/functions/apiRegistry.php`), called from `serverFetch.php`: only when the finished address is on the API's own server, never the engine's own cookies, nothing over plain `http` from a page served over `https`, and on `/p/<projectId>/` only to the host of the page being served. `ADMIN_PANEL.md` §9.5. |
| Storage + validation helpers | `secure/src/functions/resolverHelpers.php` (authoring) — the READ half a served page needs is `secure/src/functions/resolverRegistry.php`, which a build carries instead |
| File-based cache + observability | `secure/src/functions/resolverCache.php` + `X-QS-Resolver-Cache` header. A folder a project: `<secure>/cache/resolver/<projectId>/` (below, *What a project keeps*). |
| Commands | `setRouteResolver` (set / clear / patch / append / remove), `cleanResolverCache` |
| Lifecycle | `secure/src/functions/resolverRuntime.php` → `qs_resolve_route_data()`. AFTER the auth gate and the route match, BEFORE the page renders — fires once per request. Called by the `/p/<projectId>/` renderer AND by a built site's front controller, so both surfaces run one implementation. |
| Hydration handoff | `secure/src/functions/runtimeHandoff.php` → `window.QS_RESOLVED` (store-keyed, for state-store skip-fetch) + `window.QS_RESOLVED_BY_INDEX` (resolver-index-keyed mirror of PHP `$r0` / `$r1`). One writer for every surface — see §9.5. |
| Admin UI | `/admin/sitemap` context menu — list view + per-config modal — see [ADMIN_PANEL.md §9.7](ADMIN_PANEL.md). |

Resolver responses preserve whole numbers outside PHP's integer range as text.

The reserved `installation:help` source reads the anonymous public command response in process. The live project
view uses the current installation. A local build uses the installation recorded at build time when its canonical
filesystem location is under that installation's root. The URL and folder space can vary independently of the root.
Outside that root, the explicit `buildEndpoint` selects an anonymous server-callable HTTPS GET through the normal
registry and outbound checks. The local and remote responses use separate cache identities. The management
command stays with the installation while the build carries its runtime. The record of that installation, its canonical
root and its secure folder's name, is a file of its own beside the build's two folders, `qs-installation.php`: it stays
on the server, never in the document root, and the archive `downloadBuild` streams leaves it out, so what leaves names
nothing of the installation's layout. A build downloaded and put back by hand carries no record: it reads `help` by its
registry binding, or shows that it cannot, until it is built again where it runs. The error log names that cause, one
line a visit.

Sidecar shape supports both **scalar** (single config object) and **array** (list
of configs, multi-resolver). The on-disk shape is the only thing that differs — both
flow through the same `getResolversForRoute()` accessor which returns a normalised
array. Single resolvers stay scalar on disk for backward compat.

Multi-resolver semantics:
- **Parallel execution** via `curl_multi_*`. The requests wait side by side, as long
  as the slowest; looking up each host's name and reading each answer come on top,
  one after the other.
- **A kept answer is the endpoint's and its inputs'**, route-agnostic. Two routes — or two
  resolvers on one route — of one project that hit the same endpoint with the same
  inputs share the cached entry.
- **Exposed vars merge into a flat namespace** (`{{resolved:NAME}}`). Collisions
  across resolvers are **rejected at save time** by
  `resolverHelpers.php::validateResolverConfigs`. Give each exposed value a
  unique name. The **namespaced address** uses the same name (`{{resolved:r0.NAME}}`
  or `$r0['NAME']` in templates and `window.QS_RESOLVED_BY_INDEX.r0.NAME` in JS).
- **Per-resolver `onMiss`** applies independently. `render-empty` on a failed
  resolver exposes its vars as null and the page continues rendering. Any
  failure WITHOUT `onMiss='render-empty'` short-circuits the whole page, and the
  **first** unrecovered one decides its answer: the 404 page when the source
  answered a 4xx, the 500 page otherwise. On a page with a repeat, a call that a
  wrong setting prevents is the 500 page whatever its `onMiss`, and comes before
  any other failure. Two cases of a source that is down
  do not: a good copy is kept, or the page has a repeat (*Page repeats*).

**An API's key.** A project keeps the keys its APIs ask for in its `data/api-keys.json`,
by API, each with the one server it is for:

```json
{
  "catalogue": {
    "preview": { "origin": "https://api.example.com", "key": "…" },
    "build":   { "origin": "https://api.example.com", "key": "…" }
  }
}
```

| Field | Holds |
|---|---|
| `preview` | what the project's pages send on this installation |
| `build` | what a build carries to the deployed site, whose own file has this set alone (§11.2) |
| `origin` | the scheme, the name and the port of the API's address on the day the key was saved |
| `key` | the key as it was typed: at most 4,096 printable ASCII characters |

- **It goes to that origin alone.** At every call `qs_api_key_for()` reads the origin of
  the finished address, once the path and the values are in it. Another one gets no key,
  and the call is not made: an address changed by `editApi`, a restored backup, an import,
  a registry written by hand or a path that carries on the host's name cannot send a key
  elsewhere. A redirect is not followed.
- **An origin is read strictly** (`qs_url_origin()`). An address two readers could read in
  two ways has none, and gets no key: one with a name before the host, a backslash, a
  space, a letter outside ASCII or a dot at the name's end.
- **It goes over `https` alone**, but where the installation or the built site runs in
  development.
- **Nobody reads it back.** `setApiKey` is the one command that saves a key. No answer,
  page or log holds one; an export and a build hold the build ones, only when asked
  (§11.2). Where the API's answer repeats the key it was sent, the answer is kept and
  shown with `***` in its place, from eight characters, be it written as it is or as JSON,
  HTML or an address spells it. An endpoint called with a key may not set the header
  `Range`: a part of an answer can hold a part of the key.
- **A test follows the same rules.** `testApiEndpoint` sends the preview key by the same
  function, and masks the same way. A key typed for one test (`authToken`) goes to the
  server its sender names in `origin` (the admin panel sends the one it shows), else to
  that of the API's address. It goes to no other, and over `https` alone, as above.

**What a project keeps.** An answer is kept under a hash of all it depends on: the
project, the endpoint by its whole name, the API's address, the endpoint's path, method,
parameters and headers, its authentication, and the values sent; an API's key is no part
of it. So a registry that changes, by any way, asks its new server at once, and a clear,
whatever it is asked, reaches the answers of its own project alone. The entry says whether
it came from inside the server's network. **In production an internal address is refused,
whatever is kept of it**, and the order of a call holds to that without asking the name
service at each visit:

1. what needs no look-up is judged first: the method, the scheme, the shape of the
   address, a host written as an address or a number, the key and the headers;
2. an answer that came from a public address and is still good is shown: its address was
   judged when it came, and nothing is sent;
3. otherwise the host's name is looked up and judged, then the source is asked, or, when
   the name leads nowhere, its last good copy shown and the next look-up put off a minute.

An answer that came from inside the network, on a development installation, is not shown in
production. An API whose name moves from a public server to one inside the network goes on
showing its last public answer until that answer's time is over, then is refused, in
production. A project keeps 2,000 answers at most (`max_kept_answers` in `quota.php`; a
built site has the default): at the limit the ones whose time is over make room, the one
over for the longest first, and with none over a new answer is shown and not kept.

**A wrong setting.** A call refused before anything is sent (an endpoint that is not
registered or is kept for the browser, a method other than `GET`, `POST`, `PUT`, `PATCH`
and `DELETE`, a key that is not saved or is for another server, a refused address or
header) is marked `misconfigured` where it is refused. A visitor gets the project's own
500 page, or a plain sentence when it has none, and reads nothing of why. That page is
drawn from its own structure, whatever page was asked, a repeat in it or not, and so it is
when a source is down and nothing can stand in for its answer. The reason goes to the
error log, once for each such call, when `render-empty` lets the page be drawn too. It is
told in the place of the page to somebody who may read the project's APIs, in the visual
editor's live-data mode, and to anybody on a development installation or a built site run
in development.

A state store and a resolver can name the same endpoint, and both write where a value
comes from the same way (`param:`, `query:`, a literal), but neither declaration can be
pasted for the other: what a store says in `fields`, each with its direction, a
resolver says in `inputs` (what the call sends) and `expose` (what the page gets), with
the optional `cacheTTL`, `onMiss` and `delivery`. A resolver's `session:` source is
accepted and always reads as nothing, because a resolver is given no session.

**Delivery** controls the browser handoff of a data resolver's exposed values.
Only omission and `browser` share them. Any other stored value, including
`server`, keeps them in the server namespace and
leaves the resolver's original index vacant in the handoff. On routes with
server delivery, a store receives a seed only when shared resolvers for its
endpoint supply all its response fields unambiguously. This rule and the
omission of empty script blocks apply to both page shells.

**Auth gate vs auth data** — two distinct concepts, at different lifecycle
positions:

- The **auth gate** (yes/no decision: is this project among the caller's? §7;
  a built site has none) is framework-hardwired middleware running EARLIEST in the request
  lifecycle — before any resolver. No resolver reads the session it checks.
- The **auth data fetch** (who is this user? populate `$user` for the
  template) is just a regular resolver, sitting in the standard resolver
  lifecycle position (AFTER auth gate, BEFORE template render). It takes its
  inputs from the address and the query string, or a literal: it does not read
  the gate's session, and a `cookie` API's call carries the visitor's other
  cookies, never QuickSite's own.

Treating both as
user-configurable resolvers would have overloaded the resolver concept with
framework-special behaviour at the earliest position. Treating them as one
mechanism (e.g. auth-gate-as-resolver) would have coupled the gate's
framework position to user-configurable lifecycle. Keeping them distinct
preserves a clean separation: the framework enforces access; the user
configures data. Locked rationale in
[DESIGN_DECISIONS.md](DESIGN_DECISIONS.md) under "Auth-gate vs auth-data —
distinct concepts".

**Side-effect resolver kinds** — `oauth-start`, `oauth-callback`,
`oauth-logout` extend the resolver pattern with a new archetype:
resolvers that **short-circuit the render** with a 302 redirect +
optional session cookie instead of feeding template vars. The
dispatcher routes side-effect kinds to `OAuthHandler` BEFORE the
data-fetch path; `validateResolverConfigs` rejects mixing side-effect
and data resolvers on the same route ("incoherent" — one short-
circuits while the other expects render to proceed). Storage shape is
identical to data resolvers (per-route sidecar entry; scalar or array
for single / multi). `RESOLVER_ALLOWED_KINDS` in
`secure/src/functions/resolverHelpers.php` lists all four. The
detailed flow + per-kind config schema lives in
[ADMIN_PANEL.md §9.5](ADMIN_PANEL.md) — Tier 4 OAuth; the rationale
(kind dispatch, callback hook = resolver kind, BFF token custody)
lives in [DESIGN_DECISIONS.md](DESIGN_DECISIONS.md) OAuth section.

---

### 9.5 The runtime handoff

Every rendered page ends with a run of `<script>` tags — the contract between
PHP and the browser runtime:

| Block | Carries |
|---|---|
| `qs-route-schema.js` | `window.QS_ROUTES` — the project's route table: every pattern and its params |
| `window.QS_PROJECT`, `window.QS_ROUTE` | the project id every browser-storage key is prefixed with; the route the server resolved for this request (pattern, captured values, found) and the base the page is served under, which `qs.js` exposes as `QS.routePath` / `QS.routeParams` / `QS.routeFound` / `QS.basePath` (§6.3), and the page's language and the project's languages, which `qs.js` composes a bound address with |
| `window.QS_CONSENT` | the key→category map and one fingerprint per category a visitor chooses: what `qs.js` writes, reads and keeps only while its category is consented; and `asks`, whether the site asks its visitors anything, which decides whether a banner shows and whether a visitor's recorded choice is kept |
| `qs.js` | the runtime itself |
| theme wiring | `[data-theme-toggle]` behaviour, keyed per project |
| `qs-api-config.js` | `window.QS_API_ENDPOINTS`. Live and built pages load this script when the compiled registry has a client API. |
| `qs-enums.js` | `window.QS_ENUMS` |
| `window.QS_COUNT_STRINGS` | count-sentence strings, resolved for **this page's** language |
| `window.QS_VISITOR_WORDS` | QuickSite's own words for this page's visitor, resolved for **this page's** language: the toasts `qs.js` shows after a call and, when the theme switch is wired, its two labels |
| `window.QS_STATE_STORES` | this route's stores |
| `window.QS_RESOLVED` | values by store from its own endpoint. Only complete coverage of response and both-direction fields skips the first fetch |
| `window.QS_RESOLVED_BY_INDEX` | the same values under the `r0` / `r1` addresses templates use |
| page events | the compiled `onload` / `onresize` / `onscroll` chain |

**Every script carries a `?v=` number**, as the stylesheet does, so a browser fetches a file again once it changes and keeps the copy otherwise. On `/p/` it is each file's date, read on every view (`qs.js`'s is the engine's own copy, the file `/p/` serves); a build writes one number, the time it was made, into its parameters (`qs-site.php`), for its stylesheet and its scripts, and its pages read nothing else.

**Order is part of the contract.** The storage namespace and the route go
before `qs.js`, because its IIFE reads them synchronously at load. The state
stores go after `qs-api-config.js`, because a store's endpoint resolves against
`window.QS_API_ENDPOINTS`. The page-events script goes last, because an onload
chain can call `fetchState` and needs the stores to exist.

**One writer: `secure/src/functions/runtimeHandoff.php`.** The live renderer and
a compiled page both call it. What each surface supplies is the *values* —
gathering legitimately differs, because a live render reads this route's stores
and events out of `data/`, while a compiled page has them baked in — but the
order and the content of every block are decided in one place.

`window.QS_COUNT_STRINGS` is the block that exists because the artifact beside
it cannot carry the value. A count binding in sentence format names three
translation keys; `qs-api-config.js` is written once per **project**, so a
sentence resolved into it would be served to visitors of every language, and a
bilingual site would answer in whichever language last wrote the file — on the
live surface and in a build alike. The keys are language-independent and stay in
the compiled config; the sentences are not, and ride the page instead. PHP
remains the only translation engine either way.

`window.QS_VISITOR_WORDS` rides the page for the same reason. QuickSite's own
words for a visitor (the `visitor` words of `<secure>/src/translations/<lang>.json`;
a language with no file of its own takes its base language's words, else
English) differ by language, and the runtime shows them where no text of the
page does: the default toasts after a call, the theme switch's label after a
press. A page carries the words its runtime shows and no others, and a page that
carries none shows no default toast. A built site carries no word file of
QuickSite's: the build resolves these words for each of the site's languages into
`qs-site.php` (§11.1), and every page reads its language's set from there.

`window.QS_CONSENT` is the block where absence is meaningful rather than
neutral: `qs.js` reads a missing value as "this project has no consent layer"
and refuses nothing: every storage write and read goes through, and nothing is
deleted. That is correct for a project that never
configured one, and it is why a surface that fails to emit the payload does not
look broken: the gate simply fails open, silently. A build therefore precomputes
the payload (the live derivation walks the storage registry through authoring
helpers that do not belong in a deployed site) and ships it as data, its
fingerprints and its `asks` with it: a build asks a visitor again, and starts or
stops showing a banner, only once it is rebuilt.
The payload is therefore written before `qs.js`: a script between the two would
find no map and read a refused value.

## 10. Style management

CSS is modelled as four addressable layers, all manipulated through commands rather than free-text edits:

| Layer | Commands |
|---|---|
| `:root` variables | `getRootVariables`, `setRootVariables` |
| Global selectors | `listStyleRules`, `getStyleRule`, `setStyleRule`, `deleteStyleRule`, `getAnimatedSelectors` |
| `@keyframes` | `listKeyframes`, `getKeyframes`, `setKeyframes`, `deleteKeyframes` |
| `@media` queries | `getStyleRule`, `setStyleRule` and `deleteStyleRule` with a `mediaQuery` parameter. The keyframes commands take none: an animation is its name, and setting one sets every block of that name, inside an `@media` or not |

`secure/src/classes/CssParser.php` parses the targeted project's CSS into an AST so any of those layers can be queried or mutated atomically.

The stylesheet is also addressable as a whole: `getStyles` returns its text and `editStyles` replaces it, keeping the current palette if the nonempty replacement holds no variables in the light or dark scope and `preservePalette` is enabled. Use the layer commands to change one thing; use these two to read the sheet or to install one wholesale.

The table above groups the commands by the CSS layer they address. [COMMAND_API.md](COMMAND_API.md) groups the same set by command family — styles, CSS variables, animations — and carries the per-command parameters.

---

## 11. Build & deploy

```
POST /management/p/<projectId>/build  { "public": "www", "secure": "app" }
```

**A build is the production form of a project, not a reduced one.** It is the
project's pages precompiled to PHP *plus* the runtime that serves them — a
self-contained QuickSite that serves exactly one site. Resolvers, param routes,
server-side auth and `serverFetch` are part of what is built, so a built site
does what the project did in development. What the build removes is
*editing-time* computation: parsing the page JSON on every request, and the
editor machinery around it. It does not remove features, and anything a built
site cannot do is a defect in the build rather than a property of builds.

Development and production are the two ends of one project's life: a project is
authored and previewed at `/p/<projectId>/` on the authoring install, at its one
address or on the project's own host there (§7), for as long as it exists, and
reaches the public as a build with its own deployment.

### 11.1 What a built site is made of

```
your-server/
├── <public>/[<space>/]        the site answers from here; <public>/ is the document root
│   ├── index.php              the front controller
│   ├── qs-site.php            its parameters (project id, folder names, space, the
│   │                          `?v=` number, the icon, the visitor's words)
│   ├── .htaccess              funnels every non-file request into index.php
│   └── style/  assets/  scripts/  sitemap.txt
└── <secure>/                  sibling, never web-accessible
    ├── config.php  routes.php  nginx_routes.conf
    ├── data/       aliases, route-resolvers, api-endpoints, embed-policy,
    │               the precomputed consent payload, the OAuth providers the
    │               project uses and their build keys, the build keys of the
    │               APIs its pages call with one, the social values
    ├── src/classes/    render + route + translate, plus the server-side data
    │                   path: DataResolver, OutboundUrlPolicy, IframeSandbox,
    │                   OAuthHandler
    ├── src/functions/  the request-time engine (§11.2) — no authoring code
    ├── templates/menu.php  footer.php  consent-banner.php  consent-popup.php
    ├── templates/pages/<route>/<leaf>.php   one precompiled page per route
    └── translate/
```

**The front controller is a real file, shipped verbatim.** It lives in the
engine at `src/runtime/site/index.php`, in the same runtime tree as `qs.js`,
which is the browser half of the same idea: code that runs on a *site* rather
than in the engine. The build copies it and writes `qs-site.php` beside it; no PHP
source is rewritten by pattern matching, so the entry point can be linted,
grepped and opened on its own instead of existing only inside a build.

`qs-site.php` is PHP rather than a data file because it sits in the document
root: PHP is executed and never served as text, so the secure folder's name
stays out of reach. A direct request for it answers 404.

An install has no equivalent file, and that is deliberate rather than an
omission — an install's web root is free so a user's own site can occupy the
domain and QuickSite stays inside its namespaces, while a built site *is* the
whole site at its root. The two answer opposite questions.

The front controller derives its paths from its own location, not from
`DOCUMENT_ROOT`: the build created the layout, so the depth is known. Every URL
the site emits composes against a root-relative base built from the URL space,
which survives a domain move, a scheme change and a reverse proxy. The one
exception is the link-preview tags of a page's head, whose full addresses are
composed when the page is served (§6.4).

It also carries the two things a public surface owes its visitors regardless of
which web server is in front of it:

- **Fatal hygiene.** A PHP fatal happens outside every `try`, so without a
  handler the interpreter's own message — class, absolute path, line — goes into
  the page under the status that was already set, which is `200`. The front
  controller registers the shared handler (`errorHygiene.php`, the same one
  `/management`, `/admin/api` and `/admin` itself use) as soon
  as the secure folder is located, and renders inside an output buffer so a fatal part-way through a
  page is still repairable: the visitor gets a neutral page and a `500`. Before
  that point — a missing or malformed `qs-site.php`, an absent secure folder —
  the controller's own boot failure path answers, logging the path and printing
  none. Detail is shown only when the deployment declares itself development
  (`QS_ENVIRONMENT=development`, set on the vhost); production prints nothing
  about the filesystem, and `display_errors` is turned off before anything can
  fail so that holds even where the handler cannot reach.
- **Response headers.** `X-Content-Type-Options`, `X-Frame-Options` and
  `Referrer-Policy` are sent by the site itself, so every page carries them on
  any server. The `.htaccess` and the nginx snippet carry the same three for the
  static files only a web server touches, and one more for `.svg` and `.xml`: a
  `Content-Security-Policy` that lets such a file, opened by itself, run nothing
  and load nothing from outside, the policy a project's files carry on the
  installation. A page that shows a drawing as a picture draws it as before; a
  page's script can no longer reach into one shown in an `<object>` or an
  `<iframe>`.

### 11.2 Which engine code travels into a build

A production build runs the same request-time engine the live surface runs; what
it leaves behind is the code that EDITS a site rather than serves one. Several
files are split along that line so both halves cannot drift:

| Authoring (install only) | Runtime (travels into a build) |
|---|---|
| `ApiEndpointManager` — add/edit/validate, compile the client bundle | `apiRegistry.php` — look up an API, an endpoint, its `callableFrom` |
| `resolverHelpers.php` — validate a config, generate schema samples | `resolverRegistry.php` — read the sidecar, hold the per-request values |
| `consentHelpers.php` — derive the payload from the storage registry | the precomputed payload, plus `qs_consent_hydration_script()` |
| `storageHelpers.php`, `projectContext.php` | `requestRuntime.php` — the validated host, the project-namespaced cookie name, the request's scheme, the address the deployment declares and the composer of a full address |
| `socialPreviewHelpers.php` — write the social values, check a picture against Media, the platform table and its warnings | `socialPreview.php` — read the values, write a page's link-preview tags |
| `utilsManagement.php` | `jsonIo.php` — the one JSON writer three runtime files needed |

The authoring file requires the runtime one, so there is a single definition of
each and existing callers are unchanged.

**`{{param:NAME}}`, `{{resolved:NAME}}`, `{{word:KEY}}` and the system
placeholders are request-time placeholders.** Their values are not knowable
when a page is compiled — a param comes from the URL being served, a resolved
value from an HTTP call made during that request, a system value from the
request's address and language, a word from the request's language — so a
compiled page emits a CALL to `runtimePlaceholders.php` rather than folding
them in. Both surfaces fill them through the same function,
`qs_fill_placeholders()`, in one pass from the value as written (§4.2): no
filled value is read again, so nothing an address or a resolver's answer carries
can bring a placeholder in.

**A translated word's formatting markers (§2) are read by one file a build
carries, `textMarkers.php`.** A compiled text node calls the function the live
renderer calls, so a built page draws a marked sentence byte for byte as the
served one, and every place that shows a word without formatting (an attribute,
the title, the link-preview tags, a word handed to the browser's runtime) removes
the markers through the same file.

**A built site is `production` unless the deployment says otherwise.** The
environment is a property of where a site runs, not of the artifact, so it comes
from a server variable (`QS_ENVIRONMENT`) rather than from anything inside the
build. This is what the outbound-URL policy reads before allowing a resolver to
call an internal address; in production it may not.

**OAuth in a built site** is the AUTHOR's site's own sign-in, not QuickSite's. It
needs PHP sessions, an outbound HTTPS call and a route to return to, and a built
site has all three; it needs nothing from the management API or the admin panel,
neither of which exists in a build. The build carries the entries of the
providers the project's sign-in routes use, copied from the installation's
provider list, and the project's **build** keys — never its preview keys: each
client id as it is, each secret only when the build was asked to include it
(`include_secrets`), else a placeholder the site reads as not set. The
client secret is read from the server first (`QS_OAUTH_<PROVIDER>_CLIENT_ID` /
`_CLIENT_SECRET`; `_CLIENT_SECRET` alone fills a secret the build left out) and
from the shipped `data/oauth-secrets.json` second, so a deployer can keep the
credential out of a build folder that `downloadBuild` hands over whole — and a build that carries it, only to someone who may set the project's keys. The installation itself never reads those variables: a server that
hosts many projects would sign every one of them in with one registration.

**The keys of a built site's APIs** travel the same way. The build carries, in
`data/api-keys.json`, the **build** key of each API a page calls with one, and of no
other: the origin of the API's address always, the key only with `include_secrets`, else a
placeholder that says where to put it. The file is written even when no key was ever
saved, so whoever deploys has one place for it. On the server `QS_API_<API>_KEY` comes
first, and the file second (two APIs whose ids give the same variable are read from the
file alone). The variable names its server as the file does: it holds the address the key
is for, a space, then the key, as one value (`https://api.example.com the-key`). One
written otherwise is not used: nothing is sent, and the error log says the form. One set
for another server is passed over when the file has a key of its own, and nothing is sent
when it has none. So a key goes to the origin the build wrote and to no other: neither a
registry changed on the server, nor a site built again for another address, nor another
site of the same server sends it elsewhere. Over plain `http` the site sends none, unless
it runs in development, so a build made in production carries no key for such an address.
The installation reads no such variable: it would serve every project.

**A build is judged by what it holds.** Its manifest's `secrets_included` names the kinds
of real key that went in, `oauth` and `api`; a manifest that does not say is read as
naming both. A key in the build's own files counts as well, since a build can be served
where it was made and a key written into it there by hand. To find it wherever it was
written, a file of keys counts as holding one unless it is empty or is, to the letter,
what the build wrote with every key left out; `getBuild` names its kind with the others. A
build is downloaded, and deleted, only by somebody who may set each kind it holds, a
second `build` tells anybody else who to ask, and a download is judged once more by the
finished archive. A saved export is judged at its download, by the text of its files of
keys. The manifest's `oauth` and `api_keys` say what the deployed site lacks, for its
sign-in and for the APIs its pages call: a key that is missing, left out or saved for
another address, an address that takes none.

Every redirect the sign-in routes make from a `?return=` value lands on the site:
the value is followed only when it is a path on this site — one `/`, then neither
a second `/` nor a backslash, and no control character — naming one of its
routes, and it is composed against the site's public base; anything else lands on
the site's home. The same rule holds on `/p/<projectId>/` and in a build.

The post-auth record and the pre-auth sign-in state both carry the id of the
project that wrote them, and every read verifies it. Two built sites on one
origin, each under a URL space of its own, usually open the same PHP session
store — same session name, the save path of the PHP they share, and a cookie at
`/` whatever the space — so without the stamp the
only thing separating two tenants' visitors would be each site reading its own
project-namespaced cookie name, which is a lookup key and not a check. A record
carrying no stamp is refused rather than trusted.

### 11.3 Build steps, in order

Before the lock:

1. Read and validate `name`, `public`, `secure`, `space` (type, length, allowed
   characters, at most five levels).
2. Refuse when the public and secure root segments are the same directory.
3. Confirm the source public and secure folders exist.
4. Refuse when the project already has a build; otherwise settle the build
   folder name.
5. Acquire the build lock, scoped to the project, and refuse again when the
   project already has a build: a request that passed step 4 while another was
   finishing lands no second build.

Then:

6. Create the build directory and its skeleton.
7. **Emit the entry point** — copy `src/runtime/site/index.php`, write the
   `.htaccess` that funnels requests into it, and, when a URL space is set, a
   second `.htaccess` at the document root so the root is not browsable.
8. Copy `style/` and `assets/` through the **publish allowlist** — the boundary
   where a file stops being project data and becomes something a web server
   hands to the public. Each SVG is written as `SvgSanitizer` leaves it (§8),
   however it came into the project: one already clean keeps its bytes, one that
   cannot be cleaned is left out and named in the answer with the other files
   left out. Then write `qs-site.php`, the parameters the entry point
   reads — among them the `?v=` number every page writes after the files it
   links (the time of this build), and the icon, recorded only when the copy
   just made carries its file. A built page makes no check of its own; an icon
   added to a deployed site by hand is linked after the next build. They also
   hold QuickSite's own words for the site's visitor, one set per language of
   the site (the toasts, the theme switch's labels, the 404 page of a site that
   has none, the fatal page), so the build carries no word file of QuickSite's.
9. Copy `LICENSE`, and `sitemap.txt` when the project has one.
10. Copy `routes.php` and `config.php`, the runtime classes and function files
    (§11.2), the translations (all languages when the project is multilingual,
    `default.json` otherwise), and the project data a served page reads:
    aliases, route resolvers and the API registry, and the social values, compiled
    with the Media entry (size, type, description) of each picture they name and
    the build carries — plus the install-wide embed
    policy, bundled from the installation's own config rather than the project,
    so a built site keeps the same iframe sandbox rules the installation applies.
    The consent payload is PRECOMPUTED here rather than copied, because deriving
    it is authoring work. OAuth is written separately and reported separately:
    the entries of the providers the project's sign-in routes use, from the
    installation's provider list, and the project's build keys for them (a build
    that carries them is a credential, not just a website); a provider carried
    without build keys, or named by a route but no longer offered, is reported.
    The keys of the APIs the pages call with one follow, the same way (§11.2).
11. Compile `menu.php`, `footer.php`, and the consent banner + popup.
12. Write `qs-api-config.js`, `qs-route-schema.js` and `qs-enums.js`, and copy
    `qs.js`.
13. Load the project's page events and state stores, which compile inline into
    the pages that use them.
14. Compile the 404 page, then every route that has a page file (the answer names
    the others in `skipped_pages`), via `JsonToPhpCompiler`; then the project's 500
    page, when a page reads data or repeats, and the list of the routes that
    repeat, `data/repeat-routes.json`. Param
    segments are written as `__name` folders, because a filesystem cannot hold
    the `:` that `routes.php` uses. The compiler and the renderer are two
    implementations of one contract — see §4.2. Which pages show the menu and the
    footer is read once for the whole build (`RouteLayoutManager`, which keeps what
    it read for the request and reads the file again after a save).
15. Write `README.txt` with deployment instructions, and `nginx_routes.conf`
    describing **this site** for servers that do not read `.htaccess`. If either write fails the build stops and removes its output.
16. Compose `build_manifest.json`, which names nothing of the installation
    that made the build; its bytes count in the next check.
17. Refuse the build if it exceeds `MAX_BUILD_SIZE_MB`, or the storage of whoever
    the project is charged to, as shipped its owner, where that is limited (§3).
18. **Check that the build can serve** (§11.4).
19. Write `build_manifest.json`, after the last check, so its presence marks the
    build complete; a write that fails ends the build like any failure.
20. Release the lock and return build stats.

Interactions do not get their own artifact: they compile into each page's
`on*` attributes and ride the shared `qs.js`.

### 11.4 A build that cannot serve is not a success

Completing and being servable are different claims, and the command checks the
second one before answering. It walks the request path over the finished tree:
the file the `.htaccess` funnels to, the parameters that file reads, the
project's `config.php` and `routes.php`, the runtime the compiled pages
require, the menu and footer they pull in, every compiled route's page at the
exact path routing will compute for it — asked through the same helper the
compiler used to write it, so reader and writer cannot drift — and the 404
page, because a wrong URL is a request too.

Anything missing makes the build a `500` whose `data.problems` names it, and
the partial directory, never marked complete, is removed like any other
failure. The check is
structural: it proves the request path is complete, not that a given page
renders. So try the build before visitors do, in its place or on your own computer
(`php -S localhost:8000` in its public folder): the home page, a page that reads
data, a picture, and an address that does not exist.

**Where a build lives, and how it is fetched.** The output goes to
`secure/projects/<projectId>/qs_build/<name>/` — outside the project's `public/`, which
is the only directory `/p/<projectId>/` serves. No URL reaches a build, and no
web-server configuration is needed to keep it that way. `downloadBuild` is the
fetch path: it archives the folder on demand, streams it, and keeps nothing, so
the download inherits the management surface's authentication and can never be
stale against the build it claims to be.

**One build per project.** A project holds at most one build. `build` refuses
while one exists rather than overwriting it (`409 conflict.already_exists`),
so replacing a build is a deliberate `deleteBuild` first. A build that FAILS
— a fatal error such as the time limit included, until it passes its last check —
removes its own partial directory, its `build_manifest.json` first; if that
removal also fails, the leftover carries no manifest — written only after the
build's last check, precisely so its absence marks an unfinished build — and
`getBuild` reports it as incomplete, `downloadBuild` refusing it. Should even the
manifest's removal fail, the answer's `data.warning` says the folder reads
complete and is not.

**Renaming the folders is part of the security model** — anyone scanning the
deployed server cannot guess paths from the open-source repo layout — so the
names have to hold everywhere, not only in the directory listing. They reach
the front controller as data, the compiled pages compose every internal path
from the constants it defines rather than naming a folder, and the one file in
the document root that knows the secure folder's name is PHP, so it is executed
instead of read. A URL space works the same way: the site answers under it, its
`.htaccess` funnels only under it, and every link, asset and script URL the page
emits carries it.

A build reaches a server by the deployer's own means: `downloadBuild` zips the folder on demand, and the `README.txt` inside says where each folder goes.

### 11.5 Serving a build: Apache and nginx

Every build ships configuration for both servers, and each is inert on the
other, so moving a site between them needs no rebuild.

| server | file | what it does |
|---|---|---|
| Apache | `<public>/[<space>/].htaccess` | `FallbackResource` into the front controller, `Options -Indexes`, the security headers when `mod_headers` is present |
| Apache | `<public>/.htaccess` (spaced builds only) | makes the document root unbrowsable; deliberately does **not** funnel, because the root is not the site's |
| Apache | `<secure>/.htaccess` | `Require all denied`: nothing in the secure folder is ever served, and this keeps it so where a document root is set one level too high |
| nginx | `<secure>/nginx_routes.conf` | one `location` block and, before it, the lines that set the policy it sends, for the deployer's own `server { }`: copied where only root writes and included from there, or pasted in, all its lines together. Never included from the site's own folder, where the account PHP runs as can write and nginx would load it as root; the file's own header and the build's `README.txt` say so |

**A build with no URL space usually serves before the nginx file is included at
all**, and an install does not — the same asymmetry as §11.1's "an install has no entry point
to copy". A panel-generated vhost carries `try_files $uri $uri/ /index.php…`
plus `index index.php`, because that is what a front-controller application
needs. A build **is** one: `index.php` sits in its document root and every asset
is a real file beneath it, so the panel's own default already routes it. Under a
URL space that default finds no `/index.php`, and the site needs its nginx file. An
install's web root holds no `index.php` — only the `/admin/`, `/management/` and
`/p/` namespaces — so that same fallback lands on a file that does not exist,
and `/p/`'s files are outside the web root entirely, which is why an install
genuinely cannot serve without its generated config. What a build's file adds is
narrower: directory URLs answered by the site rather than by nginx's 403,
headers on static files, and routing declared by the build instead of inherited
from a template the panel may regenerate.

**The nginx file is a fragment, not a vhost.** It has no `server`, no `root` and
no PHP handler: it assumes a working PHP vhost already serves the document root
and adds the routing that turns it into a QuickSite site. Two properties of the
surrounding vhost decide whether it works, and neither can be fixed from inside
an included file — which is why the file itself states both:

- The deployer's `location ~ \.php$` must carry `try_files $uri =404;`.
  Without it, PHP's default path-info resolution executes a real file found
  earlier in the path, so `/assets/images/logo.png/x.php` runs the image as a
  script. Apache does not have this behaviour.
- A vhost split across **two** server blocks — a public one holding the
  static-asset regex, proxying to a backend one holding the PHP handler — puts
  the include in the block that cannot answer assets. Where the public block's
  root is not the build's `<public>/`, pages then work while every stylesheet,
  script and image 404s. The fix is in the public block, by
  hand.

**The funnel deliberately omits `$uri/`.** nginx's `try_files` resolves a
directory when that entry is present; with no index file inside and listings
off, the answer is `403` — and `/` is a directory request, so the home page of a
built site is what breaks first. Without it, a directory request falls through
to the front controller and gets the site's own 404 page, which is what Apache
does. The install's own `/admin/` block omits `$uri/` for the same reason.

**`nginx -t` is not a test of the deployment.** It parses the configuration; it
does not resolve it, so it reports success for a setup that answers `500` on
every page. What confirms a build is serving is fetching a page — and
specifically fetching a URL that does not exist: the site's own 404 page proves
the request funnel was reached, where the home page alone does not.

---

## 12. Where to look next

| If you want to … | Read |
|---|---|
| Understand the admin panel JS architecture | [ADMIN_PANEL.md](ADMIN_PANEL.md) |
| Drive the API from a script or an LLM | [COMMAND_API.md](COMMAND_API.md) |
| Run or write a workflow | [WORKFLOW_SYSTEM.md](WORKFLOW_SYSTEM.md) |
| Map the on-disk layout | [PROJECT_STRUCTURE.md](PROJECT_STRUCTURE.md) |
| See it running | the project [README](../README.md) |
