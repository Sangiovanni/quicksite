# QuickSite

A file-based PHP CMS with a built-in visual admin panel. Define page structures in JSON, manage everything through a REST API or the admin UI, and deploy production builds — no database required.

> **Actively developed.** The current version is the latest entry on the [releases page](https://github.com/Sangiovanni/quicksite/releases).

<a href="https://www.youtube.com/watch?v=LHheKkI1rLw">
  <img src="https://img.youtube.com/vi/LHheKkI1rLw/maxresdefault.jpg" alt="Watch the demo" width="50%">
</a>

> **▶ [Watch the demo video](https://www.youtube.com/watch?v=LHheKkI1rLw)** — Build websites with structured AI workflows in under 5 minutes.

## What is QuickSite?

QuickSite is a file-based, API-first website operations platform with a visual editor and workflow engine for deterministic and AI-assisted site changes.

It is exportable and production-friendly, and while file-native by default, it is designed to integrate quickly with external client-side and server-side APIs when backend capabilities are needed.

QuickSite started as a simple HTML template and evolved into a full CMS. The idea: manage an entire website — pages, translations, styles, assets, components — through a clean API, with all data stored as flat files you can version-control and deploy anywhere.

It now includes a **visual admin panel** with an iframe-based page editor, letting you build and edit sites directly in the browser without writing code. The API remains the backbone — the admin panel is a client of its own API.

QuickSite focuses on **frontend sites** — it manages HTML structure, CSS, translations, and assets. It doesn't handle backend logic or databases, though the built-in [interactions system](docs/ARCHITECTURE.md) can connect your pages to external APIs and services.

### Architecture

For a deeper view of how QuickSite is organized:

- [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md) — three-layer model (Project / Management / Admin), JSON-to-HTML pipeline, translation system, request lifecycle, multi-project model, security boundary, interactions, style management, build and deploy.
- [docs/ADMIN_PANEL.md](docs/ADMIN_PANEL.md) — admin panel internals: boot flow, page modules, storage keys, visual editor, preview subsystem, `data-*` attribute reference.
- [docs/COMMAND_API.md](docs/COMMAND_API.md) — Management API surface and command catalogue.
- [docs/USER_INTERFACE.md](docs/USER_INTERFACE.md) — bringing the people of another system to QuickSite: the PHP object to write, with working examples of it, and what it must protect.
- [docs/PROJECT_STRUCTURE.md](docs/PROJECT_STRUCTURE.md) — on-disk layout.
- [docs/WORKFLOW_SYSTEM.md](docs/WORKFLOW_SYSTEM.md) — workflow engine reference.
- [docs/PANEL_TRANSLATION.md](docs/PANEL_TRANSLATION.md) — translating the admin panel: its word files, how a word is written, the French glossary.
- [docs/DESIGN_DECISIONS.md](docs/DESIGN_DECISIONS.md) — locked design decisions: what was chosen, why, and what was rejected.

### Key features

- **Visual Admin Panel** — iframe-based page editor with drag-and-drop node management, live preview, and component library
- **A complete API** — one RESTful command per operation, covering pages, routes, translations, styles, assets, builds, projects, backups, membership, and more. `GET /management/help` documents the whole surface and reports how many commands this installation routes
- **JSON-Driven Templates** — page structures defined in JSON, compiled to optimized PHP for production
- **Multilingual** — built-in translation system with validation and health checks; a site in one language or several, each page with an address per language once it has two
- **Multi-Project** — host multiple independent sites from one installation
- **Production Builds** — one command compiles a project into a site that runs by itself, another downloads it as a ZIP
- **File-Based** — no database, no migrations. JSON + PHP files, deployable anywhere
- **Role-Based Access** — signing in with a username and a password establishes a session; authority is **per project**, with six fixed roles (viewer, editor, designer, developer, admin, owner), and one file where you change what a role may do
- **Your own accounts, or none of ours** — accounts, sessions and signing in belong to an implementation of the user interface; the shipped one keeps them in files, and a deployer can [put their own in its place](docs/USER_INTERFACE.md)
- **AI Integration (BYOK)** — the admin panel calls AI providers **directly from the browser** with your own API keys; no key ever reaches the server. Presets for OpenAI, Anthropic, Google, Mistral, DeepSeek, Groq, xAI and OpenRouter, any other OpenAI-compatible endpoint, and local runtimes such as Ollama and LM Studio

## Requirements

- **PHP** 8.3 or later (tested on 8.3 and 8.4)
  - Run a patched release of your branch — at least 8.3.36, 8.4.27 or 8.5.12:
    the PHP security release of 21 October 2026 fixed two remote code execution
    flaws in every PHP that serves web pages.
- **Web server**: Apache with `mod_rewrite`, **or** nginx
- **PHP extensions**: mbstring, fileinfo, zip, curl and dom. WAMP has all five;
  Debian and Ubuntu bring `fileinfo` with PHP and the other four in packages of
  their own, named for the PHP your web server runs:
  `sudo apt install php8.3-mbstring php8.3-zip php8.3-curl php8.3-xml` (`dom` is
  in the last), then restart PHP.
  `mbstring` measures the password when an account is created or changed, so an
  install without it cannot get past the first-run form. `fileinfo` reads an
  upload's real type, `zip` packages builds, exports and backups, `curl`
  makes every request the server sends on your behalf — data resolvers, the API
  endpoint test, OAuth back-channels, importing an asset by URL — and `dom` cleans
  an uploaded SVG. `intl` is optional: with it, the panel writes numbers and
  plurals as each language does.

**Verified on:** Apache 2.4 (WAMP) and nginx as configured by [CloudPanel](https://www.cloudpanel.io/). Other nginx setups are expected to work — the routing is plain `try_files` and QuickSite generates it for you — but they are not what these instructions were tested against. What differs between nginx installs is the php-fpm upstream name, where `fastcgi_params` lives, and whether your control panel owns the server block; see `secure/deploy/nginx-vhosts.conf.example`.

## Installation

> **Important:** QuickSite requires a **virtual host** (Apache vhost or nginx server block) pointing to the `public/` folder. It does not work as a subdirectory under `localhost/` without a vhost.

```bash
# Option 1: Clone into a new folder
git clone https://github.com/Sangiovanni/quicksite.git
cd quicksite

# Option 2: Clone directly into the current directory (e.g. your vhost parent)
cd /path/to/your/site
git clone https://github.com/Sangiovanni/quicksite.git .
```

If that directory is **not empty** — a control panel has already put a `public/`
folder, an `index.html` or a `.htaccess` there — `git clone .` refuses with
*"destination path '.' already exists and is not an empty directory"*. Fetch
into it instead; your existing files are kept:

```bash
cd /path/to/your/site
git init
git remote add origin https://github.com/Sangiovanni/quicksite.git
git fetch origin
git checkout -t origin/main
```

> **Reserved paths.** QuickSite claims `public/admin/`, `public/management/`,
> `public/p/` and `public/init.php`. On Apache it also claims `public/.htaccess`
> and one `.htaccess` inside each of those three folders. Anything of yours
> already at those paths will collide — move it first, and merge your own
> rewrite rules into the shipped `.htaccess` files rather than letting either
> side win.

After cloning, configure your web server's virtual host to point its document root to the `public/` folder, then run the setup wizard.

> ### ⚠ QuickSite lives at `/admin/`, not at `/`
>
> **`http://your-domain/admin/`** is the admin panel, and on a new installation
> it is the page that creates your first account. Everything below assumes you
> go there.
>
> **The domain root is deliberately empty.** QuickSite serves nothing at `/` so
> that your own hand-made site can live there — the engine never squats your
> domain. A web server with nothing to serve and no directory listing answers
> **403 Forbidden**, so on a bare install that is what `/` gives you. That is
> correct, not a broken install.
>
> Setup softens this: on its **first** run, if the root has no index file of its
> own, it drops in a small placeholder page pointing at `/admin/`. Delete or
> replace it whenever you like — nothing depends on it, and setup will not put
> it back. If the root already has an `index.php` or `index.html` (you are
> installing alongside an existing site), setup leaves it completely alone.

### Quick setup

Run the interactive setup wizard:

```bash
# Linux / macOS (on a server, as root: see "Linux servers" below)
./setup.sh

# Windows
setup.bat
```

Both scripts first check PHP: they ask the `php` on your PATH — or the one the
`PHP` variable names (`PHP=/usr/bin/php8.3 ./setup.sh`; on Windows, before `setup.bat`,
`set PHP=C:\php\php.exe` in Command Prompt or `$env:PHP = 'C:\php\php.exe'` in PowerShell) — for its version, and stop at once, before writing anything,
when it is older than 8.3. When they find no `php` they say the version could not
be checked and go on: the web server's own PHP is what serves QuickSite, and it
must be 8.3 or later too.

You get a **menu**, not a fixed sequence. Every item is independent and safe to
re-run, so changing one setting later never means answering the others again:

| | | |
|---|---|---|
| **1** | Rename the public folder | match your vhost DocumentRoot (e.g. `www`, `public_html`, `www.example.com`). Only needed when your host *forces* a document-root name — if you can edit the vhost, just point `root` at `public/` and skip this |
| **2** | Rename the secure folder | obscure the backend, optionally nest it (e.g. `backend`, `app`, `backends/project1`) |
| **3** | Change the URL space | serve from a subdirectory of the domain (e.g. `mysite` → `http://domain.com/mysite/`). Each segment is a folder name, and none may be `p`: `/p/` is where each project is served |
| **4** | Switch environment | `production` (default) or `development` — see below |
| **5** | Self-registration on / off | may visitors create their own accounts at `/admin/register`? Default off |
| **6** | Show my setup key | reads the first-run credential off disk once it exists |
| **7** | Storage quotas | per-account ceilings on total size and upload rate, each asked alone: Enter keeps what is set, and `0` is no limit, which is the default. The total is written in `secure/user/settings/accounts.php` (`storage_bytes`), the upload rate in `quota.php`. Where a user interface of your own is in place (`secure/user/implementation.php`), the total is its to decide, and the item says so. A `max_total_bytes` in `quota.php` limits nobody, and the menu says so while there is one. The size cap on each kind of file, the write rate (1,000 commands an hour per account) and the number of answers a project's pages keep from the APIs they read (2,000) apply either way, at the defaults `quota.php.example` documents |
| **8** | Command console on / off | should the panel offer the raw command runner at `/admin/command`? **Default on.** Turning it off removes reach and discoverability, not access — every command stays reachable at `/management/` to whoever may run it, and the command history stays either way |
| **9** | Default language for new projects | the language a new project starts in when nobody chooses one: the New Project dialog preselects it, and an imported archive that names none gets it. A code from the installation's language list; default `en` |
| **10** | Idle sign-out | how long the admin panel may go unused before it signs you out: a number and `m`, `h` or `d` (`90m`, `2h`, `1d`), at least 5 minutes; default 1 day. A session also ends 30 days after its sign-in, however active; it survives a browser restart within those limits |
| **11** | Embed Security page shown / hidden | should the panel show `/admin/embed-security`, the read-only view of the embed policy? **Default shown.** Hiding it removes a page, not a rule: the policy in `embed-policy.json` stays in force, and every command stays reachable at `/management/` to whoever may run it |
| **12** | nginx routes | on an nginx server only. `setup.sh` as root writes the routes nginx needs to a file only root can change, outside the QuickSite folder, tests nginx's configuration and reloads nginx; without root it prints them to paste into the server block. `setup.bat` prints them. `./setup.sh nginx` runs this item alone. See *nginx* under *Manual setup* |
| **13** | The account PHP runs as | `setup.sh` as root only: names the account the data folders are given to, when the one setup found is not the one PHP runs as. See *Linux servers*, below. The number is `setup.sh`'s alone: `setup.bat` goes from 12 to 14 |
| **14** | Preview addresses | gives each project's pages a host of their own, which the browser keeps apart from the panel and from the other projects. **Default one address for all.** It asks the panel's host and the projects', holds them to QuickSite's own rule, says what must be true first (the record, your web server's line, the certificate, an address to try), and writes `hosts.php` once you say yes. `none` goes back to one address. See *Who should share an installation*, below |

The menu header always shows the values currently on disk, so nothing is
guessed. Every item is optional — skip anything you do not need.

**Item 4, environment.** QuickSite fetches URLs from the server on your behalf:
data resolvers, API endpoint tests, OAuth back-channels, importing an asset by
URL. On `production` those fetches may not reach loopback, private or
cloud-metadata addresses. `development` lifts that block so a local author can
call `http://localhost:3000` or a LAN API; the http/https scheme rule and DNS
pinning stay on either way. It also lets an API's key be saved for a plain `http`
address and sent there, and tells whoever opens a page why its API could not be
called. **Only choose `development` on a machine you trust and that untrusted
callers cannot reach.** It is a server-side file
(`secure/management/config/environment.php`) and deliberately not an API
setting, so a leaked credential can never flip it.

**Item 6, the setup key.** It does not exist yet when you first run setup —
see *Create your first account* below for the order.

Items 1–3 update `init.php` constants and the `.htaccess` routing; item 3 also
writes the nginx routes again when setup installed them (item 12), since they
carry the URL space. Item 4 writes `environment.php`, and items 5 and 10, and item 7 for the total size, edit
the account settings, `secure/user/settings/accounts.php`. Items 7 to 9 and 11 write a config file only when you ask for something
other than the default — accept the default and the file stays absent, which is
already what it means, so an install that never opted out never looks as though
somebody opted in; item 10 does the same while `accounts.php` does not set its key (item 5 writes its key either way).
Item 6 only reads, item 12 writes nothing inside the QuickSite folder, and item 13 changes
who owns the files, not what they hold. Item 14 writes `hosts.php`, or removes it: whole, in one
move, and only a text QuickSite's own rule found right, since a `hosts.php` that is wrong stops
every request. In a file you wrote it changes the two names and leaves every other line; one it
cannot change that way it leaves alone, and says what to set. It needs the `php` command.

Outside the menu, the **first** run does one thing more: if the web root has no
index file, it copies `secure/deploy/index.html.example` to `public/index.html`
as a placeholder pointing at `/admin/` (see the callout above). Both conditions
are required — a root that already has a page keeps it, and a later run never
re-creates a placeholder you deleted.

The scripts are **re-runnable** — they save their state to `.quicksite.conf` and
detect current folder names on restart, even after a partial run or crash.

#### Linux servers: who owns the files

**Clone as `root`, then run `./setup.sh` as `root`.** Each run as root first draws one line through the
installation:

- **The code belongs to the account that owns the top folder** (root, when root cloned): the engine, its
  settings, `secure/user/`, the site templates, what QuickSite ships in the public folder, the setup
  scripts, `.git`. The account PHP runs as reads it, through its group, and **cannot change it**.
- **The data folders belong to the account PHP runs as, and it writes nowhere else**: `projects/`, `data/`,
  `logs/`, `cache/`, `tmp/` and `snippets/custom/`, in the secure folder. Setup makes the ones that are missing.
  `projects/` itself stays the code owner's, open to that account, which owns each project it makes there.
- **Your own site in the public folder keeps its owners.**

So a file PHP is made to write where it should not changes nothing of QuickSite, nor anything root, the web
server or your next update runs. It is no wall around the data: that account still writes every project, the
accounts and the logs.

**Ask whether it holds**, after an update or whenever you like:

```bash
sudo ./setup.sh check
```

It asks the account PHP runs as what it can read and write, file by file, reads the owners and the modes itself,
changes nothing, and says of each thing it finds what repairs it. Its exit code is 0 when all is as it should be,
and its last line says which part is not: QuickSite's own files, or the folder above them.
It always says at which address the panel opens, and each project. Where the previews have hosts of their own, it also says
whether `hosts.php` is right, and whether the panel's host and a project's answer when the server itself asks; that one is
never a fault, since a server often cannot reach its own public name.
It tells whether a server is set up right, not whether somebody broke into it before.

**When PHP cannot use one of its folders** (a copy put back as root, a tool run as root), what needs that folder
is refused at once, with the folder's name, what does not need it goes on, and PHP's error log says what to
type: `sudo ./setup.sh`. With `data/` closed nobody can be recognized, so every page answers an error that names
nothing; the log says it.

- **Which account?** Setup says the one it found, and how: the one that owns the accounts' file and its folders, on
  an installation in use; else the one PHP-FPM runs as, when root started it; else the one the folder above is
  named for; else the usual one, `www-data` (Debian, Ubuntu), `nginx` or `apache`. Under a hosting panel it is the
  site's own account. When these do not agree, or cannot tell PHP's account from yours (a site copied from your
  computer with its data, for one), setup gives nothing and asks you to name it. If PHP runs as another one than
  setup says, the panel can write nothing: name it, with item 13 or `sudo WEB_ACCOUNT=<account> ./setup.sh`. It is
  kept in `.quicksite.conf`. **If the code is yours and PHP-FPM also runs a site as you,** that file is not believed,
  since that site could write it: give the code to root (`sudo chown root: .`, then setup), or name the account at
  each run.
- **The starter project, `secure/projects/quicksite/`, is code**, whoever its members are: updates write it, and
  the panel cannot. A project of your own made from it is a clone of it.
- **Edit a setting by hand as the code's owner**, not as PHP's account. A file you make in the secure folder
  must be readable by that account's group: run setup again, or the check, if in doubt.
- **On a hosting panel** (CloudPanel, for one), the folder above the installation usually belongs to the
  site's account, which can then move the whole installation aside and put another in its place, `setup.sh` and
  `.git` among it: nothing you type there as root is then sure to be QuickSite's. Setup and the check say so
  first. Move the installation to a folder only root writes (`/srv/quicksite`, say) before you run anything
  there as root, and point the site's document root at its `public/`.
- **In a data folder, type a command as the account PHP runs as** (`sudo -u www-data …`), never as root: what
  stands there is that account's to choose.
- **Where one account does everything** (shared hosting, a computer of your own, setup not run as root),
  nothing can be separated, and setup changes no owner.

By hand, without the script, on a clone root has just made, from its top folder, `www-data` being the account
PHP runs as (an installation that account could write until now is for the script to convert):

```bash
ours="public/admin public/management public/p public/init.php public/.htaccess"
chown -h root:www-data public
chown -R -h root:www-data secure $ours
chmod -R u+rwX,g+rX,go-w secure $ours
chmod -R o+rX $ours
chmod go-w,o+rx public
cd secure
mkdir -p projects data logs cache tmp snippets/custom
chown -R -h www-data:www-data data logs cache tmp snippets/custom
chmod 700 data tmp
chmod 1775 projects
```

Projects already made under `secure/projects/` go to `www-data` too, each folder whole, but
`secure/projects/quicksite`, which updates write.

> **Run as root, setup never acts on what the account PHP runs as controls.** It reads `.quicksite.conf` as
> settings and never runs it; it writes a file only where no folder on the way to it is a link or can be
> written by anybody but the code's owner; and it installs the nginx routes outside the QuickSite folder,
> after checking every line of them.

**On Windows** nothing of this applies: `setup.bat` changes no owner, and QuickSite's production is Linux.

You can also pass the public folder name as an argument — it pre-answers item 1,
then the menu opens as usual. The word `nginx` instead runs item 12 alone and stops, and the word
`check` asks who may write what and changes nothing (*Linux servers*, above):

```bash
./setup.sh www.example.com
sudo ./setup.sh nginx
sudo ./setup.sh check
```

**Don't want to use scripts?** Rename folders manually and edit `init.php` to match (`PUBLIC_FOLDER_NAME`, `SECURE_FOLDER_NAME`, `PUBLIC_FOLDER_SPACE`). On nginx the routes still come from the script: `./setup.sh nginx` prints them, or installs them when run as root.

### Create your first account

QuickSite ships **no default account and no default password**. Open `http://your-domain/admin/` and you get a first-run page instead of a login form.

It asks for a **setup key**. The key is written on the server, and the page tells you which file of the secure folder to read it from:

```
secure/data/user-examples/setup-key.txt
```

**The order matters**, because that file does not exist until the engine writes
it:

1. Run setup, point your vhost at the public folder, restart your web server.
2. **Open `http://your-domain/admin/`.** Opening that page is what writes the
   key. Leave the page open — it is the form you are about to fill in.
3. Read the key: open the file above, or run `setup.sh` / `setup.bat` again
   and choose **item 6**, which prints it for you. (Before step 2 that item
   correctly tells you the key does not exist yet, rather than showing you
   nothing.)
4. Paste it into the form with a display name and a password. There is no
   username to choose: the sign-in page it then opens shows the one assigned to your account.
   **Write it down** — it is what you sign in with, and nobody can show it to
   you again (this browser keeps it for 24 hours, until you sign in).

Being able to read a file inside `secure/` is what proves the installation is yours — so you need no command-line access and no password ever ships in the repository.

The key is removed as soon as it is used, and the page is gone once an account exists.

**Your first project.** That first account belongs to no project. Once you are
signed in, the Dashboard's **New Project** makes one: left blank, or with the site
of one of the templates in it, QuickSite's own site among them.

### Manual setup

<details>
<summary><strong>Apache with virtual host</strong> (recommended)</summary>

This is the standard setup. Point your document root to `public/`, never to the folder above it: the `secure/` folder beside `public/` holds the engine, its configuration and every project's data. A `.htaccess` inside `secure/` refuses every request in case a root is ever set one level too high, but only Apache reads it, and only where `AllowOverride` allows:

```apache
<VirtualHost *:80>
    ServerName quicksite.local
    DocumentRoot "/path/to/quicksite/public"
    <Directory "/path/to/quicksite/public">
        AllowOverride All
        Require all granted
    </Directory>
</VirtualHost>
```

Add `127.0.0.1 quicksite.local` to your hosts file, restart Apache, and open `http://quicksite.local/admin/`.

If Apache runs PHP as its own module (`mod_php`), a sign-in never removes the files of the sessions that have run out, which it does only under PHP-FPM: schedule `php secure/tools/session-sweep.php --quiet` in the crontab of the account PHP runs as, once an hour for one ([`secure/tools/README.md`](secure/tools/README.md), *On a schedule*).

No file changes needed — the repo defaults work out of the box with a virtual host.

</details>

<details>
<summary><strong>nginx</strong> (including CloudPanel, RunCloud, etc.)</summary>

nginx ignores `.htaccess` files, so QuickSite's routing is given to it as `location` blocks: the **routes**. The setup script generates them, from QuickSite's one generator; you never write or edit them by hand.

- **As root**, `sudo ./setup.sh nginx` (or item 12 of the menu) writes the routes to a file only root can change, **outside the QuickSite folder** (`/etc/nginx/quicksite/<name>.conf` unless you choose another place), tests nginx's configuration and reloads nginx when the test passes. A test that fails puts the previous file back and reloads nothing.
- **Without root**, the same command writes nothing: it prints the routes, to paste inside your `server { }` block. This is the way on a hosting panel whose vhost editor reloads nginx when you save.
- **Never a file inside the QuickSite folder, and never a page load.** nginx loads its configuration as root, and the account PHP runs as writes in that folder: a routes file kept there is one that account can rewrite. So no request writes the routes, and `NGINX=/path/to/nginx` names another nginx command than the one on the PATH, as `PHP=` does for PHP.

> **CloudPanel: don't rename the public folder.** CloudPanel pre-creates
> `htdocs/<domain>/` as your document root, so setup's *rename the public folder*
> item would be renaming onto a folder that already exists — and it refuses,
> correctly, rather than merge into it. Point the vhost `root` at
> `…/htdocs/public` instead and skip that item entirely. The rename exists for
> hosts that force a document-root name; CloudPanel isn't one.

1. **Set your server block's root** to the `public/` folder, and give it the routes and one named location:
   ```nginx
   server {
       listen 80;
       server_name quicksite.example.com;
       root /path/to/quicksite/public;

       # QuickSite's routes, written by: sudo ./setup.sh nginx
       # (when setup ran without root: the routes themselves, pasted here)
       include /etc/nginx/quicksite/quicksite.conf;

       # Uploads: nginx allows a 1 MB request body by default (see below).
       client_max_body_size 51m;

       # REQUIRED, and QuickSite cannot generate it: only your server knows its
       # PHP upstream. The routes send /p/ to this named location.
       location @quicksite_project {
           include fastcgi_params;
           # Hardcoded on purpose — nothing from the request goes into it, so a
           # URL like /photo.jpg/x.php cannot steer PHP at the wrong file.
           # With a URL space this becomes $document_root/<space>/p/index.php;
           # setup prints the exact line for your install.
           fastcgi_param SCRIPT_FILENAME $document_root/p/index.php;
           fastcgi_pass unix:/run/php/php-fpm.sock;
       }

       # PHP processing. try_files comes FIRST: without it a request like
       # /photo.jpg/x.php reaches PHP with a path that does not exist, and a
       # PHP built with cgi.fix_pathinfo=1 walks back up and executes the jpg.
       location ~ \.php$ {
           try_files $uri =404;
           fastcgi_pass unix:/run/php/php-fpm.sock;
           fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
           include fastcgi_params;
       }
   }
   ```

   There is no `index index.php;` — QuickSite has no front controller at the web
   root, on purpose: the root stays free for your own site. The routes carry the
   routing for all four of QuickSite's namespaces (`/admin/api/`, `/management/`,
   `/admin/`, `/p/`).

   > **⚠ Uploads: nginx allows a 1 MB request body by default**, which is
   > *smaller* than what a normal PHP configuration accepts — and it refuses the
   > excess with its own HTML error page **before PHP runs**, so QuickSite never
   > gets to explain. nginx applies the limit of every `location` a request
   > passes through. The routes carry a `client_max_body_size` line for
   > `/management/`, where uploads arrive, and the block that runs PHP needs it
   > too: that is why the line stands at server level above (inside your
   > `location ~ \.php$` block works as well). The figure belongs one megabyte
   > above the `post_max_size` of the PHP that serves the site: the panel's
   > routes page shows it, and setup's nginx item asks for it and prints the
   > line with it. **Two server blocks?** Add the same line to the public one
   > as well — that is the block the client's bytes arrive at.
   >
   > Apache’s `LimitRequestBody` defaults to 1 GiB from 2.4.54 and is unlimited on earlier releases. Keep it above PHP’s `post_max_size` when configuring this limit.

   **Both the routes and the named location are required.** With the routes alone,
   every address of a project, its pages and its files alike, answers `500`, with
   `could not find named location` in the nginx error log.

   > **If your vhost already has a static-asset block** — panels usually add
   > something like `location ~* \.(css|js|png|…)$ { expires max; }` — you don't
   > need to change it, **as long as it is in the same server block as the
   > routes**. A project's assets live outside the web root so the membership
   > gate can run, and the routes' `/p/` block uses `^~` precisely so that
   > regex can't claim them.

   > **⚠ Two server blocks? (CloudPanel, and panels like it)**
   >
   > Some panels generate *two* `server { }` blocks: a public one on 443 that
   > proxies to a backend one on 8080 — with the static-asset rule in the
   > **public** block and QuickSite's routes in the **backend** one. A
   > project stylesheet is then answered from disk by the public block and never
   > proxied at all: **pages render, every asset 404s.** The `^~` in the
   > routes cannot help, because the request dies a block earlier.
   >
   > Add this to the **public** block as well. Don't invent a target — copy the
   > `proxy_pass` line out of that block's own `location / { }`, whatever it
   > says. On CloudPanel it is a `{{varnish_proxy_pass}}` placeholder; copy that
   > verbatim so the panel keeps filling it in for you.
   >
   > ```nginx
   > client_max_body_size 51m;   # match your PHP post_max_size — see above
   >
   > # With a URL space, its prefix comes first: location ^~ /mysite/p/
   > location ^~ /p/ {
   >     COPY_THE_proxy_pass_LINE_FROM_YOUR_location_slash_BLOCK;
   >     proxy_set_header Host $host;
   > }
   > ```
   >
   > **Two more lines this layout often needs.** When the public block answers
   > HTTPS, tell PHP so in the backend one, `fastcgi_param HTTPS on;` in each of
   > its PHP locations (*Behind a proxy that ends HTTPS*, below): without it the
   > panel asks for its styles over `http` and refuses every sign-in. And when
   > browsers reach the public block on another port than 80 or 443, send that
   > port too, in `location / { }` as well: `proxy_set_header Host $host:8443;`.
   >
   > This sends project URLs down the path every other request already takes. It
   > opens nothing — `proxy_pass` dials *out*, it does not listen, and the
   > backend block is already listening either way. If that line points at
   > `127.0.0.1`, that is loopback: the machine talking to itself, never the
   > network.
   >
   > One server block only? Then there is nothing to do here.

2. **Write the routes** — from the QuickSite folder:
   ```bash
   sudo ./setup.sh nginx
   ```
   It asks for the largest request body, with its unit (`51m`: a number alone is bytes; see *Uploads* above) and, the first time, where to keep the routes file; it then prints the three things your server block needs: the `include` line, the `client_max_body_size` line with that figure, and the `@quicksite_project` block with your URL space in it. Without `sudo` it prints the routes instead: paste them where the `include` line stands above. On CloudPanel the usual place is right after the existing `include /etc/nginx/global_settings;` line — that's one example, not a requirement; anywhere inside `server { }` works.

3. **Test and reload** after you edit the server block:
   ```bash
   sudo nginx -t && sudo nginx -s reload
   ```
   > **CloudPanel users:** You can also just open the vhost tab in CloudPanel and click Save — it triggers a reload automatically.

4. **Open `http://your-domain/admin/`** (with a URL space, `http://your-domain/mysite/admin/`). On nginx, while nobody is signed in, that address first asks each of QuickSite's routes from your browser, and goes on to the first-run or sign-in page once they all answer. When one does not, the page says which, and gives the command to run. **If nginx itself answers 403 or 404 at `/admin/`**, the routes are not in the server block at all: open `http://your-domain/admin/index.php` instead, which reaches QuickSite on any server block that runs PHP and shows the same check.

**Renamed the public folder?** Run `setup.sh` — it handles everything on QuickSite's side; then point the server block's `root` at the new folder. Or manually update `PUBLIC_FOLDER_NAME` in `init.php`.

For subdirectory installs on nginx (e.g., `example.com/mysite/`), set the URL space with menu item 3. The routes carry the prefix: run as root with a routes file installed, item 3 writes them again and reloads nginx; otherwise run `./setup.sh nginx` again and paste what it prints. The `@quicksite_project` block carries the prefix too (`$document_root/mysite/p/index.php`), and setup prints the line to change.

</details>

<details>
<summary><strong>PHP built-in server</strong> (quick testing only)</summary>

```bash
cd public
php -S localhost:8000
```

Open `http://localhost:8000/admin/`. The panel, the API and each project's preview answer there, one request at a time: enough to try QuickSite, not to serve it.

</details>

### Putting a project on its own domain

**A project goes to production as a build.** One install can hold any number of
projects, each edited and previewed at `/p/<projectId>/` on the install itself
for as long as it exists. When a site is ready for the public you
**build** it (the `build` command, or **Builds** in the admin panel), download
it, and put that build on its own domain, with its own web root and its own
vhost. The `README.txt` inside the archive says how, for Apache and for nginx.

A build is not a stripped-down copy. It is the project's pages precompiled to
PHP, plus the runtime that serves them: a self-contained QuickSite serving
exactly one site, with resolvers, param routes, server-side auth and
`serverFetch` all working as they did in development. What it removes is the
work of re-reading the page structure on every request, not what the site can do.

> **Who should share an installation.** As installed, QuickSite has one address:
> every project's preview is served from the installation's own host, at
> `/p/<projectId>/`, so a project's scripts run on the same origin as every other
> project's pages and as the admin panel. Share such an installation only among
> people who trust each other.
>
> A page of a project can also be shown there to somebody who is in no project.
> An AI assistant that a person connected may ask for a link to a page, and
> whoever opens the link sees that page at the panel's own address, without
> signing in. Its author decides what it shows. So never type a password in a page
> that a link opened. Hosts of their own, below, keep such a page apart from the
> panel.
>
> Each project's preview can have a host of its own instead, which the browser
> keeps apart from the panel and from the other projects. Run the setup script and
> choose item 14, *Preview addresses*: it asks your names, says what they need
> first (a record, your web server, a certificate) and writes them in
> `secure/management/config/hosts.php`. By hand is as good: copy
> `hosts.php.example`, beside it, to another name (`hosts.php.mine`), write your
> names in the copy, and only then rename it `hosts.php`: it counts from the next
> request, and with the example's names in it your panel answers nowhere. There
> are two kinds:
>
> - **On another domain than the panel's** (`quicksite.example.com` and
>   `*.example-preview.net`), the panel is wholly apart: for people you do not
>   know. The projects share that domain among themselves: a page of one can write
>   a cookie that another's pages receive.
> - **On names under the panel's domain** (`quicksite.example.com` and
>   `*.preview.example.com`), the pages are apart, but one can still write a
>   cookie that the panel receives: for people of your own. On your own computer,
>   names that end in `.localhost` need no record and no certificate.
>
> Your web server answers the files of the web root on every one of these hosts.
> If you keep a site of your own there, give it a virtual host of its own. The
> lines for Apache and for nginx, and what else they need, are in the two examples
> of `secure/deploy/`.
>
> **From then on the panel opens at its own host and at no other.** So open it as
> soon as the names are written, before you leave setup. If it answers *This site
> is not available*, a server in front of yours (a proxy, a hosting panel's public
> block) does not hand on the host the browser asked for, its port with it: nginx's
> `proxy_pass` sends another one unless `proxy_set_header Host $host;` stands beside
> it (`$host:8443` for hosts with a port), Apache's `ProxyPass` unless
> `ProxyPreserveHost On` does. The address to try beforehand cannot tell: on one
> address QuickSite answers at any host. A monitor or a load balancer that asks
> the server by its number is refused too, with a line in PHP's error log each
> time: have it ask for the panel's host.

> **Why the install does not serve production directly.** Pointing a domain at
> the install and declaring which project it serves would put uncompiled pages on
> the public internet — every request re-parsing JSON that a build turns into PHP
> once — and it would break the visual editor on that hostname, because a domain
> serving one project has to refuse the `/p/<projectId>/` URLs the editor's
> preview iframe loads. Building is faster for visitors, keeps the install's
> other projects off the public domain entirely, and leaves the authoring
> hostname free to do the one thing it is for.
>
> `SetEnv QS_PROJECT` and `fastcgi_param QS_PROJECT` do nothing: if a vhost of
> yours carries one, it can be deleted. `QS_PUBLIC_BASE_URL` and
> `QS_TRUSTED_HOSTS` are unaffected — see below.

Three per-vhost variables remain on the authoring install, and none picks a
project. `QS_PUBLIC_BASE_URL` declares the public base your `sitemap.txt` is
generated against — a sitemap has to name the URL the built site will live at,
which the authoring install cannot work out from the request in front of it.
`QS_TRUSTED_HOSTS` optionally pins the Host header (an install with a `hosts.php`
does not read it: that file says its hosts). `QS_HTTPS_ONLY` declares the
install served over HTTPS only (below). Complete vhosts for both servers are in
`secure/deploy/apache-vhosts.conf.example` and
`secure/deploy/nginx-vhosts.conf.example`.

### Behind a proxy that ends HTTPS

QuickSite decides whether a request reached it over HTTPS from what the server
tells PHP: `HTTPS` on, or port 443. When a proxy, a load balancer or a hosting
panel ends HTTPS in front of the server (CloudPanel's public block that passes
requests to its backend block, for one), PHP sees plain HTTP. Tell QuickSite one
of two ways:

- **Pass `HTTPS on` to PHP** from the server the proxy talks to: on nginx,
  `fastcgi_param HTTPS on;` in each PHP location (the `location ~ \.php$` block
  and `location @quicksite_project`); on Apache, `SetEnv HTTPS on` in a vhost that
  only the proxy reaches.
- **Or set `QS_HTTPS_ONLY`** (`SetEnv QS_HTTPS_ONLY 1`, or
  `fastcgi_param QS_HTTPS_ONLY 1;` in each PHP location). QuickSite then also
  believes the proxy's `X-Forwarded-Proto: https`, sends every cookie it sets
  with `Secure`, and turns away any request that did not arrive over HTTPS: a
  `GET` or `HEAD` is redirected to the same address in `https`, anything else is
  refused with 403. It is off by default. Set `QS_TRUSTED_HOSTS` beside it, so the
  redirect always names your own host.

Without either, QuickSite reads such a request as plain `http`: the panel's own
calls are refused by its cross-origin check (the browser says `https`), and an
OAuth provider is sent an `http` address to return to. An install served over
plain HTTP needs neither.

**Turning `QS_HTTPS_ONLY` on, once.** It changes the cookies QuickSite sets from
then on, not the ones browsers already hold: a session opened before keeps its
cookie without `Secure` until it ends, and such a cookie still travels unencrypted
on a plain-HTTP request. After turning it on, end those sessions once by deleting
the session files in `secure/data/user-examples/sessions/`, as the account PHP runs as
(`sudo -u www-data`): everyone signs in again, over HTTPS.

**The visitor's address.** Sign-in attempts are limited per username and per
address: by default 20 failed attempts from one address in 15 minutes, whatever
usernames they try (`sign_in_failures_per_address` and `sign_in_window_minutes`, settings
of the shipped implementation of the user interface, changed in
`secure/user/settings/accounts.php`). QuickSite reads the connection's own
address, so behind a proxy have the server restore the visitor's address from
the proxy it trusts — on nginx, in the server block that runs PHP, `set_real_ip_from <the proxy's address>;` and
`real_ip_header X-Forwarded-For;` (the `real_ip` module); on Apache,
`mod_remoteip` with `RemoteIPHeader X-Forwarded-For` and
`RemoteIPTrustedProxy <the proxy's address>`. Otherwise every visitor shares the
proxy's address, and one person's failed attempts slow everyone; an install that
cannot restore the address sets `sign_in_failures_per_address` to `0`.

### First load

The first load writes no configuration: each file under `secure/management/config/` that you have not
made is read from the `.example` shipped beside it, or stands at the default that file states. To change one,
copy its `.example` to the name without `.example` and edit the copy, `cors.php` (the other sites that may call
the API from a browser) among them.

On nginx the routes are the setup script's (item
12), and while nobody is signed in the panel's entry, `/admin/`, checks from
your browser that each of them answers before it shows the first-run or sign-in
page.

A `cors.php` copied from an older example lists `POST` alone in `allowed_methods`: add `PUT`, `PATCH`
and `DELETE`, or a page of a site you allow cannot run the commands that take them.

The account files are **not** created then, because they have no subject yet:

- `secure/data/user-examples/` — the setup key and the accounts, written by the shipped implementation of the user interface when the first-run page opens and when you create your first account (the sessions follow, one per sign-in, who belongs to each project, from the first project on, and the people each account works with), so no credential ever ships in the repository.

`environment.php` is never created automatically: with no file, QuickSite runs
as `production`, which is the safe answer. Setup item 4 writes it when you
choose, and you can edit or delete it by hand at any time. `hosts.php` is never
created automatically either: with no file, the installation has one address.
Setup item 14 writes it when you give it your names, and `none` there removes it
(*Who should share an installation*, above).

Nor are the two files that settle accounts and roles: with none, the shipped
settings apply. Write one to change something, with only the keys you change:

- `secure/user/settings/accounts.php` — sessions, registration, sign-in limits, the search for somebody by their name, the programs a person may let call for them, how much one person may keep on the disk; setup items 5, 7 and 10 write it too.
- `secure/user/settings/roles.php` — what a role may run, by category of commands: each role you name there, with its whole list. `secure/user-examples/settings/roles.php.example` lists what each role grants as shipped, and says how to change it.

## Keeping QuickSite up to date

Updating is done **on the server**, with git. It is not something the admin panel
can do, and that is deliberate: applying an update rewrites the engine every
project on the installation runs on, and QuickSite has no installation-wide role
that could authorise it. The credential is filesystem access to the machine —
whoever can update the code can already edit the accounts' files, so they hold
strictly more than any role could grant. It is the same principle as the
first-run setup key.

```bash
cd /path/to/your/site
git pull
```

**Pull as the account that owns the top folder** (`ls -ld .` names it). After a setup
run as root on a clone of root's, that is root: `sudo git pull`. The account PHP runs
as owns its data folders and nothing else, so it can neither pull an update nor change
what a pull runs (`.git` and its hooks are not its own).

**If you renamed the public or the secure folder, or set a URL space, give the shipped names back first.**
Git knows QuickSite's files by those names alone: a pull says that all went well, writes what changed in a
new `public/` and a new `secure/`, and what you run stays the old version. So run setup, give `public` and
`secure` back (items 1 and 2) and `none` as the URL space (item 3), pull, then set yours again. Your sites
and the panel do not answer in between. If a pull has already made the two new folders, move them out of the
installation, give the shipped names back, then run `git checkout -- .`, which puts every file QuickSite
ships at the version pulled: copy aside first what you changed in one of them.

**Then ask** `sudo ./setup.sh check`: what the update brought is readable by PHP's
account, and nothing it may not change has become its own. If your umask closes new
files to others, the check says which; `sudo ./setup.sh` opens them to PHP's account.

With the shipped user interface, the check also names a project folder with no roster,
a deletion left without one and a project standing at both addresses. These are notes.
If the account that asks cannot look into the rosters, the check names the folder closed to
it and says nothing of the projects. Root can look into all of them.
Wait for any creation or deletion to finish before following the steps in
[Project structure](docs/PROJECT_STRUCTURE.md#a-folder-named-removing-projectid).

**Coming from a beta, once.** Where one account owns everything (`setup.sh` was never run as
root), take back what the beta's README had you do, which git counts as a change of yours,
then pull; the script comes executable from now on:

```bash
chmod -x setup.sh
git pull
```

**On a server where a beta's `setup.sh` was run as root, do not pull and do not run it there:**
it gave every file, `setup.sh` and `.git` among them, to the account PHP runs as, and root would
run what that account may have changed. Put QuickSite's own files back from a fresh clone, as root,
with PHP stopped (`php8.3-fpm` stands for whatever runs it):

```bash
systemctl stop php8.3-fpm
git clone https://github.com/Sangiovanni/quicksite.git /root/quicksite-fresh
cd /path/to/your/site
chown root: . && chmod go-w .
rm -rf .git setup.sh
cp -a /root/quicksite-fresh/.git /root/quicksite-fresh/setup.sh .
git checkout -- .
git status --short --ignored
./setup.sh
systemctl start php8.3-fpm
```

`git checkout` puts back every file QuickSite ships, as released: **copy aside first what you changed
in one of them, `secure/projects/quicksite/` above all if you kept a site in it.** `git status` then lists
what only this installation has: your settings, `secure/user/`, your projects, your own site, and files
this version no longer ships. Read the PHP among them, and delete what is not yours. If you renamed the public or the secure folder, give it
its shipped name before the checkout, and rename it again with setup.

That is the whole procedure for a git install, which is how QuickSite is meant to
be deployed. If you installed with the non-empty-directory variant above, `git
pull` works there too — it is an ordinary clone with an extra file or two of your
own.

**What it never touches.** Your own files are not in the repository, so an update
has nothing to overwrite them with: everything under
`secure/management/config/` that is yours rather than shipped (`cors.php`,
`environment.php`, `hosts.php`, `quota.php`, `console.php`,
`embed-security.php`, `import-policy.php`), `secure/user/` (your settings of the shipped
implementation of the user interface, `accounts.php` and `roles.php`, and your
own implementation when you have one), the accounts, the
sessions, who belongs to each project and the people each account works with in
`secure/data/`, your logs, and every
project you make under `secure/projects/`, with the keys of its APIs and of its
sign-in. A workflow or a panel language that you added beside the shipped ones,
under a name of its own, stays too. Git only knows tracked files, so it cannot reach any of them. What it *does*
replace is the `.example` template beside each of those configuration files,
which is the shipped documentation of the defaults and is meant to move. The two
in `secure/user-examples/settings/` are read as they stand, so what an update
gives a role applies at once, but for a role your own `roles.php` lists. Where an
update renames a category that your file names, the old name grants nothing: PHP's
error log says it each time somebody signs in.

**If you have local edits**, git will say so and stop rather than pulling over
them. Commit or stash, then pull again.

**Check what you are running** on `/admin/` — the version is shown in the panel,
and `VERSION` at the install root holds the same string.

**Finding out there is an update** is yours: compare `VERSION` with the latest
release (`git fetch` then `git log HEAD..origin/main --oneline` on a git
install). Neither the panel nor the setup scripts check for one.

> **Not installed with git?** Download the current archive from GitHub and unpack
> it over the install, keeping the files listed under *What it never touches*
> above. Take a copy of `secure/` first. A git install avoids all of this, which
> is why it is the documented path.

## Project structure

QuickSite has a strict public/private split:

- `public/` — web root. The `p/` per-project front controller, the admin UI, the `management/` API gateway and `init.php`. Nothing else — the root itself serves real files only, so it stays free for your own site. (Setup may leave a deletable `index.html` placeholder there on a fresh install. Git ignores a root `index.html`, `index.htm` or `index.php`; any other file of yours there shows as untracked, and an update leaves it alone.)
- `secure/` — backend, outside the web root. API engine, admin backend, shared `src/`, isolated `projects/` (each holding its own public files, builds, exports and backups), snippets, logs.
- `docs/`, `setup.sh`/`setup.bat`, `VERSION`, `LICENSE`, `README.md` at the repo root.

Full tree, key concepts, and folder-customization details: **[docs/PROJECT_STRUCTURE.md](docs/PROJECT_STRUCTURE.md)**.

### Folder customization

The setup scripts (`setup.sh` / `setup.bat`) handle all folder customization:

| Step | What it does | Example |
|------|-------------|--------|
| **1. Public folder** | Renames `public/` to match your vhost DocumentRoot. Updates `init.php`. | `public_html`, `www`, `www.example.com` |
| **2. Secure folder** | Renames `secure/` for obscurity, supports nesting. Updates `init.php`. | `backend`, `app`, `backends/project1` |
| **3. URL space** | Moves files into a subdirectory, adjusts `.htaccess`, `init.php`, and the nginx routes when setup installed them. Refuses an empty segment, `.`, `..` and a segment named `p`. | `mysite` → `http://domain/mysite/` |

The public folder takes a single name; the secure folder and the URL space can each be a path, and go back to one name or to none. Every step can be run again. An update needs the shipped names back first: see *Keeping QuickSite up to date*. On nginx, changing the space as root writes the routes again and reloads nginx when setup installed them (item 12); otherwise run item 12 again. On Apache, `.htaccess` changes take effect immediately.

## API overview

QuickSite exposes a single self-documenting Management API. Once installed:

```
GET /management/help              # full docs for every command, plus the live count
GET /management/help/addRoute     # docs for one command
```

One command is public — `help`. You sign in at the account door, `POST /management/account/signIn`, which is no command; every other command then requires the session it established: its cookie, plus the session token it returned (`data.token`) sent as `Authorization: Bearer`. Both are needed. A program you let call for you, an AI assistant for instance, needs neither: it has a token of its own, which counts for less than you do and which you can end at any moment. A command about a project names it in its address, `/management/p/<projectId>/<command>`, and is checked for what its caller may run **there**: as shipped, what their role there grants.

Full reference — endpoint shape, response envelope, command catalogue, auth, internals: **[docs/COMMAND_API.md](docs/COMMAND_API.md)**.

## Troubleshooting

**Styles not updating after changes?**

Browsers and CDNs cache CSS aggressively. After changing styles (via API, visual editor, or AI workflows), you may need to hard-refresh:

| Browser | Shortcut |
|---------|----------|
| Chrome / Edge / Firefox | `Ctrl + Shift + R` (Windows/Linux) or `Cmd + Shift + R` (Mac) |
| Safari | `Cmd + Option + R` |

**Using Cloudflare or another CDN?**
- Enable **Development Mode** in Cloudflare dashboard (pauses caching for 3 hours)
- Or use **Purge Cache** → "Purge Everything" after deploying style changes
- Other CDNs: check their cache purge/invalidation settings

This affects the **deployed/built site only** — the admin panel preview and visual editor always load fresh styles.

**Added a `<source>` and the browser ignores it?**

`<source>` means two different things depending on where it sits. Inside
`<picture>` a source is selected by `srcset` plus `media` or `type`, and a
plain `src` is invalid and ignored. Inside `<video>` or `<audio>` it is `src`
(with `type`) that does the work, and a source holds one or the other, never
both. The editor asks which first: inside a `<picture>`, choose **srcset** and
fill its field (its rows of pictures; its `type` is filled from their
format); a `media` that limits the source to some screens is added through
**Advanced → custom parameters**. Inside a video or an audio, choose **src**.

## Vision

QuickSite is built on a **file-based, zero-database philosophy**. It targets a specific niche: sites that don't need a database — landing pages, portfolios, documentation sites, microsites — but still deserve proper tooling for content management, translations, and deployment.

The admin panel makes it accessible to non-developers, while the API keeps it powerful for automation and integration. Read more about the project's design principles in [PHILOSOPHY.md](PHILOSOPHY.md).

## Contributing

Contributions are welcome under the AGPL-3.0 License — and not just code.

**Ways to contribute:**
- **Bug reports & feature requests** — open an [issue](https://github.com/Sangiovanni/quicksite/issues). Every report helps.
- **Security problems** — never in an issue: report them in private, as [SECURITY.md](SECURITY.md) says.
- **Translations** — improve existing translations or add new languages.
- **Workflow specs & templates** — create or improve the structured specs that power AI workflows.
- **Documentation** — if something is unclear, help us make it better.
- **Code** — fork → feature branch → pull request.

All contributions go through review for security, quality, and consistency.

**Licensing:** an outside contribution is merged only after its author and the maintainer have agreed on its licensing. There is no contributor licence agreement to sign up front: the agreement is made for each contribution, before it is merged.

## Acknowledgments

Built using a **hybrid human-AI development approach** — architecture and design decisions are human-driven, implementation assisted by GitHub Copilot (Claude). More about this workflow in [PHILOSOPHY.md](PHILOSOPHY.md).

## License

AGPL-3.0 — free to use, modify, and self-host. If you offer QuickSite as a hosted service, you must share your modifications under the same license. See [LICENSE](LICENSE).

## Support

- **Issues**: [GitHub Issues](https://github.com/Sangiovanni/quicksite/issues)
- **API Reference**: `GET /management/help` — built into every installation
- **Buy Me a Coffee**: [buymeacoffee.com/sangio](https://buymeacoffee.com/sangio)

---

Made by [Sangio](https://github.com/Sangiovanni)
