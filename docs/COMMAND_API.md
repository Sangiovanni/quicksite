# QuickSite Management API

> Reference for the Management API — the HTTP surface every QuickSite client (admin panel, CLI, external apps) talks to for developing a project.
>
> Every claim in this file was checked, one by one, against the code of release 1.0.0-beta.12.

## Endpoint

All API calls go through one entry point, in one of two forms:

```
http(s)://<your-domain>/management/<command>[/<urlParam>]                 global
http(s)://<your-domain>/management/p/<projectId>/<command>[/<urlParam>]   project-scoped
```

**Nearly every command is project-scoped and takes the second form.** The
`p/<projectId>` marker names the project the command acts on, and it is the only
thing that does: a project named in the request itself never replaces it. The commands
about backups, exports and snippets, `cloneProject` and `deleteProject` take one that
repeats the marker and refuse another (`400 project.mismatch`); any other command
ignores it. Called without a marker, a project-scoped command answers
`400 project.required`.

Fifteen commands belong to no project and take the first form: `help`,
`listProjects`, `createProject`, `importProject`, `getLanguageList`, `listSiteTemplates`, and the nine
about your own memberships (*Your own memberships*, below), whose project is a field.
None of them reads which project you have open in the admin panel.

Beside the commands, one more address answers under `/management/`: the **account
door**, `/management/account/<name>`, where a person signs in and out, registers and
manages their own account. Its names are no commands (see *Authentication*).

**Which form a command takes is part of its own spec.** Every entry of `help`'s
`commands` carries a `scope` (`project` or `global`) and an `endpoint` showing the
URL shape, beside the `category` it is granted by (*Authentication*), so a client
can read it per command rather than against this list —
`GET /management/help/addRoute` answers
`"endpoint": "/management/p/<projectId>/addRoute"`.

`public/management/index.php` answers an address of the account door there and then; any other request it authenticates, dispatches to a command handler in `<secure>/management/command/`, and answers in JSON, always the same envelope, but where the answer is a file (*Response shape*).

A URL segment is percent-decoded before a command reads it. A value that is not valid UTF-8 makes the request malformed: a segment of the address once decoded, or a key or a value of the query string or of a form-encoded body, at any depth. It is answered `400 validation.invalid_format` before any command runs, and the message names the part of the request it came in.

**A body that cannot be read runs nothing.** A request cut on its way would otherwise run its command on the defaults, where its body asked for a dry run. Every command answers `400 request.malformed_body` instead, `help` included (for a caller nobody recognizes, any other command answers its `401` first), and `errors` holds `{field: body, reason}`: `not_json` (neither whole JSON nor a form; JSON that holds bytes that are not UTF-8 too), `not_whole` (shorter than its `Content-Length`, or a form of more fields than the server reads) or `not_an_object` (JSON that names nothing: a number, a text, a yes or a no, a list with something in it). The command log keeps no record of it. An empty body, `{}`, `[]` and `null` hold no parameter, as no body does. JSON is read whatever `Content-Type` the request gives. A body too large for the server is answered `413 request.body_too_large`. Of a form in parts (an upload), the server cannot tell a field cut in its middle.

**These commands develop a project**, and a few answer what a person does about the projects they belong to, are invited to or ask to join. Anything about the installation itself, your account, or the admin panel's own state is deliberately *not* here: what is about a person alone — signing in and out, registering, the first account, a password change, an account's deletion, the search for somebody to invite, the people they work with, the project their panel edits, their stars and their menu — is answered at the account door (*Authentication* below), and the rest is served by the panel's own endpoint (`/admin/api`), so a script driving this API gets a surface that is about websites and who works on them, and nothing else. If you are looking for one of those, see *What is deliberately not a command* below.

### HTTP methods

Each command declares one HTTP method in `<secure>/management/routes.php`, which `help` reports: a read uses `GET`, and a command that deletes, removes, clears, cleans, cancels, leaves, withdraws or dismisses uses `DELETE`. A command that takes `GET` takes `HEAD` too. Any other method is answered `405 request.method_not_allowed`, its `Allow` header naming what the command takes, and the message too: nothing has run, nothing is counted, and the command log keeps no line of it. `help` refuses another method in the same way, before it reads what was sent. For every other command the refusal comes once the caller is known and the request read: one that nobody signed is still answered `401`, one whose body cannot be read `400`. It comes before anything about the project, so it says nothing of what the caller may do there. `OPTIONS` is the browser's question before a request from another origin, answered by the CORS settings.

`GET` carries parameters in the address. JSON parameters for `POST`, `PUT`, `PATCH` and `DELETE` go in the request body.

| Method | Examples |
|---|---|
| `GET` | `getStateStores` (optional `route`), `listStorageItems` and `getPrivacyStatus` (optional `lang`), `scanStorageUsage`, `getConsentStatus` |
| `DELETE` | `deleteBuild`, `deleteStorageItem`, `deleteCookiePolicy`, `deleteCollectedDatum`, `deletePrivacyPolicy`, `cancelInvitation`, `removeMember`, `clearExports`, `cleanResolverCache` |
| `POST` | `backupProject` and `exportProject` both can write a file on the server. A streamed export also uses `POST`. Fetch an already saved archive with `GET` on `downloadExport`. |

### Secret parameters

A secret is read from a request's body, never from its address: an address is written to the web server's access log, kept in a browser's history and handed on in a `Referer`. The parameters that carry one are listed in one place, `<secure>/src/functions/secretParameters.php`: `setOAuthCredentials`' `client_secret`, `setApiKey`'s `key`, and `testApiEndpoint`'s `authToken`, `headers` (an API key may travel as an extra header) and `testData` (the body of a test call, which holds a password when a sign-in endpoint is tested). A secret can also be typed in a command that takes none, in an API's `auth` or a header of an endpoint: there it is told by the name it stands under, and the same file holds those names, which the command log hides (*What is recorded, and what is stripped*) and which a stopped workflow in the panel neither keeps nor draws ([ADMIN_PANEL.md](ADMIN_PANEL.md) §8.12). A request that carries one of them in its query string is answered `400 validation.failed` before the command runs, with the message *Send `<name>` in the request body, never in the address: an address is written to the web server's access log.* and `errors: [{field: <name>, reason: in_query_string}]`; the value is repeated nowhere, and the command log keeps no record of the refusal. In the body, JSON or a form, a secret is read as any parameter is, and the command log records it as `[redacted]` whole, whatever it holds; a field that such a command does not have is counted there and left out, name and value, since a secret typed in the wrong place can be either. A command listed there reads nothing in the address after its name: a part typed there does nothing, and the command log records it as sent, never what it held. `help` marks each one `secret: true`.

## Self-documenting

The API documents itself. Once installed:

```
GET /management/help
```

returns the per-command reference — category, scope, parameters, examples, validation rules, and error codes. For a specific command:

```
GET /management/help/addRoute
```

The `help` endpoint is publicly accessible, takes no token, and is the contract for how a command behaves: what it accepts, what it answers, and how it fails. This document is a high-level map on top of it. Which commands *exist* is decided elsewhere — `<secure>/management/routes.php` is the routable allowlist, and a command is reachable whether or not `help` carries an entry for it.

## Authentication

Every command but `help` answers only someone the installation recognizes. **Who calls is asked of the installation's implementation of the user interface** on every request, before anything else of the request is read ([ARCHITECTURE.md](ARCHITECTURE.md) §3, *The user interface*): the caller is the account it recognizes, or nobody. A user id, a role or a category sent in a request is never read for it. A command from nobody answers `401 auth.unauthorized`, with one message whatever was missing or refused (no cookie, no token, another session's token, an ended session, a disabled account, an agent's token that has ended) and a `data.hint` saying where to sign in: there is nothing to refresh, so a person signs in again, and an agent (below) stops and tells the person it calls for. One case is told apart, from what was sent alone: an agent's token that was copied wrongly (below) answers `401 auth.token_miscopied`, whose message says to read it again where it is kept, with no hint. The answer carries `WWW-Authenticate: Bearer`, the scheme alone.

**What the caller may run is asked of it too**, on every call, in the project the address names. A person is granted **categories** of commands, never a command by its name, and `help` gives each command's `category`. A command the caller may not run answers `403 auth.forbidden`, and so does one sent for a project that is not theirs or does not exist: the answer does not say which. Of the commands that belong to no project, `help`, `getLanguageList`, `listSiteTemplates`, `listProjects` and the nine about your own memberships are open to anyone signed in (`help` to anyone at all), and `createProject` and `importProject` (`projects.create`) are granted as a project's are.

**The shipped implementation grants by role.** A person holds one role in each of their projects: `viewer`, `editor`, `designer`, `developer`, `admin` or `owner`, each granting, as shipped, all the one before it does and more. `projects.create` goes to everyone signed in. `help`'s `authentication.role_system` lists what each grants, the lowest first, `*` for every category of a project, so the least role a project's command takes is the first whose list holds its category. A deployer changes what a role grants in `<secure>/user/settings/roles.php` ([ARCHITECTURE.md](ARCHITECTURE.md) §3, *Roles and permissions*), a file `help` names and never reads. There is no superadmin and no custom roles.

**A program may call for a person, where the installation's implementation recognizes one**: an *agent*, with a credential of that person's own account that counts for less than they do ([ARCHITECTURE.md](ARCHITECTURE.md) §3, *An agent that calls for a person*). It runs a command when its person may at that moment and it was given it too, in the projects it is limited to; anything else answers the same `403 auth.forbidden`. No agent runs a command about who belongs to a project, whatever it was given, `listMyMemberships` and the eight others about one's own included. It has no personal snippets (*Snippet tiers*, below), and `switch_to` makes the project without selecting it: `switched_to` is `false`, and the new project, its person's, is out of its reach until it is given it. **It sends its own token, and no cookie.** The shipped implementation lets a person connect one (*Connecting an agent*, below).

The other sites that may call this API from a browser are listed in `<secure>/management/config/cors.php`, or, while there is none, in the shipped `cors.php.example` as it stands (`enabled`, `allowed_origins`, `allowed_methods`, `allowed_headers`, `expose_headers`, `max_age`, `allow_credentials`, `development_mode`): a browser call from an origin that is neither the admin panel's nor listed is refused `403 cors.origin_not_allowed` before authentication, its preflight alike. `allowed_methods` lists what a page of a listed origin may send, as shipped every method a command takes. A `cors.php` whose list holds `POST` alone keeps such a page from every command that takes `PUT`, `PATCH` or `DELETE`: add them. The refusal is the usual envelope: the message *Origin not allowed by CORS policy*, and a `data.hint` naming the file to edit. Nothing of the `Origin` header is repeated, so the answer has a body whatever the header holds.

So for a browser client of another origin, name that origin in `allowed_origins`, empty as shipped. If you shorten the methods, keep `OPTIONS`, which the preflight requests need. Every answer under `/management/` carries `Vary: Origin`, asked with an origin or without.

**A command another site's page sent is refused even when those settings did not see it.** A browser sends no `Origin` with a followed link or a picture's address, and an installation may have the settings turned off. So a command that passed them, and whose request still says it comes from a page of another origin — an `Origin` that is not the admin panel's own, `Origin: null` included, or a `Sec-Fetch-Site` of `cross-site` or `same-site` — answers `403 request.cross_site`, under any method and whoever is signed in. One whose `Origin` the settings allow goes on, unless an agent sent it: a page of another origin never calls with an agent's credential. `help` never answers it, so a link opens it from anywhere; a script of another site reads it only where the settings allow its origin. A script, another server and `curl` send neither header, and an address typed by hand says `none`: all pass. A browser sends `Sec-Fetch-Site` only to an HTTPS or a local address, so over plain HTTP to a real host such a link or picture is refused by the implementation alone, which, as shipped, recognizes nobody without the token.

### The account door

What is about a person alone is no command. Signing in and out, registering, the first account, a password change, an account's deletion, the search for somebody by their name and the list of the people one works with are answered at one address, the **account door**, by the installation's implementation of the user interface:

```
POST /management/account/<name>          a JSON object, or a form, as its body
GET  /management/account/whoAmI
GET  /management/account/accountOptions
GET  /management/account/allowance
GET  /management/account/guide
```

Every name takes POST but `whoAmI`, `accountOptions`, `allowance` and `guide`, which take GET. The answer is the envelope every command answers with (*Response shape*), JSON alone — never a page, never a redirect — with `Retry-After` when it asks the caller to wait, and `WWW-Authenticate: Bearer` on a `401`. `help` lists no operation of the door among its commands (its `authentication` entry says how to sign in): `GET /management/account/accountOptions` answers what an installation offers. A call at the door leaves no entry in the command log.

**The door's own checks come first, in a fixed order, before anything of the implementation is loaded**, so a request refused by one of them answers the same on every installation, sets no cookie and names nobody. Before them come, as for every address under `/management/`, the host it was asked at, where the installation declares its hosts ([ARCHITECTURE.md §7](ARCHITECTURE.md)), the HTTPS-only refusal, a CORS preflight and an origin the CORS settings refuse.

| Step | Refused | Answer |
|---|---|---|
| 1 | A POST a page of another origin sent: its `Origin` header names another origin than the admin panel's own (or names none, `Origin: null`), or its `Sec-Fetch-Site` says `cross-site` or `same-site`. **Whatever `cors.php` allows**: an origin listed there may call commands for a person, which also need the session's token, but the door is where a session's cookie is set. A script or another server sends neither header, and passes | `403 request.cross_site` |
| 2 | Another method than the name takes | `405 request.method_not_allowed`, with `Allow` |
| 3 | A POST that carries fields in its address (any query string); a body the server dropped; a body that is neither JSON nor a form (`application/json`, `application/x-www-form-urlencoded`, `multipart/form-data`); a value that is not UTF-8; a JSON body that is no object | `400 request.fields_in_address` (each field named in `errors`, no value repeated), `413 request.body_too_large` (no figure), `415 request.unsupported_media_type`, `400 request.invalid_utf8`, `400 request.malformed_body` |
| 4 | An address that names no operation: exactly one name after `account/`, of a command name's shape, 64 characters at most | `404 account.unknown` |

Then the user interface is asked who calls and what it offers this request. An agent that calls for a person is answered `whoAmI`, `accountOptions`, `allowance`, `guide` and `disconnect` alone: any other name, whatever it is, answers it `403 account.not_for_agents`, and a request of its that a page of another origin sent, by any method, `403 request.cross_site`. An operation receives a POST's fields from its body alone, JSON or a form, never from the address, which a web server writes to its access log; the four `GET` names read their query string. Eight names the engine answers itself, from what the user interface answered:

| Name | Fields | Answer |
|---|---|---|
| `whoAmI` (GET) | none | `200 account.recognized`, `data: {user_id, display_name, ends_in}` (`ends_in`: the seconds left before the caller stops being recognized), and `agent: {id, name}` when an agent calls for them; `401 access.not_recognized` for nobody |
| `accountOptions` (GET) | none | `200 account.options`, what the implementation offers this request: `operations` (the names it answers), `first_run` (whether the first account waits), `sign_in_elsewhere` and `account_elsewhere` (an address, or `null`), `login_chosen` (whether a person chooses their username) |
| `allowance` (GET) | none | `200 account.allowance`, `data: {storage: {total, used}, credits}`: `total`, how many bytes the caller may keep, or `null` for no limit; `used`, what counts against it, a list of `{label, amount}`, this installation's own entry first, then what other apps hold of the same total. `storage` is `null` while the implementation keeps no storage, and `credits` is always `null`. To an agent, `agent: {budget, spent, left}` too: how many changes its person gave it, how many it has made, how many are left (*An agent's number of changes*). Asking spends nothing; `401 access.not_recognized` for nobody |
| `selectProject` | `project` | `200 account.project_selected`; `403 account.project_not_yours` for a project not among the caller's, the same answer whether it exists or not; `401 access.not_recognized` for nobody |
| `starProject` | `project`, `starred` (true or false) | `200 account.star_saved`, with the caller's `stars`; otherwise as `selectProject`; `404 account.unknown` to a person and to nobody alike while the implementation keeps no stars |
| `setPreference` | `name`, `value` | `200 account.preference_saved`, with the `name` and the `value` kept and the caller's `preferences`, every one they chose then, a list of `{name, value}`; `400 request.invalid_parameters` for a name the engine does not declare or a value that name does not take; `401 access.not_recognized` for nobody; `404 account.unknown` to a person and to nobody alike while the implementation keeps no preferences |
| `disconnect` | none | for an agent alone, which ends itself: `200 account.agent_disconnected`, and from then on what it sends is nobody's, this name asked again included. `404 account.unknown` to a person, and to anybody while the implementation knows no agents; `401 access.not_recognized` for nobody |
| `guide` (GET) | none | for an agent alone, refused as `disconnect` is: `200 account.guide`, `data: {guide, session}`. `guide` is a text in Markdown, in English, that says how to work here through the commands; `session` holds the same facts for a program: `person` (`{user_id, name}`), `agent` (`{id, name}`), `families`, `projects`, `anywhere`, `ends_in`, and `changes` (`{budget, spent, left}`). `families` holds each category of commands the agent may run somewhere, once, with their names; each of `projects` is `{id, name, families, without}`: the categories it may run there, and the commands of them it may not, if any; `anywhere` names those of the commands that belong to no project. It says what each call would be answered at this moment. Asking counts as no change |

Where nobody is recognized and the request sent an agent's token copied wrongly, these names answer `401 auth.token_miscopied` in place of `401 access.not_recognized`, as a command does.

The engine declares one preference, `menu_mode`: the menu the panel draws, `simple` or `advanced`. A selected project, a star and a preference grant nothing: what the caller may run is asked of the user interface for each command.

A missing field, a field of another shape or a field a name does not take answers `400 request.invalid_parameters`, its `errors` naming the field, never its value.

Any other name is the implementation's to answer. The door hands it the name and the fields, checks the general shape of its answer, and writes the cookies the answer asks for, each with `Path=/`, `HttpOnly`, `SameSite=Lax`, `Secure` over HTTPS and no `Domain`. A name the implementation does not answer is `404 account.unknown`; a wrong answer stops that request alone, with `500 server.internal_error`, and the reason goes to the PHP error log.

### With the shipped implementation

An installation runs the shipped implementation of the user interface (`<secure>/user-examples/`) unless it has one of its own. Its credentials are a **username and a password**. The username is **assigned, never chosen**: four consonants, an underscore and six digits, drawn when the account is made and given once, to whoever made it; it signs in typed in any case. It is private: no other answer returns it, nobody else is ever shown it, and the implementation alone keeps it — the engine holds no username and no password hash. Public identity is the display name (1 to 100 characters) plus the user id; there is no email field.

It answers these names, each only while `accountOptions` lists it (otherwise `403 account.not_offered`):

| Name | Fields | Success | Refusals |
|---|---|---|---|
| `signIn` | `login`, `password` | `200 account.signed_in`, `data: {user_id, token}`; the session's cookie set | `401 account.sign_in_refused` (an unknown username, a wrong password, an account with no password and a disabled one alike); `429 account.throttled` |
| `signOut` | none | `200 account.signed_out`: this session ended, its cookie cleared | |
| `signOutEverywhere` | none | `200 account.signed_out_everywhere`: every session of the account ended | |
| `register` | `display_name`, `password` | `201 account.registered`, `data: {user_id, login}` | `403 account.registration_full`; `429 account.throttled`; the password's refusals |
| `setupKey` | none | `200 account.setup_key_written`, `data: {file}`: the setup key's file, counted from the secure folder | `409 account.first_run_over`; `500 account.setup_key_unwritable` |
| `firstRun` | `key`, `display_name`, `password` | `201 account.created`, `data: {user_id, login}` | `403 account.setup_key_wrong`; `409 account.first_run_over`; `429 account.throttled`; the password's refusals |
| `listSessions` | none | `200 account.sessions`, `data: {sessions: [{current, signed_in_at, last_used_at, browser, system}]}`: times in seconds since 1970, `browser` and `system` a name or `null`, nothing else of a session | |
| `changePassword` | `current_password`, `new_password` | `200 account.password_changed` | `403 account.password_refused`; `403 account.managed_elsewhere`; `429 account.throttled`; the password's refusals |
| `deleteAccount` | `password`, `login`; `delete_projects`, a list of projects' ids, may be left out | `200 account.deleted`, the cookie cleared, `data: {deleted_projects}` when there were some | `403 account.password_refused` (a wrong password and a wrong username alike); `409 account.sole_owner`, `data: {owned_projects, deletable_projects, blocking_projects}`; `409 account.projects_changed`, the same lists; `409 account.project_busy`, `data: {project, name}`; `403 account.managed_elsewhere`; `429 account.throttled`; `500 account.detach_failed` when a project's roster cannot be read or written, or somebody else's is in use (the account is not deleted; `data: {deleted_projects}` when projects had gone). This one and `account.project_busy` carry `set_aside` when a project could not be put back under its name |
| `findPeople` | `display_name` | `200 account.people`, `data: {matches: [{user_id, name}], count}`: every account whose whole display name is that one, in any case; none is an answer like any other | `429 account.throttled` |
| `listContacts` | none | `200 account.contacts`, `data: {contacts: [{user_id, name, added}], count, max}`: the people this account keeps, the most recently added first (`added` in UTC, ISO 8601), and the most it may keep, 200 | |
| `addContact` | `user_id`, `display_name` | `200 account.contact_added`, with the whole list as `listContacts` answers it; somebody already on it moves first, under the name given | `409 account.contacts_full`, `data: {max}`; `400 request.invalid_parameters` for the caller's own `user_id` too |
| `removeContact` | `user_id` | `200 account.contact_removed`, with the whole list alike, whether the person was on it or not | |

The password's refusals: `400 account.password_too_short` (`data.min_length`), `400 account.password_too_long` (`data.max_bytes`: 72, all bcrypt reads), `400 account.password_invalid` (a NUL character). For every name, `401 access.not_recognized` where someone must be signed in and nobody is, and `400 request.invalid_parameters` for fields that do not fit. A refusal that asks to wait carries the seconds in `data.retry_after` and in `Retry-After`, and so does the refused attempt that starts a wait. `account.managed_elsewhere` answers an account with no password here: its sessions are made by a platform that embeds QuickSite, and it cannot sign in at the door.

- **Signing in.** `POST /management/account/signIn` with `{"login": "…", "password": "…"}` answers the session's **token** in `data.token` and sets the session's cookie: `__Host-qs_session` over HTTPS (a browser takes it only from this host, over HTTPS), `qs_session` over plain HTTP. Every command but `help`, and every name of the door for someone signed in, then needs **both halves** of that session: the cookie, and the token in a header. An agent alone calls without them, by its own token (*Connecting an agent*).
  ```
  Cookie: qs_session=…
  Authorization: Bearer <token>
  ```
  A command-line client therefore needs a cookie jar (`curl -c jar -b jar`) as well as the header. Both are required on purpose. With the cookie alone, a link from another site that a visitor follows would run a command wherever their browser does not say where the request comes from (above) — it sends the cookie with that link (the cookie is `SameSite=Lax`, so not with another site's form post or script call). The token alone grants nothing: it is 64 hexadecimal characters, meaningless without the session it belongs to, and it lives exactly as long as that session. Together they say the request came from something that could read a page of this session, which another origin cannot do.
- **A session has two limits**, each a setting: a day without a request (`session_idle_minutes`, 1440) and thirty days from its sign-in (`session_lifetime_hours`, 720), however active the person is. There is no "remember me": a session survives a browser restart within those limits. A request writes the session's last use, and sends the cookie again, at most once a minute.
- **Only a sign-in makes a session.** A cookie that names no session, or a session past a limit, of an account that is gone, or ended by signing out everywhere, is nobody, and the answer clears the cookie. A disabled account's sessions are refused while it is disabled and go on once it is active again.
- **A password change** keeps the session that asked under a new id (the answer sends its cookie again) and ends every other session of the account. **Signing out everywhere** ends every session of the account, this one included. Both end every agent of theirs too, and any connection under way: it is what somebody does who fears for their account.
- **Deleting an account** asks the password and the username typed, and is refused while the account owns a project. The answer lists them, `owned_projects`, and tells two kinds apart. `deletable_projects`, each with how many people wait in it, are those nobody else is in: they may go with the account. `blocking_projects`, each with a `reason`, are to be settled first, one by one: other people are in it (`members`), so they are removed, or one of them is made the owner with `transferOwnership`; or the caller may not run `deleteProject` there (`not_allowed`). Once nothing is left to settle, the same request with `delete_projects`, the ids of every deletable project, deletes them with the account. **That list proves what the person was shown and decides nothing**: the server makes its own again, and when it is another one (a project made since, somebody who came in, an id too many or missing) it answers `409 account.projects_changed` with the new lists, nothing deleted. None goes while the files of one are in use: `409 account.project_busy`, and those already set aside come back. Should something fail once some have gone, the account stays and `deleted_projects` names them. A project deleted so goes as `deleteProject` deletes it (*A project is deleted whole or not at all*), whoever was invited or asked to join is told, and an entry of `deleted_projects` names in `survived` what the disk would not let go. The account leaves every project it belongs to, with any invitation addressed to it and any join request it filed or one filed for it, and, once it is deleted, every other account's list of the people it works with, its own list going too, and what is kept of it outside every project: its own snippets, what opens its previews, and the count of what it sent lately. Its agents end with it. The history's lines and the security trail's stay, with its user id, and with the agents that called for it (*Command history storage*); the files of its other sessions and its place in the search's count hold nothing that opens anything, and go with their own sweep. References to it *inside other people's* pending entries (who invited or sponsored whom) are kept, so a third party never loses an invitation, and render with a `null` name. There is no way to delete someone else's account: authorization in QuickSite is per project, so the way to part with a person is `removeMember`, project by project.
- **Attempts are limited**, each counted before its password is checked, so simultaneous attempts get no more than what is left: per username, 5 free, then a wait of 30 seconds doubling up to an hour, a success clearing it; and per address, `sign_in_failures_per_address` (20) failed attempts in a window of `sign_in_window_minutes` (15), whatever usernames they name, after which every attempt from that address is refused until the window ends (a success gives back its own attempt alone). A password change, a deletion and the first run count on the same limit. An IPv6 address counts by its first 64 bits. The address is the connection's own: behind a reverse proxy the server restores the visitor's address (nginx `real_ip`, Apache `mod_remoteip`), or `sign_in_failures_per_address` is set to 0. Registering is limited too: `register_per_address_per_minute` (3) attempts a minute per address, `register_per_hour` (1000) accounts an hour in all, and `max_accounts` (0, no limit) accounts in all. While the store of either limit cannot be read or written, each attempt waits 2 seconds and goes on.
- **Finding somebody** (`findPeople`) is how whoever invites or proposes a person gets their `user_id`, unless the person gives it: it searches a whole display name, never a part of one. It is offered while the `find_people` setting is on. Each person may make `find_people_limit` (30) searches in a window of `find_people_window_minutes` (60) opened by their first; every search counts, one that finds nobody included, but for a name that cannot be one, refused before it counts. Past the limit a search answers `429 account.throttled`, with the seconds left. While the store of this limit cannot be used, each search waits 2 seconds and goes on.
- **The people one works with** (`listContacts`, `addContact`, `removeContact`) are a list of the caller's own, which the panel keeps for them as they invite or propose somebody. What it can and cannot tell is under *What is deliberately not a command*.
- **Registering** is offered only while the `register` setting is on (off as shipped) and an account exists. It takes no username: the answer gives the one assigned (`data.login`), once — since nobody chooses one, there is no taken name to reveal. Registering signs nobody in.
- **The first account.** There is **no default account and no default password**. While no account exists the first run alone is offered (`accountOptions` answers `first_run` true), and every page of the panel shows the first-run page. `setupKey` writes a **setup key** to `<secure>/data/user-examples/setup-key.txt` and answers that file's place; `firstRun` takes the key with a display name and a password. Being able to read that file is the authorisation, so no command line is needed and no credential ships. A wrong key costs an attempt; the key is removed once the account is made, and the first run comes back, with a new key, only once every account is gone.
- **The settings.** The shipped values are `<secure>/user-examples/settings/accounts.php.example`; a deployer changes one in `<secure>/user/settings/accounts.php`, which returns only the keys it changes. `sign_in`, `register`, `change_password`, `delete_account`, `find_people` and `agent_tokens` (the ten names of *Connecting an agent*; off, an agent's token already given is refused too) offer each operation or not; `storage_bytes` is how much one person may keep on the disk (*Per-user resource limits*); every key is in [ARCHITECTURE.md](ARCHITECTURE.md) §3, *The shipped implementation*.
- **The sweep.** The files of the sessions the implementation already refuses are removed on one sign-in in `sweep_one_in` (10) once it is answered, where the server lets PHP answer first (PHP-FPM; a server that cannot, such as Apache's `mod_php`, never sweeps on a sign-in), and on demand with `php <secure>/tools/session-sweep.php` (add `--dry-run` to see what would go). It is a script and not a command because clearing the session store is installation-wide, and no right a person is granted reaches that far.

### Connecting an agent

A person may let a program, an AI assistant for instance, call for them: an **agent**, with a token of its own that counts for less than they do. No password is asked, and **the token never passes through the person**: they give their program a connection code, which works once, and the program comes for the token itself once they have confirmed that it is theirs. It is offered while the `agent_tokens` setting is on.

| | Who | Sends | Is answered |
|---|---|---|---|
| 1 | the person, signed in | `createAgentToken`: a name, a role, projects, the time unused after which it ends, a number of changes | a **connection code**, in this answer alone, to give to the program |
| 2 | the program, with no cookie and no token | `connectAgent` with `{"code": "…"}` | `202 account.agent_waiting`: a **number** of six digits, which it tells the person, and **`request`**, a value that proves afterwards that the same program is asking, in this answer alone |
| 3 | the person | `listAgentTokens`, then `confirmAgent` with the number their list shows | the list. **They confirm only when their program gave them that same number**, and call `refuseAgent` when it gave another, or none |
| 4 | the program | `connectAgent` with `{"code": "…", "request": "…"}` | `202 account.agent_waiting` while the person has not answered, `Retry-After` saying when to ask again; then `200 account.agent_connected` with its **token**, once: it is made at that moment, and is in no other answer |

```bash
# The program asks, with the code it was given. No jar, no Authorization header.
curl -X POST -H "Content-Type: application/json" \
     -d '{"code":"…the connection code…"}' \
     https://your-domain/management/account/connectAgent
# It tells the person data.number, waits for them to confirm, and asks again every few seconds.
curl -X POST -H "Content-Type: application/json" \
     -d '{"code":"…the connection code…","request":"…data.request from the first answer…"}' \
     https://your-domain/management/account/connectAgent
AGENT_TOKEN="…data.token, once the answer is a 200…"

# From then on: its token in the header, on every call, and no cookie.
curl -H "Authorization: Bearer $AGENT_TOKEN" https://your-domain/management/account/whoAmI
curl -H "Authorization: Bearer $AGENT_TOKEN" https://your-domain/management/account/guide
curl -H "Authorization: Bearer $AGENT_TOKEN" https://your-domain/management/listProjects
# Its work done, it ends itself.
curl -X POST -H "Authorization: Bearer $AGENT_TOKEN" https://your-domain/management/account/disconnect
```

- **Each step waits for the next one ten minutes** (`agent_connect_minutes`): the code for a program to ask with it, the request for its person, the confirmed request for the program to come for its token. Past it, nothing was made, and `reconnectAgentToken` begins again.
- **A code works once.** Whoever comes second with it is refused, before the person has answered as after the token was given, and their list says that somebody else came with it (`second`): the text that held the code was read by another. If that other one asked first, the person's own program is the one refused, and has no number to give: the person refuses then.
- **A code that nothing waits under has one answer,** `410 account.agent_code_spent`, whether it was used, ran out, was taken back or never was; and one that still waits says the same to whoever sends a `request` with it before anybody asked. Only what the value itself shows is said apart: `400 account.agent_code_miscopied` for one that was copied wrongly, `errors[0].field` naming it.
- **What the person is shown of a request** is when it came, from which address and whether that is the address they are calling from themselves, and what the program says it is (its `User-Agent`), which is information and proves nothing: anybody can write anything there. The address is the connection's own, as everywhere here: behind a proxy that does not hand it on, every agent has the proxy's.

**The person's names,** each for someone signed in. All but `listAgentTokens` change something, and each answers the list as it is then:

| Name | Fields | Success | Refusals |
|---|---|---|---|
| `listAgentTokens` | none | `200 account.agents`, the list (below) | |
| `createAgentToken` | `name` (1 to 64 characters); `role`, one below `owner`; `projects`, 1 to 50 ids of projects of theirs (`allows.projects`); `idle_minutes`, one of the times offered; `changes`, a whole number from 0, which makes an agent that only reads; `same_address`, true or false, false when it is left out | `201 account.agent_code`, `data: {id, code, ends_in}` and the list: `code` is the connection code, `ends_in` the seconds it waits | `403 account.project_not_yours`; `409 account.agents_full`, `data: {max}`: as many live or wait as may |
| `confirmAgent` | `id`, `number` | `200 account.agent_confirmed`. No token exists yet | `409 account.agent_request_changed`, with the list: that number is not, or no longer, the one of a request that waits, and nothing was confirmed; `404 account.agent_unknown` |
| `refuseAgent` | `id` | `200 account.agent_request_refused`. The program is answered `403 account.agent_refused` when it next asks. Should it have come for its token a moment before, that token is ended | `404 account.agent_unknown` |
| `revokeAgentToken` | `id` | `200 account.agent_ended`: its token is nobody's from then on | `404 account.agent_unknown` |
| `reconnectAgentToken` | `id` | `201 account.agent_code`, as `createAgentToken`: a new code for the same agent, one that has ended included. Its token is dead from that moment; its id, its name, what it was given and what it has spent stay | `404 account.agent_unknown`; `409 account.agents_full` |
| `removeAgentToken` | `id` | `200 account.agent_removed`: an agent that has ended is out of the list, before its thirty days are over. It can't be connected again, and a program that still comes with its code is answered `410 account.agent_code_spent`. What it did stays: in the history with its name, in the security trail with its id | `409 account.agent_not_ended`, with the list, for one that lives or waits, such as one connected again a moment before: nothing of it moves; `404 account.agent_unknown` |
| `setAgentBudget` | `id`, `changes` | `200 account.agent_changes_set`: true from the agent's next request (*An agent's number of changes*) | `404 account.agent_unknown` |
| `setAgentDefaults` | `idle_minutes`, `changes` | `200 account.agent_defaults_set`: what the person's next form starts from; no agent they have moves by it | |

An id that is no agent of theirs answers `404` whether somebody else has it or nobody does.

**`connectAgent`** answers anybody: it takes `code`, then `code` and `request`.

**The list** is `data: {now, agents, count, defaults, allows}`: `now`, the time of this answer; `agents`, the most recently made first; `count`, how many live or wait; `defaults`, `{idle_minutes, changes}`; `allows`, what the installation allows: `agents` (how many may live or wait), `roles`, `idle_minutes` (the times offered), `changes` (the most), `last_end_hours`, `connect_minutes`, `projects` (how many one agent may be given), `ranks` (a number for each role: a role does no more than one of a higher number) and `reads_only` (the roles that let an agent change nothing). An implementation of your own may leave the last three out: the panel then says of a role, and of that limit, nothing it was not told. Every moment is in seconds since 1970; a length of time is in the unit its name says. An agent is

| Member | Holds |
|---|---|
| `id`, `name`, `role`, `projects`, `reaches`, `idle_minutes`, `changes`, `same_address`, `made_at` | what it is and what it was given. A project the person has left since, or that is deleted, stays in `projects` and is out of its reach: `reaches` holds those that are theirs still, `null` where their projects can't be read. With none left it lives, and reaches nothing |
| `state`, `until` | `waiting` (its code, for a program), `asked` (its request, for the person), `confirmed` (for the program to come back), `connected` or `ended`; and the last second of what waits, `null` for the two others |
| `asked` | the request, until its token is made: `{at, from, says, number}`; `null` otherwise |
| `second` | `{at, from}` when somebody else came with the same code, the first time they did, or, with `same_address`, when its token was asked for from another address than the one that asked; `null` otherwise |
| `connected` | once a token was made, still when it has ended, and `null` again from a new code to its token: `{at, from, says, last_used_at, last_from, unused_end, last_end, elsewhere}`. `unused_end` is when it ends if nothing more is sent, `last_end` when it does whatever its use; `elsewhere`, `{at, from}`, the last request that came from another address than the one it connected from, or `null` |
| `ended` | `{at, by}`, `by` being `unused`, `last_end`, `person`, `itself`, `signed_out` (everywhere, or by a password change), `refused`, `no_request`, `no_answer` or `not_fetched` (one of the three steps nobody came for in time); `null` while it has not |

Each `from` and `last_from` is `{address, yours}`, `yours` saying whether this very request comes from it: an IPv6 address counts by its first 64 bits. What an agent has spent is not there: the engine counts it, and says it to the agent.

**How a token is recognized, and what ends it.** It is sent alone, as `Authorization: Bearer`, to `/management/` and nowhere else; a session's cookie beside it is not read, renewed or cleared. Its agent does what its role grants, in the projects it was given, and never more than its person may do there at that moment (*Authentication*, above; which categories an agent may be given at all is `help`'s `authentication.role_system.agents`). It ends by itself after the time unused its person chose (four hours to begin with), every request it is recognized in counting as a use, and thirty days after its connection whatever its use (`agent_token_days`), each cut to what a session lasts and counted from its own connection: signing out leaves it, and signing out everywhere ends it. It ends at once by `revokeAgentToken`, `refuseAgent` or `reconnectAgentToken`, by its own `disconnect`, when its person changes their password or signs out everywhere, and with their account. With `same_address`, it is given to the address that asked, the one its person was shown, and recognized from no other. Once it has ended, what is sent with it is answered the `401` anybody is. An agent that has ended stays in its person's list thirty days, the last fifty at most, so that a line of the history can be matched to it, unless its person removes it before (`removeAgentToken`); an id is never given twice.

Where every project answers at the panel's own host, which is the case until the installation declares hosts for them ([ARCHITECTURE.md §7](ARCHITECTURE.md)), a script that ran in a project's page would stand at the panel's origin, and could call these names with the session of whoever opened the page. What stops it is what stops every such script: no project can put a script of its own in a page ([ARCHITECTURE.md §8](ARCHITECTURE.md)).

### Looking at a page

An agent's token opens no page: a project's pages are read by their person's session, or by a pass ([ARCHITECTURE.md §7](ARCHITECTURE.md)). So an agent asks for a link, `getPreviewLink`, and opens it with a program that keeps cookies or with a browser of its own. It shows the page as it is now, unpublished ones too.

```bash
# The first page; or ?page=guides/installation, with &language=fr on a site of several languages,
# and &routeParams[slug]=oak-table for the page products/:slug.
curl -H "Authorization: Bearer $AGENT_TOKEN" https://your-domain/management/p/<projectId>/getPreviewLink
# data.url, opened at once and with no token: the redirect followed, the cookie kept.
curl -sL -c cookies.txt -b cookies.txt "…data.url…"
# From then on that cookie opens the project's other pages and files, at their own addresses.
```

| Member of `data` | Holds |
|---|---|
| `url` | the page's address, with what opens it once |
| `page`, `language` | the page and the language it is shown in |
| `opens_within` | the seconds the link waits to be opened: a minute |
| `opens_for` | the seconds the project can then be read: the fifteen minutes of a pass, or what `pass_minutes` says where the installation declares hosts ([ARCHITECTURE.md §7](ARCHITECTURE.md)), and never past the agent's own end |

- **It opens once.** The first request spends it and is answered a redirect to the same address without it, with a cookie. Opened again, or late, it opens nothing, and nothing says why.
- **It is an address to go to, not a link to click.** On an installation of one address, a link that the browser says another page led to (`Sec-Fetch-Site`) is used up and opens nothing. So open it in a new tab: a browser extension that sends a tab from the page it shows to the link is refused too, and one that opens a new tab at it is not. A program is not concerned.
- **What the cookie opens is that one project's pages and files, to read**: no other project, not even another of the agent's, no command, nothing of the panel and nothing of the visual editor.
- **It ends with the agent**, from the next page or file: disconnected, reconnected, unused for too long, taken out of the project. When a page stops opening, the agent asks for another link.
- **Whoever opens the link first reads the project.** The program that asks and the browser that opens are two, so the link is tied to neither: for its minute it is a credential. It is in this answer alone: the project's history says that the agent asked for a link and to which page, so its person sees what it looked at, and never holds the link. The agent is told to open it at once and to write it nowhere.
- **It takes nothing from the agent's number of changes**, as every read. The project's APIs do count what it opens: a page is drawn as for any visitor, so one that reads an outside API calls it each time it is opened, with the project's key.
- **It is refused** where the installation gives each project a host of its own and the project's id cannot be the name of one: `409 preview.no_address`, since the project's pages are then shown to nobody.

## Response shape

JSON command responses use one envelope for successes and refusals. Some successes stream a ZIP or return plain text as documented in `help`. Command results are assembled by `<secure>/src/classes/ApiResponse.php`; the refusals raised before dispatch, a missing `Authorization` header and a refused cross-origin call (`403 cors.origin_not_allowed`) among them, are built the same way; only a fatal error (`500 server.internal_error`) is written directly. The same `500` answers every command, `help` included, while the installation's implementation of the user interface cannot be used or answers otherwise than its contract says: the reason is in the PHP error log, never in the answer.

```json
{
    "status":  201,
    "code":    "route.created",
    "message": "Route 'contact' created successfully",
    "data":    {
        "route":     "contact",
        "segments":  ["contact"],
        "depth":     1,
        "php_file":  "templates/pages/contact/contact.php",
        "json_file": "templates/model/json/pages/contact/contact.json"
    }
}
```

| Field | Type | Notes |
|---|---|---|
| `status` | integer | HTTP-style status code (200, 201, 207, 400, 401, 403, 404, 409, 422, 500…). Mirrors the actual HTTP response code. |
| `code` | string | Stable dotted identifier (`route.created`, `validation.required`, `auth.forbidden`…). Suitable for client-side branching and i18n. |
| `message` | string | Human-readable summary, always written by the command itself — there is no per-code default, so the text describes what actually happened rather than what the code generally means. A refusal for a missing parameter names the parameter. In English: a command does not translate it (the panel's own endpoint answers in the panel's language). |
| `data` | object (optional) | Command-specific payload. Omitted when there is nothing to report, including on a fatal error. |
| `errors` | array | Every refusal carries this list, empty when there is nothing to add to the message. Each entry is an object: `field` names the parameter it is about (an entry about a file, a language or a translation key can name it in `file`, `language` or `path` instead), and `reason` says why; where it is absent, the entry's other members do (`value` with `expected` or `allowed`, a length with its limit, a `suggestion`). A refusal the user interface gives itself, at the account door or to a member command (*Project members*), gives each entry `field`, `code` and `message`. A command that did only part of its work lists what failed the same way. A success with nothing to list omits this field. |
| `cost` | object (optional) | For an agent that calls for a person, on a command that was counted: what it cost and what is left (*An agent's number of changes*). A person's answers never hold it, nor does a read's. |

A refusal carries its payload under `data` like any other response: a command's
`401 auth.unauthorized` puts its next-step advice in `data.hint` (advisory text for a human — never branch on
it), and the `403 auth.forbidden` a permission check raises names the refused
command in `data.command`. There are no envelope fields outside the six above, except in the one answer written outside the envelope's builder: a fatal error on a development install carries `debug`.

There is **no separate error envelope**. A failed call uses the same `status` / `code` / `message` triple with a non-2xx status and an error code, and carries `data` only when it has something useful to say — a `404` for an unknown command, for instance, echoes back the name that was requested. This keeps clients simple: parse once, branch on `status` or `code`.

If the envelope itself cannot be serialised — malformed UTF-8 somewhere in the payload, or a structure nested deeper than JSON encoding allows — the response becomes a `500` with code `server.internal_error` rather than the original status with an empty body. A client never receives a `2xx` whose body is missing.

The same is true of a response built with no `message` at all: it becomes a `500` with code `server.internal_error`, and the failure is logged with the file and line that produced it. This is a bug in the command rather than a state a caller can provoke, and it is reported as one instead of being filled in with generic text — an envelope that looks like an answer while describing nothing is the harder failure to notice.

### File paths in a response are relative

Whenever the envelope names a file or directory — `data.file`, `data.path`, `data.build_path`, a path interpolated into `message`, a `value` inside `errors` — it is **relative, never absolute**, and it names neither folder a deployment renames: the secure folder is written `<secure>` and the public folder `<public>`, the words `help` uses, the same on every installation. The installation's location on disk is not part of the API. What is rewritten is a path inside the installation; a path outside it is left as it is.

| Where the file lives | How it appears | Example |
|---|---|---|
| Inside the project the request targeted | Relative to that project's root | `templates/model/json/pages/home/home.json`, `public/style/style.css` |
| Elsewhere in the secure folder | `<secure>/` and the path below it, whatever the folder is named and however deep it is nested | `<secure>/projects/b4n8w2kxe`, `<secure>/snippets/core` |
| In the public folder | `<public>/` and the path below it | `<public>/admin/assets/admin.js` |
| Elsewhere in the installation | Relative to the installation root | `VERSION` |
| The project root or installation root itself | A single dot | `.` |
| The secure or the public folder itself | Its placeholder alone | `<secure>`, `<public>` |

A rewritten path always uses `/` as its separator, on every platform. Each folder is recognized under the spelling the installation was configured with and under the one the filesystem resolves, so an installation reached through a link (a `current` folder pointing at a release) answers the same paths. A path the **caller** supplied is left exactly as given, separators included, since it discloses nothing the caller did not already have.

The rule applies to the whole envelope, not just to fields that look like paths: `data` at any depth (values *and* keys, so a payload keyed by filename is covered), `errors`, and the `message` string, which often interpolates a path into a sentence. It applies identically however a command's result leaves the engine — over HTTP, through the admin panel's internal relay, or through `CommandRunner`.

The relative form is the same in development and production. Only *diagnostic* detail varies by environment: an uncaught exception's message and a fatal's file/line appear in a response body, under `debug` and as the server holds them (absolute), only when the install runs in development (`<secure>/management/config/environment.php` says so, or an `ENVIRONMENT` constant the bootstrap defines, which wins), and go to the PHP error log otherwise.

### Partial success (`207`)

A command that acts on a **set** — clearing a folder of export archives, sweeping orphaned translation files — can finish with some members done and some refused. Those commands answer `207` with the code `operation.partial_success`:

```json
{
    "status":  207,
    "code":    "operation.partial_success",
    "message": "4 of 5 export file(s) deleted; 1 could not be removed",
    "data":    { "deleted_count": 4, "deleted_files": ["…"], "failed_count": 1, "failed_files": ["…"], "freed_space": "…" },
    "errors":  [ { "file": "…", "reason": "delete_failed" } ]
}
```

The work that succeeded is real and is not rolled back. `errors` names every member that did not complete. When **nothing** in the set succeeded, `clearExports` answers `500 server.delete_failed` instead — a total failure is not a partial success (for `deleteMedia` and `cleanOrphanTranslations`, see below).

`207` is a 2xx, so a client testing only "was this a 2xx" will read it as success. **Branch on `code`, or on `errors`, whenever a command can act on more than one thing.** Commands that use it: `clearExports`, `cleanOrphanTranslations`, `deleteMedia` (whose total failure is a `400 operation.failed`, or a `500 server.file_delete_failed` when the server could delete none of the files).

`cleanOrphanTranslations` is the exception: it reports the same `operation.partial_success` code with `errors` populated, but keeps `status: 200`, even when no file could be removed, because it runs as one phase of a longer chain that stops on a non-2xx.

### A folder the server closed (`500 server.data_folder_closed`)

QuickSite writes in a few folders of the secure folder ([PROJECT_STRUCTURE.md](PROJECT_STRUCTURE.md), *Who writes each folder*). When the account PHP runs as cannot use one that a command needs, the command is refused before it begins, so nothing is left half done:

```json
{
    "status":  500,
    "code":    "server.data_folder_closed",
    "message": "The server does not let QuickSite use its folder <secure>/logs/, which this needs: nothing was done. Whoever runs the server repairs it with QuickSite's setup script, setup.sh.",
    "data":    { "folders": ["<secure>/logs/"] },
    "errors":  []
}
```

| Folder | The commands refused while it is closed |
|---|---|
| `logs/` | every command that is not a read: each writes its line of the history; and `getCommandHistory`, when the folder cannot even be searched |
| `cache/` | every command that is not a read, whether or not a write rate is set |
| the project's own folder | the ones that write in it: an export when it is kept (`save`), not when it is sent |
| `projects/` | the ones that make a project or delete one; and, when it cannot even be searched, every command about a project and `listProjects` |
| `tmp/` | every command that changes a project: the lock it holds is there (*Two changes at the same moment*, below); `build`; and `getPreviewLink`, whose link is kept there until it is opened |
| `snippets/custom/` | `createSnippet` and `deleteSnippet`, for a personal snippet; and, when your own library in it cannot even be searched, `listSnippets`, `createSnippet` and `duplicateSnippet`, and any command given the id of a snippet found nowhere else |

Every other command goes on. A file of the project's keys that cannot be read is told the same way: `setApiKey`, `setOAuthCredentials`, a test of an endpoint that takes a key, a `build` whose pages use the keys and an export asked for its secrets answer this error, its folder `data/` named. So do every `build` and every `exportProject` while a project's `data/` itself cannot be searched: what they carry away would be without it. The lists, and `deleteApi`, say it in a field of their own (`keys_unreadable`: *API endpoints* and *Authentication* below). At the account door `selectProject` and `starProject` answer this error too, when `projects/` cannot be searched. PHP's error log gets one line a request, which names each closed folder and the command that repairs it (`sudo ./setup.sh`). The installation's folders are looked at once the caller is recognized, the project's own once they may run the command there: nobody signed in reads the usual `401`, and somebody who may not run a command in a project reads the same answer whether or not the project exists. On Windows no command is refused beforehand: the log alone says it, and one that meets a file of keys it cannot read answers `500 server.file_read_failed`. `data/` is not in the table: with it closed nobody can be recognized, and every request, `help` too, gets the `500 server.internal_error` of a request that died; the log names the file and the repair.

The starter project QuickSite ships, `quicksite`, is closed by design on a Linux server set up as root: a command that would write in it answers `409 project.starter_read_only`.

### Two changes at the same moment (`409 project.being_changed`)

Two commands that change one project are made one after the other. The second waits for the first, a few hundredths of a second as a rule, then works on what that one wrote: every edit answered as saved is there, whether two people sent them, a person and an AI session, or one session that sends several at once. Two projects never wait for one another, and a read does not wait for an edit: a file is replaced whole, so a read finds the one from before the change or the one after, never a part. It waits for one thing, the few milliseconds in which a restore puts the restored files in place. A restore that was cut short then is undone by whoever comes next; while another program keeps its files from being put back, every request of the project is answered `503 project.restore_unfinished`, with `Retry-After`, rather than half a project.

A restore and a copy never overlap. `build`, `exportProject`, `backupProject` and `cloneProject` go on beside the project's edits, and beside one another, but not beside a restore: each of them waits for the restore that is at work, and a restore waits for those being made. So a copy is the project from before the restore or from after it, never files of both.

A wait has an end. After ten seconds the command is refused before it begins. Nothing was changed, and the write rate does not count it: send it again. Somebody who loses the right to the command while it waits, removed from the project for one, or an agent ended meanwhile, is answered `403 auth.forbidden`, and nothing is changed either.

```
HTTP/1.1 409 Conflict
Retry-After: 10
```

```json
{
    "status":  409,
    "code":    "project.being_changed",
    "message": "Another change to this project was still being saved after 10 seconds, so this one was not made: nothing was changed. Try again in a moment.",
    "data":    { "retry_after": 10, "busy_with": "change" },
    "errors":  []
}
```

`busy_with` says what was still at work: `change`, another change; `restore`, a restore; and, to a restore, `copy`, a backup, a clone, an export or a build, or `read`, a page or a command that was still reading the project after five seconds (`retry_after` is then 5). The message says it in words.

Only a long change, the restore of a large project, makes others wait that long, and each of them keeps one of the server's PHP processes while it waits. A few commands don't wait for a change, and no change waits for them: `build`, `exportProject`, `backupProject` and `cloneProject`, which read the project as it stands and write elsewhere (a backup waits at its end alone, to remove an older one; when it has to wait for that, it leaves the older one for the next time and names it in `prune_failed`); `deleteBuild` and `clearExports`; `testApiEndpoint` and `getRepeatEntry`, which ask another server; `cleanResolverCache` and `clearCommandHistory`; `deleteProject`; and the member commands. `uploadMedia` waits once its file is there. A lock the server cannot hold at all answers `500 server.lock_failed`, with nothing changed.

This is about commands sent at the same moment. An edit made from a page that somebody else has changed since it was opened is sent later: it is saved over theirs.

## Command catalogue

The 160 commands fall into the groups below. Use `GET /management/help` for the full per-command spec. Each entry has a `parameters` object (empty when the command takes none), and a `default` appears only for a literal value of the parameter’s declared type. Descriptions state conditional requirements and defaults computed at runtime. Expected HTTP outcomes appear beside each example alternative. The success response includes alternate success outcomes, while error responses list refusals.

> **AI is browser-direct (BYOK).** There is no `callAi` / `testAiKey` / `detectProvider` / `listAiProviders` server command — the admin panel calls AI providers directly from the browser using credentials stored in `aiConnectionsV3` (sessionStorage, or localStorage once the AI connections page's option to keep cloud keys after the browser closes is on). The server's part is serving workflow specs (the admin panel's own `/admin/api`) and running commands.

Each row enumerates the commands in that group — comma-separated — followed by what the group covers. The command names come from `<secure>/management/routes.php`, which decides what is routed; the groups are this document's own, and are not the categories a command is granted by (*Authentication*), which `help` gives for each. Every routed command appears in exactly one row, so if a command isn't in the table, it isn't routed.

| Group | Commands & detail |
|---|---|
| **Meta** | `help` — self-documenting endpoint, callable without authentication. `listSiteTemplates` lists the site templates as the panel offers them (the visual editor's picker, the Dashboard's *New Project*), their kinds, and the fields a run of one may ask for, with their labels, their help and their checks. It is an authenticated global GET and can be called without a project. Signing in and out, registering, changing your password and deleting your account are **not** commands: they are answered at the account door — see *Authentication* above. |
| **Pages** | `listPages`, `createAlias`, `deleteAlias`, `listAliases`, `editFavicon`, `editTitle` — page metadata, title, favicon, alias routes. An alias and a page cannot have one address: `createAlias` refuses a page's, and what makes a page (`addRoute`, `generateCookiePolicy`, `generatePrivacyPolicy`) an alias's (`409`). No alias is named `/`, the first page's address (`409`). A new alias cannot start with a language the router takes off on a multilingual page (`409`) or contain an empty segment (`400`). When you create an alias, only a redirect may point at another alias. An internal alias leads straight to a page. A target `/` is stored as `/home`, and refused like any target that is not there in a project with no `home` route (`400`). `editFavicon` stores a **pointer**: it writes the chosen file's path into the project config and copies nothing, so choosing a favicon neither duplicates the image nor leaves timestamped backups behind. Any favicon-capable image already in `assets/images/` may be chosen — `ico`, `png`, `svg`, `gif`, `jpg`, `jpeg`, `webp`, `avif` — and passing `null` clears the choice, returning the site to its default. Exactly one file is the favicon, so choosing another replaces it. Renaming the chosen file follows the pointer and deleting it clears the pointer, so the setting cannot outlive the file it names. Because a build copies the project config verbatim, the choice travels into a built site with no extra step. |
| **Routes & sitemap** | `addRoute`, `deleteRoute`, `getRoutes`, `getSiteMap`, `setSiteMapConfig`, `setRouteLayout`, `analyzeReachability` — URL routing tree CRUD, sitemap export, dead-route audit. `getSiteMap` is **read-only**; `setSiteMapConfig` owns the two sitemap writes (the excluded-routes / custom-URLs sidecar, and publishing the project's own `public/sitemap.txt`) and needs `route.write`, because both decide what the published sitemap contains. `getSiteMap` URLs are absolute: a `baseUrl` parameter wins when it parses as a URL (one that does not is ignored, not refused); otherwise the deployment's `QS_PUBLIC_BASE_URL` env var, else the project's own `/p/<projectId>/` URL on the install, on the project's own host where the installation declares its hosts ([ARCHITECTURE.md §7](ARCHITECTURE.md)). `setRouteResolver` is under "Server-side data resolvers" below since the route layer just hosts the resolver config. |
| **A page, for an agent** | `getPreviewLink` — a link that opens a page of the project once, for an agent, whose token opens none. A person signed in is refused it (`403 preview.agents_only`): their session opens the page itself. See *Looking at a page*, above. |
| **Link previews** | `getSocialPreview`, `setSocialPreview` — what the card a shared link of the site gets is drawn from: the description, Open Graph and X tags every page writes in its head (`ARCHITECTURE.md` §6.4). `setSocialPreview` (`route.write`, beside `setSiteMapConfig`) writes the site's values (a picture from Media, never SVG; the card type, large or small; an X account; a theme colour; a territory per language, for `og:locale`, one of that language's territories as `getSocialPreview` answers them in `territories`: the regions where Unicode CLDR has the language, a language with none chosen announcing its usual one) or one page's (a picture, a card type, and its description in one language, the translation key `page.descriptions.<route>`, at most 500 characters); a value sent empty is removed, an unknown field is refused. `getSocialPreview` (`content.read`) answers the values, each project language's territories (its usual one and the list it may be given), each page's tags per language as a served page writes them, the warnings per platform (a picture under a platform's minimum or recommended size, a file over its limit or in a format it does not show, a title or a description past what it shows) and the platform table those come from, each figure with its source and the date it was read (the picture's sizes, shape, file size and formats, whether a picture that misses one is still shown small, the texts' lengths, and the lines a computer and a phone show). A warning never refuses. |
| **Structure** | `getStructure`, `getRepeatEntry`, `editStructure`, `addNode`, `addComplexElement`, `addComponentToNode`, `editComponentToNode`, `editNode`, `moveNode`, `deleteNode`, `duplicateNode` — edit nodes inside a page tree. Every insert next to or into a node follows one rule: before or after a node, or inside it as its first child — and, for `moveNode` and `addNode`, `inside-end`, its last child. A node that cannot hold children (a text node, a component call, or a void element such as `img`) is refused as the target of an insert inside it, by every inserting command the same way: `400 operation.failed`. A new structure starts empty (`[]`), and one left empty stays so, a component too: its first element is put inside a plain `<div>`, which goes with its last. A new project's 404 page starts with its message. `addComponentToNode` and `editComponentToNode` take the same names in `data`: a variable of the component, with its `$` or without it, and what a choice of its is read from. Any other is refused by both, and nothing is written (`400 validation.failed`, reason `unknown_variable`). `addComplexElement` gives a translation key the element names a starting text, in every file the project's pages read, where the key has none. It refuses a password field placed in a form whose own `method` is `GET`, which would write it in the page's address, and its `form-scaffold` refuses a password field with the method `GET` or sent by a `GET` submit, and a `submitMethod` outside `POST`, `GET`, `PUT`, `PATCH`, `DELETE` (`400 complex_element.build_failed`). `getRepeatEntry` changes nothing: it answers one entry of a list the page can repeat an element over, each field with its value, and is granted with the commands that place those values ([What an entry holds](#what-an-entry-holds)). |
| **Components** | `listComponents`, `getComponent`, `findComponentUsages`, `renameComponent`, `deleteComponent`, `duplicateComponent` — reusable component definitions (NOT the in-tree snippet shortcuts below). When rendered, a node with a `component` field fills the referenced component's slots from its `data` object. A component's slots — the `{{name}}` placeholders it leaves open — are read one way by every command that lists or fills them (`listComponents`, `getComponent`, `addComponentToNode`, `editComponentToNode` and `insertSnippet`), whether the component is stored as one node or a list of nodes: a slot in a translatable attribute or a text is a text slot (its value is a translation key), one in another attribute a `param`, and one passed into a nested component call takes the type that component gives it. `listComponents` also answers `removal_order`: every component's name, each after every component that uses it, the order in which `deleteComponent` can delete them one by one. Components that use each other in a circle come last, with those only they use, and are refused until the circle is broken. Remove placements in page repeats before using this order. The command refuses while another component or a page repeat references the target, even for an empty collection. Other page, menu and footer references give a warning. It is the one command that deletes a component: an empty structure sent to `editStructure` leaves an empty component. |
| **Translations** | `getTranslation`, `getTranslations`, `getTranslationKeys`, `setTranslationKeys`, `deleteTranslationKeys`, `cleanOrphanTranslations`, `validateTranslations`, `getUnusedTranslationKeys`, `analyzeTranslations`, `importStructureTranslations` — translation keys per language; audits + structure-aware bulk operations. The four audits (`getTranslationKeys`, `validateTranslations`, `getUnusedTranslationKeys`, `analyzeTranslations`) share one answer to which keys a site uses, and `deleteNode` removes only a key nothing else on the site uses ([ARCHITECTURE.md §5](ARCHITECTURE.md)). `deleteTranslationKeys` returns 200 when all requested keys are already absent, with an empty `deleted` list and the requested keys in `not_found`. `setTranslationKeys` in replace mode drops the same words from `default.json` where a write in that language is copied there. `keep` protects the named groups in both files. A value that is neither a text, a number nor a group is left out and what its key holds stays, in replace mode too: the answer names each in `left_out`, a field that is there only then. |
| **Languages** | `getLangList`, `getLanguageList`, `addLang`, `deleteLang`, `setDefaultLang`, `checkStructureMulti` — site language config (add/remove, default); `getLanguageList` reads the installation's language list, every language a project may add, and needs no project. A site with two or more languages is multilingual, an address per language: adding the second language carries `default.json`'s words into the default language's file, and removing down to one carries them back (the words the site showed win; a word-versus-group clash refuses with nothing changed). On a one-language site `setDefaultLang` changes the site's one language. |
| **Media** | `uploadMedia`, `listMedia`, `editMedia`, `deleteMedia` — upload, list, delete files in the project's own `public/assets/{images,font,audio,videos}/`, with metadata (alt text, dimensions). The folder is called `assets/` so links to these files keep their addresses. `listMedia` returns the files by category in `data.media`. `uploadMedia` takes its file one way of three: a multipart upload, an HTTPS `url` it downloads with a 30-second limit per transfer, including each redirect hop (private and reserved addresses refused unless the installation's environment is `development`; the address's certificate always checked, against the list `php.ini` names in `curl.cainfo` or `openssl.cafile`, else the system's own), or `templatePhoto`, the name of a photo QuickSite ships for its site templates, copied from `<secure>/admin/workflows/templates/photos/` with no network. A template photo takes a bare lowercase `.webp`, `.jpg`, `.jpeg`, `.png`, `.avif` or `.svg` filename of up to 100 characters. The same photo under that name in the project is reused. For SVG, reuse compares the sanitized shipped SVG with the stored file. A new or reused SVG returns `mime_type` as `image/svg+xml` and omits `dimensions`. An upload is checked twice: its extension must be one the taxonomy knows (which is what decides its category), and its server-detected type must belong to that category. `listMedia` also reports which file is the site favicon, so a caller can show the current choice without a second request. Every command that writes media answers `500 server.file_write_failed` when the media list (the metadata), or the favicon setting that names the image, cannot be saved: `uploadMedia` does not keep the file, `editMedia` takes the whole edit back (the file keeps its name), and `deleteMedia`, whose files are already gone, names what was not saved in `data.not_saved` (`media_list`, `favicon` or both). `deleteMedia` answers `500 server.file_delete_failed` when every requested file exists and the server fails to delete each one. A batch that deletes only some files answers `207 operation.partial_success`. A size cap's refusal is answered as itself. If MIME detection misses a `.svg` upload, the file can qualify as `image/svg+xml` through an XML check for an SVG root in the SVG namespace. Every file stored as `.svg` is sanitized, and refused (`400 validation.invalid_file`) when it cannot be; what a drawing keeps is in [ARCHITECTURE.md §8](ARCHITECTURE.md). Where PHP has no DOM extension no drawing can be cleaned, and none is kept: `500 server.missing_extension`, which says nothing of the drawing. |
| **Styles** | `getStyles`, `editStyles`, `listStyleRules`, `getStyleRule`, `setStyleRule`, `deleteStyleRule` — `style.css` blocks + scoped CSS rule management. `editStyles` keeps the current palette, including variables written by `setRootVariables`, when a nonempty sheet supplies no theme variables. Set `preservePalette` to false for an exact replacement. The response reports `palette_preserved`. Empty content empties the sheet. `setStyleRule` accepts a nonempty `removeProperties` list with `styles` omitted. |
| **CSS variables** | `getRootVariables`, `setRootVariables`, `setThemeMode` — the `:root` custom properties the color picker reads and writes, and `setThemeMode`, which turns the site's light and dark theme mode on or off and sets its default and whether visitors get a switch. |
| **Animations** | `listKeyframes`, `getKeyframes`, `setKeyframes`, `deleteKeyframes`, `getAnimatedSelectors` — named keyframes + per-element animation bindings. |
| **Builds** | `build`, `getBuild`, `deleteBuild`, `downloadBuild` — compile a project to a self-contained deliverable under its own `qs_build/<name>/`, then inspect / download / delete it. Putting it on a server is the deployer's own act: the archive's `README.txt` says how. A failed write of that file or `nginx_routes.conf` stops the build with `500 server.file_write_failed`. **A build lives outside the project's `public/`**, which is the only directory `/p/<projectId>/` serves — so no URL reaches a build, and `downloadBuild` is the only way to fetch one. It archives the folder on demand and streams it, so the download carries the same authentication as every other command and nothing stale is kept on disk, a transfer the client cuts included. A build that holds the project's real keys downloads, and deletes, only for someone who may set each kind it holds (`setOAuthCredentials`, `setApiKey`). It is judged by what it holds, a key written into its files by hand included, and a download once more by the finished archive. **A project holds at most one build**: `build` answers `409 conflict.already_exists` while one exists rather than overwriting it, and its response names `downloadBuild` and `deleteBuild` as the way forward, or tells someone who may use neither who to ask. A build that fails — a fatal error included — removes its own partial directory. Its `build_manifest.json`, the mark of a complete build, is written only once the build has passed its last check (its size, the storage quota, whether it can serve) and taken off first when a build is abandoned, so should the removal fail too, what is left has none, and `getBuild` reports `complete: false` — an incomplete build can be deleted, but not downloaded. A manifest that cannot be written ends the build like any failure (`500 server.file_write_failed`). The manifest names nothing of the installation that made the build. `getBuild`, `deleteBuild` and `downloadBuild` therefore take **no parameters at all**. `build` copies a project's `style/` and `assets/` through a **publish allowlist**, so a file existing inside a project and a file being published to a web-served directory are two separate decisions — anything not publishable is left out of the build and reported in the response. Each SVG is published as the sanitizer of an upload leaves it, however it came into the project; one that cannot be cleaned is left out and reported the same way. The permitted extensions are configurable in `<secure>/management/config/import-policy.php` (see *Archive import limits* below). **A build that cannot serve is not reported as a success**: before answering, `build` walks the finished tree along the request path — the file its `.htaccess` funnels to, that file's parameters, `config.php` and `routes.php`, the runtime the compiled pages require, the menu and footer, every compiled route's page at the exact path routing will compute for it, and the 404 — and answers `500 server.internal_error` with `data.problems` naming what is missing, discarding the partial. The site it emits carries the project's REAL id, so a built site and the same project at `/p/<projectId>/` share one browser-storage namespace. **A build carries a project's real keys only when asked** — `include_secrets`, for its OAuth client secrets and its APIs' keys together. Somebody who may set neither kind may not send it, nor may somebody who may set one kind while the project holds build keys of the other: `403 auth.forbidden`, whose `data.kinds` then names it. What goes in is of the kinds the caller may set, whatever somebody else saves while the build is made; an export follows the same rule. Without `include_secrets` a placeholder stands for each, which the deployed site reads as not set; a provider's client id goes in as it is. Whoever deploys writes the real one in its place on the server, or sets the variable the build's `README.txt` names. An API's, `QS_API_<API>_KEY`, holds the address its key is for, a space, then the key, as one value (`https://api.example.com the-key`); the README gives its line for Apache and for nginx, quotes included. Written otherwise, nothing is sent and the error log says the form; set for another server, it is not used (see [ADMIN_PANEL.md §9.16](ADMIN_PANEL.md)). `build_manifest.json` records which kinds of **real key** the build carries (`secrets_included`: `oauth`, `api`, or none; a manifest without it is read as carrying both), what the deployed site's sign-in has and lacks (`oauth`: the providers it carries — only those the project's sign-in routes use — with their build keys, never the preview keys; those with no build keys; those whose secret it left out; those the installation no longer offers; and whether a sign-in route that takes its provider from the address finds no provider with build keys), and the same of the APIs its pages call with a key (`api_keys`: those APIs, `apis`; those with no build key, `missing`; those whose key is for another address, which is not carried, `other_address`; those whose key it left out, `left_out`; those whose address takes none in production, `unsendable`). `getBuild` reports them, `secrets_included` with the kind of a key written into the build's files by hand as well, `api_keys` to somebody who may read the project's APIs alone — the first changes what the deliverable is (a credential, not just a website) and the moment it matters is the download, long after `build`'s own response is gone. |
| **Projects** | `listProjects`, `createProject`, `cloneProject`, `renameProject`, `deleteProject` — per-project CRUD under `<secure>/projects/`. A clone updates the project id in the Cookies page’s generated key cells. No project is privileged, so none of these decides what a domain serves: that is a web-server mapping (see ARCHITECTURE.md). **A project has an id and a name.** The id is drawn when the project is made — by `createProject`, `cloneProject` and `importProject` alike, never taken from the request — and every one of them answers it as `data.project`: nine characters, a lowercase letter first, then lowercase letters and the digits 2 to 9, never `i`, `l` or `o`. It is the project's folder, its `/p/<projectId>/` address and the marker every project-scoped command takes, and it never changes. The name is the `name` parameter of the three: free text of 1 to 60 characters, no control character, stored in the project's `config/project.json` and answered as `data.name`; two projects may share one. A clone defaults to its source's name, an import to the archive's. Cloning takes `project.data` in the source and, a clone being a new project, the right to create one. A clone copies its source as it is except its backups, its build, its saved exports and its keys, with any other file of its `data/` named for a kind of key (a copy somebody kept, `api-keys.old.json`): `data.oauth_keys_not_copied` names the providers whose keys must be created again, and `data.api_keys_not_copied` the APIs whose keys must be entered again; either is `null` when that file of keys could not be read, which `keys_unreadable` says. `renameProject` (`project.ownership`: as shipped, the owner's alone) changes the name and nothing else — not the id, not the address, not the site's own `site.name` text. `deleteProject` (`project.delete`: as shipped, the owner's alone) deletes a project whole or not at all: while one of its files is in use it answers `409 project.busy` and nothing has changed (*A project is deleted whole or not at all*, below). `listProjects` is membership-filtered: it returns only the caller's projects, each with its id (`project`) and its `name` (its id when it has none), sorted by name then id (no all-projects view); the caller's role in each is `listMyMemberships`' to say. **Your storage total is not a command either**: "how much disk do my projects use" is a fact about an *account*, so it is served at `GET /admin/api/space-usage` (add `?refresh=1` to force a re-walk). It answers an owner-wide total, a category breakdown, and one row per project, aggregated across the projects the caller owns and no other, so it can only ever describe projects you own; the total also counts your personal snippets, which live outside every project, so owning nothing returns zero for every project. Names of backups and exports are never returned, only sizes and counts. **Only `switch_to`, on the three commands that make a project, sets which project you are editing, and for its maker alone.** That pointer is the person's own, kept for them by the user interface and written at the account door's `selectProject` (per-user, a project among the caller's only; *The account door*), and it is the only project pointer there is: what a production domain serves is decided by the web server, so no command can publish a project at a domain root either (see [ARCHITECTURE.md §7](ARCHITECTURE.md)). Every command names the project it acts on in the URL marker instead. `switch_to`, on `createProject`, `cloneProject` and `importProject`, makes the new project the one its maker edits, and changes nobody else's. See [ARCHITECTURE.md §7](ARCHITECTURE.md). |
| **Project members** | `listMembers`, `getProjectRoster`, `inviteMember`, `cancelInvitation`, `changeMemberRole`, `removeMember`, `transferOwnership`, `approveJoinRequest`, `denyJoinRequest`, `proposeMember`, `setJoinPolicy` — who belongs to the project. **The installation's user interface answers each of them whole** (see ARCHITECTURE.md §3, *Who belongs to a project*): the command checks its fields, hands them on and sends that answer as its own. The rules, the data and the codes given here are the shipped implementation's, on a consent model: `getProjectRoster` (`project.roster`, which every shipped role grants) is the reduced roster — active members only (`{user_id, name, role, is_owner, may}`, the highest role first), no pending queue, so any member can see who is on the project with them; the full `listMembers` (roster + pending invitations/requests) is in `project.members`, the category of every command here that names no other, which as shipped an admin and the owner hold (`transferOwnership` is in `project.ownership`, the owner's alone as shipped). These two reads answer `join_policy` too, and `roles`, the roles the caller may choose among, each list the highest first: `grant` (to give), `propose` (to propose somebody for), `keep` (what an owner may keep once the project is another's) and `former` (the one of `keep` kept when none is named). On each row, of somebody who belongs or who waits, `may` names the member commands whose rule of rank the caller passes for that person: what a page may offer, never a permission, since each command is asked about and checks again. `start` (how many rows to skip) and `limit` (the most to answer) cut each list; the counts stay the whole lists'. Whoever holds `project.members` *invites* an existing account (by `user_id`, found with the account door's `findPeople` or given by the person — see *Authentication*) and membership materializes only when the invitee accepts. Incoming join requests and member proposals are adjudicated with `approveJoinRequest` (a self-request joins immediately, and the requester's inbox shows an approved notice, with the role given, until they dismiss it; a sponsored proposal converts into a real invitation carried by the approver's rank, `sponsored_by` kept — the approver may name the `role` to grant, defaulting to the requested/proposed one, so approval and role assignment are one atomic, rank-checked step) and `denyJoinRequest` (mandatory `note` — a refusal always carries its reason; a denied self-request leaves a dismissable `refused` notice; a denied proposal leaves whoever made it a `proposal_refused` notice with the person proposed and the reason, unless they refused it themselves or have left the project, and tells the never-engaged target nothing). `proposeMember` (`project.propose`, which every shipped role grants) is the sponsor lane: a member vouches an outsider with a mandatory note, at a role no higher than the sponsor's own rank; nothing is granted and the person is told nothing until validation. `setJoinPolicy` (`project.settings`, as shipped the same two roles; `open`/`closed`, default closed) gates only the self-service request door — proposals always reach the queue, and closing never purges pending requests. Rank rules throughout: you can only offer, change to, cancel, approve, deny, or remove roles of strictly lower rank than your own (nobody can veto what they could not grant); `cancelInvitation` withdraws invites only (requests are adjudicated, never silently cancelled); the owner's role is immutable except via `transferOwnership` (owner-only, member-only target, `confirm: true`, departing owner keeps `old_owner_role` — default `admin`). A member whose role someone else changes — with `changeMemberRole`, or as a transfer's new owner — is told by a role notice in their inbox (the project, the role they were last told of, the new one and who changed it) until they dismiss it; the one who makes a change is never told of it. A notice is part of the change it tells of: both are written, or neither. Members are referenced as `{user_id, name}` — the public display name and the opaque id; the private login username never appears. All are project-scoped on the URL marker (`/management/p/<projectId>/…`) and ignore any project named in the body. **Where the user interface keeps no members**, each of the eleven answers `404 memberships.not_kept` to whoever the permission check lets through, whatever was sent. |
| **Your own memberships** | `listMyMemberships`, `listMyInvitations`, `listMyProposals`, `acceptInvitation`, `declineInvitation`, `leaveProject`, `requestToJoin`, `withdrawRequest`, `dismissNotice` — what a person does about their own side of the projects. Global, and open to anyone signed in (`memberships.own`): they carry no marker, since whoever is invited or asks belongs to no project yet, and the project is a field, `project`, taken with or without the `#` it is shown with. **The installation's user interface answers each of them whole**, as it does the member commands above; the rules and the codes given here are the shipped implementation's, and each acts on what is the caller's own. `listMyMemberships` answers `memberships` (each project of the caller's, `{project, role, is_owner, since}`), `counts` (`memberships`, `invitations`, `requests`, `notices`, and `to_decide`, the people who wait in the projects where the caller may read who does) and `to_decide`, those projects, each with how many. `listMyInvitations` answers the invitations the caller may accept or decline, their own requests to join, and their notices: `refused`, `removed` and `deleted`, with the reason when one was given; `approved`, with the role given; `role_changed`, with the role they were last told of, the new one and who changed it; `proposal_refused`, with the person they had proposed and the reason, one for each person. `listMyProposals` answers the proposals of theirs that wait, for validation (`pending_validation`) or for the person's answer (`awaiting_answer`). A project's name is said of a project the caller does not belong to, as they may know it (a request's is the id they typed); of their own projects the id alone is said, and `listProjects` has the names. `acceptInvitation` makes the caller a member while whoever invited them still outranks the role offered; otherwise the invitation is taken away (`409 invitation.void`). `requestToJoin` (`project`, and a mandatory `note`) asks for the lowest role in a project whose policy is open; a closed project and an id no project has answer the same `404 join.unavailable`, and a notice of a refusal or of a removal is dismissed before asking again (`409 request.notice_pending`). `withdrawRequest` takes back the caller's own request or, with a `user_id`, their proposal of that person. `leaveProject` is refused to the owner (`400 member.owner_immutable`). `dismissNotice` takes away one kind of notice about a project (`notice`), or every one without it; of refused proposals it names the person, `user_id`. Dismissing changes nothing of where one stands. The three reads take `start` and `limit`, count in no write rate and leave no line in the command history. **Where the user interface keeps no members**, each of the nine answers `404 memberships.not_kept`. |
| **Backups** | `backupProject`, `listBackups`, `restoreBackup`, `deleteBackup` — snapshot / restore. `backupProject` keeps the newest `max_backups` backups (five by default, 0 for no limit) and deletes the older ones. All are project-scoped on the URL marker and act only on the targeted project; a project named in the body must match the marker or the call is refused (`400 project.mismatch`). A backup holds what an export carries — `config.php`, `routes.php`, `config/`, `templates/`, `translate/`, `data/`, `snippets/` and `public/` — and always the project's keys, OAuth's and its APIs', both sets of each and any copy somebody kept of their files (`api-keys.old.json`), where an export carries the build sets alone, and only when asked; but never the project's name (`config/project.json`), so a restore never renames it. Who belongs to a project is not in its folder, so no backup holds it and a restore never changes who may use the project. A backup that cannot be made completely is not kept and deletes no older backup (`500 backup.incomplete`). **`restoreBackup` overwrites and takes no snapshot unless you ask for one.** It replaces each of those items the named backup holds, all at once or none: the files are copied beside the current ones first, then take their place in a few milliseconds, so a page visited meanwhile is the former one or the restored one. Where one of them can't be copied or put in place, nothing is restored (`500 restore.no_files_restored`, `data.failed_items`), and where the server's disk has no room for both, nothing is begun (`507 restore.no_room`, `data.needed` in bytes). `delete_backup: true` deletes the backup once the restore is made. The *pre-restore backup* — a snapshot of the project's **current** state, taken before it is overwritten, so the restore itself can be undone by restoring that snapshot — is **opt-in**: pass `create_backup: true`. The default is `false`, in which case no snapshot is taken and the overwritten state is not recoverable through QuickSite. On success `data.pre_restore_backup` names the snapshot (`pre-restore_<timestamp>`) or is `null` when none was requested. The admin panel offers the snapshot as an unchecked box on its restore dialog; a direct API caller gets no prompt at all, so the parameter is the only safeguard. |
| **Export / Import** | `exportProject`, `downloadExport`, `clearExports`, `importProject` — pack a project as ZIP for portability; import a ZIP back. An export carries the project's settings and routes, its name (`config/project.json`), its page, component, menu and footer structures, its own snippets, its translations and data — its keys, OAuth's and its APIs', only with `include_secrets`, and then the build keys alone, never another file of `data/` named for a kind of key, such as a copy somebody kept (`api-keys.old.json`) — and, unless `include_public` is false, its public assets and styles — never its PHP (rebuilt on import), its builds, backups or earlier exports. `exportProject` is project-scoped (marker-bound, like the backups), and its archive **says nothing of who belongs to the project**: that is not in the project's folder, so neither its members nor the notes of its invitations travel. A saved archive that holds keys downloads only for someone who may set each kind it holds, judged by the text of its files of keys (an archive that cannot be read counts as holding every kind). `importProject` is **global** (create-from-archive, granted with `createProject`: as shipped, to everyone signed in): it mints a NEW project whose **sole owner is the importer**, whatever the archive holds. An archive is treated as untrusted input throughout: entries are accepted against an **extension allowlist**, **hidden paths are refused** (no path segment may begin with a dot, so a `.git/`, `.svn/` or `.idea/` directory never becomes project content), each entry's **content is checked against what its name claims** (signature for binary formats, parseable JSON for `.json`, no PHP opening tag in a text file a web server could serve, sanitisation for SVG, and for a stylesheet the scan every command that writes CSS runs), and archive **resource limits** — entry count, total and per-entry uncompressed size, per-entry compression ratio — are enforced from the ZIP headers before anything is written. A refused entry is skipped and listed in the response with its reason; the rest of the archive still imports — except an entry whose name is not a clean path or names a page or a component as no command could, a file the site reads and a stylesheet, each of which refuses the whole archive, and so does an archive whose `config.json` is missing or names no language (see *Archive import limits* below). An invalid resolver delivery setting also refuses the whole archive. An invalid component placement in a repeat also refuses the whole archive. Both the permitted extensions and the limits are configurable — see *Archive import limits* below. `cloneProject` (see *Projects*) is the same in this: a clone or an import is a fresh project, owned by you alone; collaborators are not carried over. **An import never brings its id**: the imported project always gets an id drawn for it, like a created or cloned one, so an upload can neither take an id in use nor replace an existing project. An id is a project's identity *and* the namespace its browser storage lives in. The imported project's name is the `name` sent, else the archive's own (the name in its `config/project.json`, else its project folder's name); the admin panel reads it from the archive before uploading, to prefill its dialog. |
| **Snippets** | `listSnippets`, `getSnippet`, `createSnippet`, `deleteSnippet`, `duplicateSnippet`, `insertSnippet`, `injectSnippetCss` — reusable in-tree snippets (nav, cards, forms…); insert / inject into a page's structure. Snippets come from three tiers — **core** (shipped with the engine, read-only), **personal** (yours, reusable across every project you work on), and **project** (this project only). `listSnippets` returns core + your own personal library + the targeted project's, each row tagged with the tier it came from. `createSnippet` takes an optional `scope`: `project` (the default) or `personal`; any other value is refused (`400 validation.invalid_value`). See *Snippet tiers* below. |
| **JS functions & data bindings** | `listJsFunctions`, `listDataBindings` — catalog read endpoints. `listJsFunctions` returns the QS.* verb catalog (consumed by the admin picker; see [ADMIN_PANEL.md §9.9](ADMIN_PANEL.md)). `listDataBindings` returns the runtime's `data-*` attribute catalog (`data-bind`, `data-state-*`, `data-consent-*` and the rest); `listDataBindings/all` adds the editor's own `data-qs-*` attributes. |
| **Interactions** | `listInteractions`, `addInteraction`, `editInteraction`, `deleteInteraction` — bind triggers (click, hover, scroll…) to verb chains on a node. |
| **Page events** | `getPageEvents`, `addPageEvent`, `editPageEvent`, `deletePageEvent` — page-level lifecycle hooks (`onload`, `onresize`, `onscroll`) per route. |
| **API endpoints** | `listApiEndpoints`, `getApiEndpoint`, `addApi`, `editApi`, `deleteApi`, `setApiKey`, `testApiEndpoint` — manage external API integrations callable from page interactions, and the keys they ask for; a live test call to a registered endpoint (`testApiEndpoint`), answered with the response's status, headers and body, the credential it sent shown `***` wherever the response repeats it, as it is or as JSON, HTML or an address spells it (from eight characters). **A key belongs to one server.** `setApiKey` (a category of its own, `api.keys`) saves two an API: `preview`, sent by the project's pages and by a test on this installation, and `build`, carried by a build when asked. Each is saved with the origin of the API's address and sent to that origin alone, whatever the registry says later: `editApi` answers `keysForAnotherAddress` when an address moves away from its keys, and `deleteApi` removes the keys with the API. No answer holds a key: `listApiEndpoints` and `getApiEndpoint` say of an API whether one is saved and for which server (`keys`; the build set only to whoever may set them, which `can_set_keys` says in the list). When the project's file of keys cannot be read, `keys_unreadable` says why, `closed` (the server does not let PHP read it) or `not_json`, and `saved` is null: nobody knows. A test of an endpoint that asks for a key goes with the saved preview key, or with the `authToken` sent for that test, and `data.request.key` says which. A key sent so goes to the server the request's `origin` names (the admin panel sends the one it shows), else to that of the API's address: to no other, and not over plain `http` but on a development installation. Where no key can be sent the test is not made: `400 api.error.no_key`, with `data.reason`. A test's `authToken`, `headers` and `testData` are secret parameters (*Secret parameters* above), and every header its request adds is shown `***` in `data.request.headers`. An API's `auth`, and an endpoint's own, keeps the keys a runtime reads and no other, since it is written into the page script every visitor reads; a CSRF cookie (`auth.csrf.from`) whose name starts with `qs_` or `qsp_`, in any letter case, is one of QuickSite's own and refused. |
| **Authentication** | `listOAuthProviders`, `setOAuthCredentials` — the OAuth providers the installation offers, and this project's keys for them. The providers come from one file the installation's operator edits, `<secure>/management/config/oauth-providers.json` (while it is absent, the shipped `oauth-providers.json.example` beside it); no command writes either, and a project cannot define a provider. `setOAuthCredentials` sets or clears one of the project's two key sets for a listed provider — `preview` (the sign-in on this installation) and `build` (carried by a build to the deployed site) — and never answers a secret; its `client_secret` is read from the body alone (*Secret parameters* above). `listOAuthProviders` returns each provider with the project's key status (the `build` set only to someone who may set them; `credentials_status` is `unreadable`, and `keys_unreadable` says why, when the file of keys cannot be read), the callback addresses its console must know, and a `setup` summary describing whether the `/auth/oauth/<provider>/start` + `/callback` routes already exist; it drives the OAuth providers page and the `oauth-button` Complex Element wizard. The OAuth flow itself runs through route-resolvers (`oauth-start` / `oauth-callback` / `oauth-logout` kinds) attached via `setRouteResolver` — not standalone commands. See [ADMIN_PANEL.md §9.5 "Tier 4 — OAuth"](ADMIN_PANEL.md). |
| **Storage & consent** | `listStorageItems`, `addStorageItem`, `editStorageItem`, `deleteStorageItem`, `scanStorageUsage`, `getConsentStatus`, `generateConsentLayer`, `generateCookiePolicy`, `deleteCookiePolicy` — the browser-storage registry (every `localStorage` / `sessionStorage` / `cookie` key the site's own code uses, with a GDPR `category` + `retention`) and the cookie-consent layer generated from it. A cookie may carry `setBy` (`site` or the canonical name of a declared outside server). Add and edit take the server name or an address there. Edit accepts the same setter after its declaration is removed. `listStorageItems` lists the choices in `cookieSetters`, with labels in the requested language. When any cookie names a setter, the Cookies page adds a *Set by* column. CRUD the registry (`*StorageItem`) — a cookie's key is the cookie's own name, so it holds no `;`, `,` or `=` and never starts with `qs_` or `qsp_` in any letter case (the names of QuickSite's own cookies, a leading `__Host-` or `__Secure-` looked through); descriptions are keyed in `translate/`, each language keeping its own word: `listStorageItems` answers the language its `lang` names, and, as `builtIn`, what QuickSite itself keeps in a visitor's browser (the theme switch's key, the consent record, the sign-in's two cookies), each only while it is kept and written by no command; a save writes the languages it names and only them; `scanStorageUsage` reconciles declared keys against what the project's structures, API registry and state stores use (`ok`, `incomplete` for an undeclared key, `dangling_read`, `orphan`); `generateConsentLayer` builds the banner + preferences popup (rendered globally like menu/footer) and turns the consent rule on, for good — a value the site's storage verbs store is written, read and kept only while its category is consented, and a change to a category's keys, or `askAgain`, asks visitors again; a site that declares only essential keys has nothing to ask and shows no banner unless `essentialBanner` asks for one; it also writes the cookie page's blocks again when that page holds them (`policyRefreshed`). `generateCookiePolicy` writes the cookie page's blocks at a route — a deterministic table of every key the registry declares and of what QuickSite itself keeps, the button that reopens the cookie preferences, the sign-in providers' privacy links — each one node it marks as its own: on a page that exists only those blocks change, where they stand, and every other node is the author's (`rebuild`, with `overwrite`, writes the whole page anew; a page holding none of the blocks needs `overwrite`, else `409 route.exists`); it also points the banner's link at the page. The button and the consent record's row are written whenever the consent layer is on, and shown only while the site asks its visitors something (`consentParts`). The page is written from the settings and from what QuickSite can see of the site: it is not legal advice. `getConsentStatus` (its `policyStale` says when the cookie page no longer matches the settings, `policyOwnParts` whether it holds parts of the author's own) + `deleteCookiePolicy` (the blocks go, and the page and its route with them unless parts of the author's own are left on it, which stay with the route: `pageKept`; the banner's link goes) drive the `/admin/storage` consent management UI. See [ADMIN_PANEL.md §9.10](ADMIN_PANEL.md). |
| **Privacy** | `getPrivacyStatus`, `listSiteSources`, `setCollectedDatum`, `deleteCollectedDatum`, `setPrivacyMapping`, `setPrivacyHost`, `setPrivacyOperator`, `setPrivacyLogs`, `setPrivacyAuthority`, `setPrivacyCookieSection`, `generatePrivacyPolicy`, `deletePrivacyPolicy` — the data-**sharing** side of the site's privacy (what the site sends to APIs + sign-in providers, and the outside servers its pages load from or link to) and the privacy page written from it, a per-project registry (`data/privacy.json`) reconciled against a scan of the API registry and of the site's sources. `getPrivacyStatus` returns the registry joined with the scan, the collected data's words in the language its `lang` names — outbound `(endpoint, field)` atoms from declared `parameters` + `requestSchema`, every outside server the site names, once each, under its name (`hosts`: the API registry's base addresses, then what the site's pages, stylesheet and head load from or link to, then the server the notice link points to, then a declared server nothing names any more; what the two policy generators wrote on their pages is not read), coverage (unmapped atoms / body endpoints with no schema / outside servers not declared), OAuth/magic-link auto-seed, the privacy page's settings with the supervisory authorities to pick from, `stale` when the page no longer matches the settings, and `pageOwnParts` when it holds parts of the author's own. `listSiteSources` (read-only) lists the site's sources: every address a visitor's browser may ask a server for because of the site — what a page, the menu, the footer, the consent layer, the stylesheet and the head load, and where links and forms lead — each where a page draws it, as internal or outside (outside: a full address whose server is not the site's own), with its kind and when it is asked for (a video or a sound with the element that plays it, a link with whether it opens another tab, an address naming a word of the site as each language draws it); `struct` reads one structure alone. It is read from the site at each call and stores nothing. Author "data collected" entries (`setCollectedDatum` / `deleteCollectedDatum`, prose keyed in `translate/`, a call writing one language's words, its `lang`), map atoms to them (`setPrivacyMapping`), declare each outside server as your server (keeping its logs for its own `retention` when that differs from the site's) or a third party (its `name` a word of the site, per `lang`), or as the site itself under another of its names, whose addresses are then internal (`setPrivacyHost`, its `host` the server's name or any address on it: one declaration covers every address on that server, and two names, `x.com` and `api.x.com`, are two servers; `none` forgets a declaration), say who runs the site (`setPrivacyOperator`: a name, a person or an organisation, a contact, the address of the site's notice), what its servers keep (`setPrivacyLogs`: QuickSite's classic sentences with a `retention`, your own text, or nothing; there is no default) and which supervisory authority a visitor can complain to (`setPrivacyAuthority`: an id of the list QuickSite ships, `<secure>/management/config/supervisory-authorities.json.example`, which the operator's own `supervisory-authorities.json` beside it extends; none until chosen), then `generatePrivacyPolicy` writes the privacy page's blocks — who runs the site, what the servers keep, the data collected and shared, the third-party sign-in, what the site keeps in the browser, content loaded from other sites before any click, links to other sites, the visitor's rights — each only when it has something to say, and each one node it marks as its own: on a page that exists only those blocks change, where they stand, and every other node is the author's (`rebuild` and `overwrite` as for `generateCookiePolicy`). An outside server nobody declared is not mentioned, and the answer names it (`undeclaredHosts`). The page is written from the settings and from what QuickSite can see of the site: it is not legal advice. `setPrivacyCookieSection` chooses `auto` (the page says what the site keeps in the browser, linking the cookie page when it exists) or `omit` (no such section); `deletePrivacyPolicy` removes the page's blocks, and the page and its route with them unless parts of the author's own are left on it, which stay with the route (`pageKept`). See [ADMIN_PANEL.md §9.11](ADMIN_PANEL.md). |

Policy generation and deletion responses include `translationsRemoved`, which
lists the starting word keys removed by translation file (without its extension).
A word is removed only if the generated blocks stopped using it, the site has no
other use for it, and its stored text still matches QuickSite's starting text.
An unreadable source prevents removal. `generateConsentLayer` reports the same
field when it refreshes the Cookies page.
| **State stores** | `getStateStores`, `setStateStores` — per-page named client state bound to one API endpoint; fields with direction (request/response/both), init source, and response path. Gives interactions memory (pagination, search, filters, infinite scroll). |
| **Server-side data resolvers** | `setRouteResolver`, `cleanResolverCache` — per-route declaration that fires a server-side fetch BEFORE template render and exposes the response as template variables (SEO/AEO/first-paint payoff). `setRouteResolver` takes five shapes (set / clear / patch / append / remove a single slot). Each can be sent again without harm but the removal by `index`: the resolvers behind the one removed move up, so a second sending removes the next. Read the list again before it. Resolver fields belong inside `resolver`. A misplaced field returns 400 without a write, even if `resolver` is present. File-based cache with TTL and auth-cacheable gating, a folder a project: a clear reaches the project's own answers and no others. An empty `cleanResolverCache` request and `cache-prune` keep an expired response for 30 days. An explicit endpoint, API, timestamp or all-entry clear can remove it immediately. A call that cannot be made because of a setting of the site answers a visitor the project's own 500 page; the reason is in the error log. Read via `getSiteMap` (per-route subset under `routeResolvers`). See [ADMIN_PANEL.md §9.7](ADMIN_PANEL.md). |
| **System** | `getCommandHistory`, `clearCommandHistory`, `getIframeSandbox` — engine-level state (audit log of executed commands, and a read of the install-wide iframe embed policy). `getIframeSandbox` is read-only and returns the same install policy for every project marker; the policy is set at deployment, not through a command. The command history is **per project**: both commands act only on the project named by the URL marker, and there is no installation-wide view. See *Command history storage* below. |

## Snippet tiers

A snippet is a reusable chunk of page structure — a nav bar, a card, a contact form — that can be inserted into any page. Snippets come from three places:

| Tier | Who can use it | Where it lives | Written by |
|---|---|---|---|
| **core** | everyone on the installation | `<secure>/snippets/core/` | ships with the engine; read-only |
| **personal** | you, in every project you work on | `<secure>/snippets/custom/<folder>/`, the folder named by the SHA-256 of your user id | `createSnippet` with `scope: "personal"` |
| **project** | anyone with access to that one project | `<secure>/projects/<projectId>/snippets/` | `createSnippet` (default) |

**A personal snippet belongs to the person who wrote it, not to the installation.** It follows you across every project you are a member of, and it is invisible to everybody else: another user cannot list it, read it, insert it into their own pages, or delete it — not even a member of the same project. An agent that calls for you has no part in it either (*Authentication*, above): to it an id only your library holds is one nobody has, and `createSnippet` with `scope: "personal"` answers it `403 auth.forbidden`. The library is keyed by your user id, whatever its shape: its folder is named by the id's SHA-256, so two people can hold snippets of the same name without either seeing the other's. Its bytes count in your own storage total, whichever project you saved it from (*Per-user resource limits*).

`createSnippet` chooses the tier with an optional `scope` parameter:

| `scope` | Result |
|---|---|
| `"project"` | Saved to the targeted project only. **This is the default** when `scope` is absent. |
| `"personal"` | Saved to your own library, reusable across your projects. |
| anything else | Refused: `400 validation.invalid_value`. |

Reads resolve **most specific first**: the targeted project, then your own personal library, then core. A project snippet therefore shadows a personal one of the same name, and a personal one shadows a core one. `listSnippets` returns all three sets together with each row tagged by the tier it came from, plus per-tier counts. `deleteSnippet` uses that same order. It deletes the project or personal snippet it finds first. An id that resolves to core returns `403 snippets.cannot_delete_core`.

Creating a snippet whose id already exists is refused, but the check only ever looks at the targeted project and your own library — never at anyone else's. Reporting a collision against a stranger's snippet would answer "does this person have a snippet called X", which is not a question the API should answer.

## Upload size limits

Three different ceilings decide whether an upload survives, and they fail in three different places. Two of them belong to the **server**, not to QuickSite, and are read from PHP at request time rather than written into the engine — they differ per install and can differ per directory.

| Ceiling | Set by | What happens when it is exceeded |
|---|---|---|
| `post_max_size` | the server's PHP configuration | PHP discards the whole request body **before any command runs**. Answered `413 request.body_too_large`. |
| `upload_max_filesize` | the server's PHP configuration | The individual file is rejected while the rest of the request survives. Answered `400 media.upload_failed` with `error_code: 1` (`400 upload.failed` from `importProject`). |
| Per-category cap | QuickSite | The file arrived and is refused on its size: 5 MB images, 2 MB fonts, 10 MB audio, 50 MB video. Answered `400 media.file_too_large`. |

The first is the one worth understanding, because the request reaching the command carries no trace of it: `$_POST` and `$_FILES` are both empty, so without an explicit check the command sees a request with no file and says so — which is false, and sends the caller looking for a fault in their own form. The check compares `CONTENT_LENGTH` against the configured limit and answers with the real numbers:

```json
{
  "status": 413,
  "code": "request.body_too_large",
  "message": "The request is larger than this server accepts. It was 60 MB and the server accepts at most 50 MB per request, so PHP discarded it before QuickSite could read it. …",
  "data": {
    "content_length": 62914852,
    "content_length_human": "60 MB",
    "post_max_size": 52428800,
    "post_max_size_human": "50 MB",
    "upload_max_filesize": 52428800,
    "upload_max_filesize_human": "50 MB",
    "max_file_size": 52424704,
    "max_file_size_human": "50 MB"
  },
  "errors": []
}
```

It applies to every command once the caller is authenticated, not only the two that take files (`uploadMedia`, `importProject`), because the body is gone before the request is dispatched; `help`, the one public command, and an unauthenticated call are answered before it.

**The effective limit is the smallest of the three,** and which one binds depends on the server. A multipart body is larger than the file it carries, so on an install where `post_max_size` equals `upload_max_filesize` — a common configuration — `post_max_size` binds for every upload and `upload_max_filesize` can never be reached at all. The admin panel's upload zone shows the effective per-category figures, and `GET /admin/api/upload-limits` returns them.

### A fourth ceiling that is not PHP's

On nginx a limit sits in front of all three. `client_max_body_size` defaults to **1 MB** — smaller than the upload size a normal PHP configuration accepts — and nginx answers an oversized body with **413 and its own HTML error page, before PHP runs at all**. No QuickSite code executes, so none of the answers above is produced and the response is not JSON.

nginx applies the limit of every `location` a request passes through. The routes the setup script writes (`./setup.sh nginx`) carry the directive on the `/management/` block, where uploads arrive, and the block that runs PHP needs it too: the server block itself, or its `location ~ \.php$` (the install guide's example block carries the line at server level). The value belongs a megabyte above the `post_max_size` of the PHP that serves the site, so PHP stays the component that refuses an oversized upload and can say why: setup's nginx item asks for it and prints the server block's line with it, and the panel's routes page shows the figure that PHP needs (`/admin/` on nginx, signed out). After raising `post_max_size`, run that item again and change the server block's own line. A vhost that proxies to a second server block needs the directive in the public block too, since that is where the client's bytes arrive.

Apache needs nothing in a usual configuration: `LimitRequestBody` defaults to 1 GiB (unlimited on releases before 2.4.54). If you set it, keep it above `post_max_size`.

When the admin panel receives a non-JSON error — from nginx, a proxy, or a gateway — it shows a sentence for that status rather than a parse failure (for a `413`, one naming `client_max_body_size`).

## Per-user resource limits

As shipped, any signed-in account may create projects and upload into them. On a shared install, nothing stops an ordinary signed-in user from filling the disk or keeping the server busy, so QuickSite enforces four per-user limits, and one per project. The storage ceiling is checked by every write that adds a copy's worth of bytes — `uploadMedia`, `importProject`, `backupProject`, `restoreBackup`, `cloneProject`, `build`, and `exportProject` with `save` — and by `createProject`, which an account already over the ceiling cannot use; while an account is over it, a small edit that makes its files larger is refused too. The upload rate is checked by `uploadMedia` and `importProject`. Every command that writes a small file — a structure, the stylesheet, a translation, the routes, a snippet, a settings file — checks that file's size cap. And every command but a read counts against the write rate. The fifth is a project's own: how many answers its pages keep from the sources they read on the server ([ADMIN_PANEL.md §9.7](ADMIN_PANEL.md)), since each new value a visitor sends to such a page makes one.

**The storage ceiling and the upload rate are off by default; the file caps, the write rate and the number of kept answers are on.** As shipped, nothing bounds an account's disk or its uploads, and updating QuickSite never changes that — an existing install cannot start refusing uploads because it was upgraded, and only its operator knows the size of its disk. The three others apply at their defaults, the file caps and the write rate set several times above the largest real files and the busiest real editing sessions, so that no real session meets them. Every setting below but the storage ceiling's is a key of `<secure>/management/config/quota.php`. A `quota.php` that cannot be read is ignored, and so is a wrong value in one, each with a line in the server error log; the default applies in its place, since a typo in a quota file must not lock every author out of their own site. **The write rate is the exception:** a wrong window is left out, and a `write_rate` with no right one left is off. Read the log after you change it.

| Axis | Setting | Default | Refusal |
|---|---|---|---|
| Total bytes | `storage_bytes`, in `<secure>/user/settings/accounts.php`, with the shipped implementation of the user interface | off | `507 quota.storage_exceeded` |
| Upload rate | `upload_rate.max_uploads` per `upload_rate.period_seconds` | off | `429 quota.rate_limited`, with `retry_after` in seconds |
| File size, per kind | `max_file_bytes.<kind>` | on | `413 validation.size_limit_exceeded` |
| Write rate | `write_rate`: a list of windows | on, one window of an hour | `429 quota.rate_limited`, with `Retry-After` |
| Kept answers, per project | `max_kept_answers` | on, 2,000 | none: a new answer is shown as ever, and kept when an expired one can make room for it |

**Whom a project's bytes are charged to, and how much that person may keep, is asked of the user interface** ([ARCHITECTURE.md](ARCHITECTURE.md) §3, *The user interface*): QuickSite measures, asks before the write and follows the answer. The shipped implementation holds everybody to one figure and charges a project to the account that **owns** it, which is not always the caller: a member uploading into somebody else's project spends that owner's allowance, because that is whose disk grows. It counts every project that owner owns, and their personal snippets (which live outside every project) — the same figure `GET /admin/api/space-usage` reports to them and their dashboard shows — counting each project's content, backups, exports and builds. A project nobody owns is charged to whoever writes in it. A caller who is not the person charged is told only that the owner is out of space; the owner's figures are not disclosed, since they aggregate projects the caller may not be a member of. A deployer's own implementation may give each person a figure of their own, charge a project to somebody else or count what other apps hold against the same total; one that keeps no storage sets no ceiling. The upload **rate** limit is the opposite case and follows the caller, because it bounds what one actor does rather than where the bytes land. An upload is refused when current usage **plus the incoming file** would cross the ceiling, so the configured number is a ceiling rather than a threshold the total overshoots by one file; nothing is reserved between the check and the write, so two writes sent at once may both pass. For an import, the incoming size is the archive's uncompressed total, read from its central directory, and the refusal happens before the project directory is created. An import and a clone make a new project, so they are charged to the caller, who owns it; a clone counts everything it copies. A backup, a restore and a saved export also remove something — the older backups `max_backups` deletes, what a restore replaces (and, with `delete_backup`, the backup itself), the oldest archive past the last five — so only their net growth is charged; each makes its copy before it removes what the copy replaces, so while it runs the total can exceed the ceiling by what it then removes. A build is checked once its size is known, and removed when it does not fit. A streamed export lives in the system's temporary folder for the download only and is not charged. Each refusal names the write and the way out: a backup's says to delete an older backup first, a restore's to free space or restore with `delete_backup`.

```json
{
  "status": 507,
  "code": "quota.storage_exceeded",
  "message": "This would put your projects over your storage quota. They currently use 1.9 GB of 2 GB, and this upload adds 120 MB. You have 102 MB left. …",
  "data": {
    "used_bytes": 2040109465,
    "used_human": "1.9 GB",
    "incoming_bytes": 125829120,
    "incoming_human": "120 MB",
    "quota_bytes": 2147483648,
    "quota_human": "2 GB",
    "remaining_bytes": 107374183,
    "remaining_human": "102 MB"
  },
  "errors": []
}
```

Those are the figures the person charged reads. `freed_bytes` and `net_bytes` join them when the write also removes something, each with its `_human` text; a small edit's refusal gives `used_bytes`, `growth_bytes` (what the edit adds) and `quota_bytes`. Where other apps count against the same total, `used_bytes` counts them too and `used_by` lists what each holds, `{label, bytes, human}`, this installation's own entry first. Somebody who may not read them gets what the write adds alone, with `owner_scoped: true` when it lands in a project.

A caller's own figures are at the account door, `GET /management/account/allowance` (*Authentication*).

One consequence of measuring by ownership is worth knowing before setting a number: bytes are attributed to the project they land in, so an invited member's upload counts against that project's **owner**; an account that owns nothing has no storage total to exceed beyond its personal snippets, and it is the rate axes that bound it. A project handed to another member counts for them from then on, and the transfer itself is not held to their ceiling: one it takes past it can still make files smaller, and adds nothing, in any of their projects, until they have made room.

The rate axes count in windows that open at the account's first counted upload or command and last their period: "1,000 per hour" is an hour from the account's first change, not the clock's hour. When a window is over the allowance is whole again, and the next counted one opens the next window. Windows do not slide, so a caller can spend a whole allowance at the end of one window and another at the start of the next. The upload rate counts uploads that actually wrote something — a refused upload does not spend an allowance. An upload takes its place in the window before it writes, and one that wrote nothing gives it back as its request ends, so uploads sent at once never pass the limit. The rate exists to bound churn (upload, delete, upload again, which never grows a total), while the storage ceiling bounds volume.

Sizes come from each project's last measurement, kept for five minutes and read so that growth always counts: the project a write lands in is measured afresh as the ceiling is checked (with no ceiling, nothing is measured before the write), and a command that adds or frees a copy's worth of bytes — every write the ceiling is checked for but an upload and a small edit, and `deleteBackup`, `deleteBuild`, `clearExports` and `deleteMedia` — has its project measured again as its request ends. So a **deletion** of a backup, an export, a build or a media file frees its bytes at once. An upload and a small edit add what they wrote to the measurement kept, so a series of uploads measures the project once, and what an edit takes off counts at the next measurement; the first change made once the five minutes are over has its project measured again. A figure that is old therefore reads high, which makes the quota briefly stricter than reality and never looser. Re-measuring on the spot is what the dashboard's refresh control does (`GET /admin/api/space-usage?refresh=1`). A project one folder of which the server cannot read has no measurement, and neither have personal snippets it cannot read: the report gives `null` for their sizes (a project's row says `unread: true`), the ceiling is checked against the last size known, and PHP's error log names the folder.

The size `listProjects` gives of each project is that same measurement, the one the dashboard shows. For a project that has none less than five minutes old, the command counts the files itself.

### Small files

Each kind of small file has a size cap, checked on the bytes a command is about to write. A page’s size includes the indentation in the stored JSON. The capped kinds are `page` (a page's structure), `structure` (the menu, the footer, a component, the consent layer), `stylesheet`, `translation` (one language's file), `routes`, `snippet` (a project's or a personal one) and `settings` (every other project file a command writes — `config.php`, aliases, page events, layouts, the registries). A write that would take a file over its cap and make it larger is refused and **nothing is written**; a file already over a cap that was lowered after it was written may still shrink or keep its size, so its author can always bring it back under. The stylesheet's cap never exceeds what the CSS parser reads back. Files the engine derives from another — a page's PHP wrapper, a generated script, the sitemap — have no cap, since their source is capped. An uploaded media file is held to its category's cap instead (*Upload size limits*, above), and to the storage ceiling. Nothing caps how many pages, components or snippets an account makes: the file caps and the storage ceiling already bound them.

```json
{
  "status": 413,
  "code": "validation.size_limit_exceeded",
  "message": "This change would make the stylesheet 520 KB, over the 512 KB this server allows for it. Nothing was saved.",
  "data": {
    "kind": "stylesheet",
    "file": "public/style/style.css",
    "bytes": 532480,
    "max_bytes": 524288,
    "max_human": "512 KB",
    "setting": "max_file_bytes.stylesheet"
  },
  "errors": []
}
```

While the owner is **already over** the storage ceiling, a write whose files grow in total is refused with `507 quota.storage_exceeded`; a write that keeps their size or shrinks them is accepted. The check asks only whether the total is passed already, by the last sizes measured, and does not weigh the edit, so a small edit can take an owner a few bytes over the ceiling — the operator keeps a margin. A command that writes several files is checked on all of them before the first is written; one whose files are written by shared helpers in turn (a generated policy page, a storage item with its descriptions) checks each as it writes and, when one is refused, puts every file it wrote back as it was.

**A command that only removes content is never refused**, by the size cap or by the storage quota: `deleteAlias`, `deleteApi`, `deleteMedia`, `deleteCollectedDatum`, `deleteCookiePolicy`, `deleteInteraction`, `deleteKeyframes`, `deleteLang`, `deleteNode`, `deletePageEvent`, `deletePrivacyPolicy`, `deleteRoute`, `deleteStorageItem`, `deleteStyleRule` and `deleteTranslationKeys` — `deleteLang` too when it goes down to one language and carries the remaining language's words into `default.json`: words the project already holds, moved as a whole language file goes. A removal adds no content, but it can still make a file larger: the engine saves JSON indented, and an import keeps an archive's bytes, so a file stored compact grows when it is saved again without one of its nodes. An owner over the ceiling, or a file near its cap, can always remove content; a file a removal takes over its cap may then shrink or keep its size until it is back under. This is the engine's rule, not a setting.

### The write rate

Every command but a read counts against the caller's windows — per account, never per project, so one account never spends another's. The reads are every command of the `content.read` and `config.read` categories, and `listBackups`, `downloadExport`, `downloadBuild`, `getCommandHistory`, `listMembers`, `getProjectRoster`, `listProjects`, `getLanguageList`, `listSiteTemplates`, `listMyMemberships`, `listMyInvitations` and `listMyProposals`; a new command counts until it is declared a read. `testApiEndpoint` and `getRepeatEntry` change nothing and count all the same, since each has the server ask another one. `getRepeatEntry` is the one `GET` that counts. A command is counted when the dispatcher admits it — after authentication and the permission check, before the command runs — whatever it then answers; a refused request is not counted. The one public command, `help`, is answered before authentication, so it never counts. What an agent sends for a person counts in that person's windows, and against a number of its own (*An agent's number of changes*, below).

`write_rate` is a list of windows, as many as the operator wants, each `{max_commands, period_seconds}`; they all apply, each opening at the account's first counted command, and with none the rate is off. A counted command's answer says what is left of each window, in the two headers of the IETF RateLimit draft — a window is named by its period:

```
RateLimit-Policy: "3600";q=1000;w=3600
RateLimit: "3600";r=937;t=1380
```

When a window is used up the command is refused before it runs:

```
HTTP/1.1 429 Too Many Requests
Retry-After: 1380
```

```json
{
  "status": 429,
  "code": "quota.rate_limited",
  "message": "You have reached this server's limit of 1,000 changes per hour. It frees at 15:00:00 UTC, in 23 minutes.",
  "data": {
    "retry_after": 1380,
    "resets_at": "2026-10-11T15:00:00+00:00",
    "window": { "max_commands": 1000, "period_seconds": 3600 },
    "windows": [ { "max_commands": 1000, "period_seconds": 3600, "remaining": 0, "reset": 1380, "resets_at": "2026-10-11T15:00:00+00:00" } ]
  },
  "errors": []
}
```

With several windows, the one named is the one that frees last. `write_rate.wait_seconds` is not a limit: it is how long the admin panel's batch runner waits for a window to free before it stops a run.

Copy `<secure>/management/config/quota.php.example` to `quota.php` to set the numbers. Every value is an integer; the example documents each default and how to turn each limit off. The storage ceiling alone is set elsewhere: with the shipped implementation of the user interface, `storage_bytes` in `<secure>/user/settings/accounts.php`, a number of bytes, 0 for no limit, documented in `<secure>/user-examples/settings/accounts.php.example`. That file is held to a stricter rule: a wrong value in it stops every request, and PHP's error log names the key. Setup's item 7 writes the storage ceiling and the upload rate, each in its own file. A `max_total_bytes` in `quota.php` limits nobody: while it is there and not 0, PHP's error log says so and names `storage_bytes`.

### An agent's number of changes

An agent that calls for a person ([ARCHITECTURE.md](ARCHITECTURE.md) §3) spends that person's windows, as whatever they send does, and stops at a number of its own when they gave it one: how many changes it may make in all, not in an hour. The number comes with the agent, from the user interface, at each request; the engine counts. With the shipped implementation the person writes it as they make the agent, and changes it with `setAgentBudget` while it runs (*Connecting an agent*). A command the write rate counts weighs one change and a read weighs none, and an agent's changes are counted even where the installation has no window.

**The answer to a counted command says what it cost,** whatever the command then answers, in a member of its own beside `data`:

```json
"cost": { "unit": "change", "spent": 1, "left": 63, "resets_in": null }
```

`spent` is what this command weighed. `left` is what the agent may still spend: the least of what its number leaves and what its person's windows leave, or `null` where there is neither: no limit, never zero. `resets_in` is `null` while the number is the lesser; where a window is, it is the seconds until that window frees. A read holds no `cost`, nor does a command refused before it was admitted. Nor does the `500` of a command that died, which was counted: an answer without `cost` doesn't say that nothing was spent, and `allowance` does say what was. The headers name the number too, before the windows, with no length and no time, since it never frees by itself:

```
RateLimit-Policy: "agent";q=100, "3600";q=1000;w=3600
RateLimit: "agent";r=63, "3600";r=937;t=1380
```

Once the number is reached, every command that counts is refused before it runs, `testApiEndpoint` and `getRepeatEntry` included, and reads go on:

```json
{
  "status": 403,
  "code": "quota.agent_budget_reached",
  "message": "You were given 100 changes to make and have made 100, so this one was not made: nothing was changed. Stop changing, and tell the person you work for: they alone can raise the number, and waiting does not. You may go on reading.",
  "data": { "budget": 100, "spent": 100, "left": 0 },
  "errors": []
}
```

There is no `Retry-After`: waiting changes nothing, and nothing an agent can call raises its number. Its person does, and the next request counts by the new one. The windows and the number are one count: a change that either refuses is counted in neither, and changes sent at once never pass either. Where both are reached the answer is this `403`, not the `429`.

What an agent has spent is kept under its id for 400 days after its last change, and the operator's `cache-prune` leaves it: a number raised, lowered or given again finds what was spent before. `GET /management/account/allowance` answers it the same three figures, and spends nothing. Where the server cannot write its count, an agent that has a number is refused the change, `500 quota.agent_not_counted`, nothing is changed, and PHP's error log names the folder; a person, and an agent with no number, go on uncounted.

## Reading installation help on a page

With `setRouteResolver`, use `"endpoint": "installation:help"` to read the public `help` response from the
installation running the page. Omit `inputs.command` to expose `data.commands`, or supply a command name to
expose fields in that command's `data`. The response follows the resolver's `cacheTTL` and page budgets.
Use `"delivery": "server"` to keep the exposed values on the server while rendering the page.

```json
{"route":"command-reference","resolver":{"endpoint":"installation:help","expose":{"commands":"data.commands"},"delivery":"server","cacheTTL":300}}
```

A standalone build outside the original installation can use an explicit `buildEndpoint`, a registry reference to
an anonymous server-callable HTTPS GET endpoint serving the same help response. The live view and builds under
the original installation root use the in-process source.

## Which node an id names

A command that edits one node takes its id: its position, counted from zero at each level. `0.2` is the third child of the first node. Read the ids just before an edit, since an insertion, a move or a deletion shifts those that follow. `getStructure` writes each one as `_nodeId`, the same with `showIds`, with `summary` and in the part it answers when it is given an id.

- **In a page, the menu or the footer,** `0` is the first node at the top.
- **In a component,** `0` is the first child of its one root. No id reaches the root, so it carries none.
- **In the `slots` of a placed component,** no node carries an id: none of these commands reaches it.

## Repeating a part of a page

Use `editStructure` to put `repeat` on a page tag. The tag and its children are rendered once per entry in the supplied list or map. The route resolver exposes the collection. `from` takes `resolved:NAME` (also `resolved:r0/NAME` for the first source, `resolved:r1/NAME` for the second) or the value of an enclosing alias, `row:ALIAS.value`. A slash separates literal path names. Use `~1` for a slash and `~0` for a tilde. A dot in a path name stays a dot. `as` names the row and must differ from each enclosing alias. With `key`, the tag is drawn for that one literal key when present.

The Visual Editor writes a repeat and its placeholders with an `editStructure` call on that one node. In raw text, use `{{row:ALIAS.value}}`, optionally followed by a path inside the braces, `{{row:ALIAS.key}}`, or `{{row:ALIAS.position}}`. The same placeholders work in `title`, `alt`, `aria-label`, a link's `href` and an image's `src`. List keys start at 0 and positions start at 1. The engine escapes the filled text and checks filled addresses. An address takes a row value as the whole address, or as a whole path segment, query value or fragment after a fixed site-relative path or fixed HTTPS host. A fragment may also stand alone. For example, use `https://example.com/products/{{row:product.value/id}}`, `/products#{{row:product.key}}` or `#{{row:product.key}}`. Another form refuses the write. At a visit, an address that misses a part or that the site would refuse is left out of its tag. Generated policy blocks and `data-state-list` are prohibited within a repeat. A fixed `id` requires each enclosing repeat to select one key. Menu, footer, consent, component and snippet structures cannot declare a repeat.

Place a component under the repeated tag with a literal component name. Write each value of `data` as it would appear at the final destination. Use `__RAW__` for text and the address forms above for links and images. A value can pass through a nested component slot. Each destination is checked using the same rules as a page tag or text node.

```json
{"tag":"li","repeat":{"from":"resolved:products","as":"p"},"children":[
  {"component":"product-card","data":{"name":"__RAW__{{row:p.value/name}}",
    "link":"/products/{{row:p.value/id}}","tone":"{{row:p.value/status}}"}}
]}
```

A component placed in a repeat can take a row value as an enum choice. Write the row placeholder alone in the enum's source field in `data`. Option names are case-sensitive, so `GET` and `get` are separate choices. The component's own options supply the class or text. An unknown choice uses the declared default or the first option and is logged once per page.

Use `addComponentToNode` or `editComponentToNode` to save a placement's bindings. A row-bound text creates no translation key. An out-of-scope value, an untraceable slot, a refused destination or a cycle refuses the write with the authored node and slot in the diagnostic. A definition change that makes a page placement invalid is refused before writing and names the page. A page repeat keeps its component in use even when the collection is empty.

An unknown exposed name produces a warning in the `editStructure` and `build` answers. An invalid declaration or an out-of-scope row reference refuses the write. For a repeat refusal, read the first error’s `reason` alongside its `node` and `attribute`. The structure validator uses the following reasons.

`repeat_address`, `repeat_choice`, `repeat_class`, `repeat_component_target`, `repeat_cycle`, `repeat_declaration`, `repeat_default`, `repeat_depth`, `repeat_element`, `repeat_enum`, `repeat_generated`, `repeat_hidden`, `repeat_id`, `repeat_literal`, `repeat_missing`, `repeat_name`, `repeat_options`, `repeat_placement`, `repeat_reference`, `repeat_root`, `repeat_scope`, `repeat_source`, `repeat_state`, `repeat_tag`, `repeat_unused`.

The node identifiers in structure commands are those of the authored template (*Which node an id names*). Changes that need a full editor preview return `reloadPreview` in place of a usable `html` fragment.

### What an entry holds

`getRepeatEntry` answers what there is to place, before a repeat is written. It runs the one source of the page that exposes the name, and answers the first entry of the list, or the one `key` names.

```
GET /management/p/<projectId>/getRepeatEntry?page=products&from=resolved:products
```

It answers `200 operation.success`, and its `data` is:

```json
{"state":"ready","page":"products","from":"resolved:products",
 "source":{"ref":"@shop/products","api":"Shop","endpoint":"Products"},
 "count":24,"key":"0","fields":[
  {"path":"/name","kind":"string","value":"Oak table"},
  {"path":"/sizes","kind":"array","count":3},
  {"path":"/maker","kind":"object"},
  {"path":"/maker/name","kind":"string","value":"North Workshop"}]}
```

A field's `path` is what follows `value` in a placeholder: `/maker/name` gives `{{row:product.value/maker/name}}`. A field of kind `array` is a list that an element inside the repeat can repeat in its turn: send `from=row:product.value/sizes` with that element's `nodeId`. When the data is not a plain list but holds some, `lists` names them, each with the path to add to `from`. A page whose address has parameters takes their values as `routeParams[slug]=oak-table`. A value is cut at 200 characters, and `cut` says so. At most 64 fields are answered, eight names deep.

| `state` | What it says |
|---|---|
| `ready` | The source answered, or an earlier answer is still good. |
| `kept` | The source cannot be read now. The entry comes from its last good answer. |
| `empty` | There is no entry: the list is empty, holds none under `key`, or the path leads to nothing. |
| `not_a_list` | The name holds one value, so nothing would be repeated. |
| `down` | The source gives no usable answer, and no earlier one is kept. |
| `refused` | The source answered with the HTTP status given in `status`. |
| `misconfigured` | A setting of the site stops the call. |

Nothing of the caller's own request goes to the source: no cookie, no session, and no parameter but the values of `routeParams`. A source that needs a signed-in visitor answers here as to a stranger. The answer never holds the source's whole response, its headers or its key. `source.ref` is the reference the resolver holds. The names in `source.api` and `source.endpoint`, and the `reason` of a `misconfigured` source, go to a caller who may run `listApiEndpoints`. Any other gets `null` for the two names and no `reason`.

The command stands in `content.write` beside `editStructure`, since it shows fields that no page shows yet.
It changes nothing, and still counts as one change in the write rate and in an agent's number, as `testApiEndpoint` does, since it has the server ask another one ([The write rate](#the-write-rate)). At a limit the source is not asked. It holds no lock of the project.

### Examples

The first page uses the registered catalogue endpoint. Save this resolver with `setRouteResolver` for the page.

```json
{"endpoint":"@catalogue/products","expose":{"products":"data.items"},"cacheTTL":300,"delivery":"server"}
```

```json
[
  {"tag":"ul","children":[
    {"tag":"li","repeat":{"from":"resolved:products","as":"product"},"children":[
      {"tag":"a","params":{"href":"{{row:product.value/url}}","title":"{{row:product.value/name}}"},"children":[
        {"textKey":"__RAW__{{row:product.position}}. {{row:product.value/name}}"}
      ]}
    ]}
  ]}
]
```

For the second page, register a public GET help endpoint with no authentication. Save the resolver below. The example selects one named member while retaining its map key. Remove the single `key` property to render the entire catalogue. The heading labels are static translation keys. Supply `docs.parameters` and `docs.answers` in each language, for example “Parameters” and “Answers” in English.

```json
{"endpoint":"@reference/help","expose":{"commands":"data.commands"},"cacheTTL":43200,"delivery":"server"}
```

```json
[
  {"tag":"article","repeat":{"from":"resolved:commands","key":"addRoute","as":"cmd"},"children":[
    {"tag":"h2","children":[{"textKey":"__RAW__{{row:cmd.key}}"}]},
    {"tag":"p","children":[{"textKey":"__RAW__{{row:cmd.value/method}} {{row:cmd.value/description}}"}]},
    {"tag":"h3","children":[{"textKey":"docs.parameters"}]},
    {"tag":"ul","children":[
      {"tag":"li","repeat":{"from":"row:cmd.value/parameters","as":"arg"},
       "params":{"title":"{{row:cmd.key}} / {{row:arg.key}}"},"children":[
        {"tag":"strong","children":[{"textKey":"__RAW__{{row:arg.key}}"}]},
        {"textKey":"__RAW__ ({{row:arg.value/type}}) {{row:arg.value/description}}"}
      ]}
    ]},
    {"tag":"h3","children":[{"textKey":"docs.answers"}]},
    {"tag":"ul","children":[
      {"tag":"li","repeat":{"from":"row:cmd.value/error_responses","as":"answer"},"children":[
        {"tag":"code","children":[{"textKey":"__RAW__{{row:answer.key}}"}]},
        {"textKey":"__RAW__ {{row:answer.value}}"}
      ]}
    ]}
  ]}
]
```

## Archive import limits

`importProject` treats an uploaded ZIP as untrusted input. Before a single byte is extracted it reads the archive's own central directory — the per-entry headers, which declare each entry's compressed and uncompressed size — and refuses the whole archive if any limit is exceeded. Nothing is decompressed to reach that decision, because decompressing is the cost being defended against.

| Limit | Default | What it bounds |
|---|---|---|
| `max_entries` | 10,000 | How many entries the archive may contain. |
| `max_total_bytes` | 200 MB | Total uncompressed size of every entry added together. |
| `max_entry_bytes` | 50 MB | Uncompressed size of any single entry. |
| `max_ratio` | 300 | Uncompressed-to-compressed ratio of any single entry. Entries of 1 KB or smaller are exempt — a few hundred bytes expanding from a dozen is ordinary compression, not an attack. |

The two byte caps are the real ceiling: whatever ratio an entry declares, no entry may allocate more than `max_entry_bytes` and no archive more than `max_total_bytes`. `max_ratio` catches the shape of a decompression bomb — a tiny upload that expands enormously — so in practice it governs how much an attacker has to upload to reach that ceiling rather than how large the ceiling is. It is deliberately generous, because a page tree is repetitive by construction (every node repeats its tag, classes, styles and children) and compresses far better than hand-written text; a tight ratio would refuse a legitimate export of a large page.

Exceeding any limit answers `413 validation.size_limit_exceeded`, reporting the value measured and the limit it crossed — plus the offending entry's name, where a single entry is at fault. This is stricter than a refused *entry*: an entry rejected by the extension allowlist or the content check is skipped and reported while the rest of the archive still imports, but a limit breach refuses the archive whole and no project is created.

A valid `project.id` in the archive’s `export_info.json` lets import update the generated Cookies table with the new project’s key names. A missing or invalid id leaves the page as it came.

A translation that is neither a text, a number nor a group is not brought in, and the answer names each in `words_left_out`, a field that is there only then.

A storage registry in an archive must give any cookie setter as `site` or a valid server name or address. An absent server declaration is accepted.

Three kinds of entry are refused the way a limit breach is, not the way an entry is. An entry in the project folder whose **name** is not a clean relative path — absolute, holding a NUL byte, or with an empty segment, a `.` or `..` segment, or a segment ending in a dot or a space, or one that spells `config.json`, `routes.json`, `config/project.json` or the folders `config/`, `translate/`, `data/`, `snippets/`, `public/`, `templates/`, `templates/model/`, `templates/model/json/` and its `pages/` and `components/` other than in lowercase — refuses the whole archive, because another spelling of a path can land on a real file without being recognised as it. So does one that names a **page** or a **component** as no command could, a route of `routes.json` that none could have, and two routes that lead to one page's file (a route named as its parent with no page of its own, `__name` beside `:name`, two that differ by case alone, whichever server opens the archive) (`invalid_name`): a route is parts of letters, digits, hyphens and underscores, or `:` and a parameter's name, 200 characters at most, and its page's file spells a `:name` part `__name`; a component is a letter, then letters, digits, hyphens and underscores, 64 characters at most. So does a snippet whose category is none of QuickSite's (`nav`, `forms`, `cards`, `layouts`, `content`, `lists`, `other`): it is the folder a copy of the snippet is written in; one whose id is not its file's name, or is another's; and an alias with a malformed address, target or type, a reserved address, a page's address or `/`. An archive keeps stored aliases with a language prefix or a doubled slash and internal aliases that lead to another alias. An alias whose target is `/` is taken, and stored as `/home`. A snippet whose name, structure or other part is not of the kind `createSnippet` stores refuses it too (`invalid_type`). The way on is to rename it (or to delete the alias) in the project the archive comes from and to export that project again. And a **file the site reads** — `config.json` and `routes.json` at the project root, any `.json` file under `config/`, `translate/` or `data/`, and every **structure file** (any `.json` file under `templates/model/json/` or `snippets/`) — refuses the whole archive when it cannot be read, does not parse as a JSON array or object, or fails the content check, a structure file also when it holds an unsafe attribute, a node of another shape than a page reads, a blocked tag or an invalid component reference, and `config.json` also when it holds a setting the command that writes it would refuse, or no `LANGUAGES_SUPPORTED`, or a language this installation's list does not hold, and `data/social-preview.json` also when it holds a value `setSocialPreview` would refuse, or a part, a field or a page name it never writes (a page or a picture the archive no longer holds is accepted: it writes no tag), and `data/storage.json` also when it holds an item `addStorageItem` would refuse. In `data/route-resolvers.json`, only data resolvers may specify `delivery`, and only as `server` or `browser`. A violation refuses the archive with `invalid_resolver_delivery`, and `errors[0].value` names the route and resolver. An archive with no `config.json` at all is refused whole too, with the reason `missing_file`: an archive names its languages, and an import never chooses them. So is one that holds pages and no `routes.json`, which gives each its address. Skipping one would import a site with part of it missing — a page whose route still exists, a language showing raw keys, settings and routes silently replaced by the defaults. And a **stylesheet** — any `.css` entry — refuses the whole archive when it cannot be read or fails the content check, which for a stylesheet includes the scan every command that writes CSS runs: a project imported without its stylesheet is a site with its styling missing. A file at a hidden path is neither a file the site reads nor a stylesheet: the import never writes a hidden path. All three refusals come before any project is created. The answer is `400 validation.unsafe_param`, with `errors[0].file` naming the entry and `errors[0].reason` the check it failed.

For a page that places a component in a repeat, the archive gate checks the final destinations of the row values using the component definitions carried in the same archive.

### What may enter, and what may be published

Three gates decide what a file type is allowed to do, and all three read one taxonomy:

| Gate | What it governs |
|---|---|
| **upload** | Which file types `uploadMedia` accepts, and which category each lands in. |
| **import** | Which archive entries `importProject` may carry into a project. |
| **publish** | Which files `build` may copy into a web-served directory. |

The taxonomy names the media types the engine handles, keyed by media category:

| Category | Extensions |
|---|---|
| `images` | jpg, jpeg, png, gif, webp, svg, ico, avif, bmp |
| `font` | ttf, otf, woff, woff2, eot |
| `audio` | mp3, wav, ogg |
| `videos` | mp4, webm, ogv |

The import and publish allowlists are **derived** from it: the structural and text types an export legitimately carries — `json`, `css`, `js`, `mjs`, `map`, `txt`, `xml`, `csv`, `pdf` — plus every extension above. So a type is never uploadable but unimportable, and adding a media type widens all three gates in one edit. The structural types are import and publish only: there is no media category to put a `.json` or a `.pdf` in, so uploading one is refused.

An extension also needs a detected-MIME entry for an *upload* of it to succeed — the extension names the door, the server-side type detection is the lock. That list is built into the engine, not the policy file, so an extension added to the taxonomy there uploads only when its detected type is one the engine already accepts for its category. Import and publish do not use that list: import checks content against the format's signature instead, and publish checks the extension, on files that entered the project through one of the other two gates, and cleans each SVG once more: one it cannot clean stays out of the build, which names it.

### Changing the limits and the lists

The defaults are built into the engine and apply with no configuration at all. To change them, copy `<secure>/management/config/import-policy.php.example` to `<secure>/management/config/import-policy.php` and edit the values — that file carries the taxonomy, both extension allowlists, and the limits.

The kinds of setting merge differently:

- **The taxonomy** (`asset_extensions`) merges **per category**. A category you omit keeps its default; a category you supply has its list replaced. The four categories are fixed, because each needs a `public/assets/<category>/` directory that only project creation makes — an unknown category key is ignored rather than invented, and an empty list is treated as "not configured" rather than as a way to disable a category.
- **The two allowlists** (`import_extensions`, `publish_extensions`) default to the derived list and follow the taxonomy. Supplying one **pins** that gate to exactly what you wrote — it replaces the default outright, so you can narrow as well as widen (an empty list is ignored, as it is for a category), and it will no longer follow a later taxonomy change.
- **Limits** merge **per key**: a limit you omit keeps its default, and a value that is not a positive whole number is ignored.

If the file is absent or malformed, the built-in defaults stay in force; the policy never fails open. A syntax error in it is recorded in the server error log rather than taking every import down, so the mistake is discoverable.

### How an entry's content is checked

Passing the extension gate is not enough: an entry's bytes must match what its name claims, so a name cannot lie about what a file is. What that means depends on the class of file.

**Text types** — `json`, `css`, `js`, `mjs`, `map`, `txt`, `xml`, `csv`, `svg` — may never open a PHP block, unless the entry is a file the site reads (see above). All three spellings are refused, not only the long one: a server with short tags enabled executes the shorthand forms too, and file-type detection reports only the long form as PHP source. A file the site reads is exempt because no web server serves it and the engine writes its values into generated PHP only as string literals, so a page that displays PHP code can be exported and imported again. A `.json` entry must also parse as JSON, and an SVG is run through the same sanitiser the upload path applies, so what lands on disk is the cleaned markup rather than the bytes uploaded. A `.css` entry must also pass the scan every command that writes CSS into a stylesheet runs — the one `editStyles` documents in `help` — so a stylesheet the editor refuses cannot arrive by archive either.

**Binary types** must match their format's signature, where one is known. A format may list several signatures: alternatives at the same position (a GIF begins either `GIF87a` or `GIF89a`), and requirements at different positions that must all hold (a WebP and a WAV share the same container marker and are told apart only by a second marker further in). Formats whose signature is ambiguous or absent — avif, mp4, mp3 — are not signature-checked; they, like every binary type, must not be detected as text at all, which is the shape a disguised payload takes.

A binary entry that *looks* like it opens a PHP block gets one further test: it must also be detected as a real file of a named format, and reported as binary content. That conjunction is what separates a genuine image from a disguise. A few honest bytes followed by a script is detected as plain text, as nothing in particular, or as a named format that is simultaneously reported as ASCII — and is refused. A real image or font is detected as itself and reported as binary, and is accepted even though the byte pattern appears in it by chance, which it does in roughly one real file in twenty-five.

What this deliberately does not refuse is a genuinely valid image with script bytes appended. It cannot be told apart from an ordinary large image by inspecting bytes, and it is inert: no extension either allowlist permits is mapped to an interpreter, so the file is served as the image it is. The control that holds there is the allowlist itself, not the content check.

A refused entry is skipped and reported under `security.skipped_disallowed`, with its reason when the content check or the hidden-path rule refused it; the rest of the archive still imports — unless it is a file the site reads or a stylesheet, which refuses the whole archive (see above).

## Calling the API

Any HTTP client works. A person's call needs **both halves** of their session —
its cookie and its token — so a command-line client signs in once into a cookie
jar and then sends that jar alongside the header on every later call. Sending a
session's token alone is answered `401 auth.unauthorized`. A program that calls
for a person without signing in as them does it by a token of its own, in the
header alone: *Connecting an agent*, above.
`a7k2m9pqx` below stands for the project id in the URL marker.

```bash
# Sign in once, at the account door. -c writes the session cookie into the jar;
# the response body carries the session token that pairs with it (data.token).
curl -c jar -X POST \
     -H "Content-Type: application/json" \
     -d '{"login":"your-username","password":"…"}' \
     https://your-domain/management/account/signIn
TOKEN="…data.token from that response…"

# List routes — the jar (-b) AND the header, on this and every call below
curl -b jar -H "Authorization: Bearer $TOKEN" https://your-domain/management/p/a7k2m9pqx/getRoutes

# Add an exact route (POST + JSON body). The page's title is not set here —
# `route` is addRoute's only required parameter; use editTitle for the title.
# Send `"skipExisting": true` to get 200 with `skipped: true` when the route exists.
curl -b jar -X POST \
     -H "Authorization: Bearer $TOKEN" \
     -H "Content-Type: application/json" \
     -d '{"route":"about"}' \
     https://your-domain/management/p/a7k2m9pqx/addRoute

# Add a parameterised route — the ':slug' segment captures what stands there in
# the URL at request time (one template serves many URLs). In the page's text, its
# title or an attribute, {{param:slug}} writes the value. See ARCHITECTURE §6.3
# for the matching algorithm + how params flow to PHP / qs.js.
curl -b jar -X POST \
     -H "Authorization: Bearer $TOKEN" \
     -H "Content-Type: application/json" \
     -d '{"route":"products/:slug"}' \
     https://your-domain/management/p/a7k2m9pqx/addRoute
# Response data may carry a 'warnings' array when the new ':name' stands beside exact
# siblings, which keep their own addresses (curated landing + param catch-all is
# supported and not blocked — the warning surfaces intent so the user can confirm),
# or beside another ':name' at the same depth, where the first one declared wins.

# Read the live spec for a command — help is public, so no jar and no header
curl https://your-domain/management/help/addRoute

# Attach a server-side data resolver to a route (single — scalar shape).
# Body shape: {route, resolver}. The resolver fires once per request,
# server-side, before the page template renders (with cacheTTL, the same
# inputs within that many seconds are answered from the cache). The route
# must exist (addRoute) and the endpoint be registered in the project's API
# registry (addApi). Set delivery to server to keep the exposed values
# out of the page's browser scripts. Omit delivery or use browser to share
# them. Sign-in resolvers refuse delivery.
# Put kind, endpoint, inputs, expose, delivery, cacheTTL, onMiss, provider
# and callback_url inside resolver. Each misplaced field is named in errors[].
curl -b jar -X POST \
     -H "Authorization: Bearer $TOKEN" \
     -H "Content-Type: application/json" \
     -d '{
       "route": "products/:slug",
       "resolver": {
         "endpoint": "@products-api/get-product",
         "inputs":   { "id": "param:slug" },
         "expose":   { "product": "data.product" },
         "cacheTTL": 300,
         "delivery": "server"
       }
     }' \
     https://your-domain/management/p/a7k2m9pqx/setRouteResolver

# Same command, multi-resolver shape (array). Resolvers fire concurrently
# via curl_multi_*. Save is REJECTED with reason 'collision' if any two
# resolvers expose the same key: give each a name of its own. Each value is then
# also there by its resolver's place, under that same name ({{resolved:r0.productA}} /
# {{resolved:r1.productB}} in templates, window.QS_RESOLVED_BY_INDEX.r0.productA /
# .r1.productB in JS).
curl -b jar -X POST -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" \
     -d '{
       "route": "compare/:a/vs/:b",
       "resolver": [
         {"endpoint":"@products-api/get-product","inputs":{"id":"param:a"},"expose":{"productA":"data.product"}},
         {"endpoint":"@products-api/get-product","inputs":{"id":"param:b"},"expose":{"productB":"data.product"}}
       ]
     }' \
     https://your-domain/management/p/a7k2m9pqx/setRouteResolver

# Patch one resolver slot in a multi-resolver route (the `index` param
# targets a specific slot). Same command supports append (index === length),
# remove (no `resolver` body + `index`), and clear-all (no `resolver` + no
# `index`) — see help/setRouteResolver for the full body-shape matrix.
curl -b jar -X POST -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" \
     -d '{"route":"compare/:a/vs/:b","resolver":{"endpoint":"@products-api/get-product","inputs":{"id":"param:a"},"expose":{"productA":"data.product"}},"index":0}' \
     https://your-domain/management/p/a7k2m9pqx/setRouteResolver
```

## Internals

- Command handlers live in `<secure>/management/command/<command>.php`, one file per command.
- The whitelist of valid commands is `<secure>/management/routes.php` (160 entries — this file is the single source of truth for which commands exist).
- Shared helpers live in `<secure>/src/functions/utilsManagement.php` (e.g., `varExportNested()`, `SPECIAL_PAGES`); the access check (`qs_caller_allowed()`, or `qs_caller_may()` for one command) and the reader of a command's category (`getCommandCategory()`) live in `<secure>/src/functions/AuthManagement.php`.
- A member command's file holds its name and one call, `qs_member_verb()` (`<secure>/src/functions/memberVerbs.php`), whose table `QS_MEMBER_VERBS` says whether it acts in a project, which fields it takes and of what kind; the answer is the user interface's (*Project members* and *Your own memberships*, above).
- An unknown command answers whoever is signed in `404` with code `route.not_found` (anybody else, the `401` of any command) and echoes back the name that was requested, so a typo is diagnosable. It does **not** enumerate the commands that do exist — `help` is where the catalogue lives, and it is a deliberate decision to publish it there rather than from every mistyped call.
- Internal callers (a workflow's declared data requirements, which the editor's Workflows tool gathers, and the workflow engine's help lookups) bypass the HTTP layer and invoke commands through `<secure>/src/classes/CommandRunner.php`. CommandRunner carries a **hardcoded read-only allowlist** of 25 commands it will execute internally — reads and audits, mostly `get*` / `list*` but also `help` and the `analyze*` / `validate*` / `checkStructureMulti` inspectors. Membership and other mutating commands are not on it.
- When an internally-invoked command throws, the caller gets the command name and a fixed message. The exception's own message, file and line go to the PHP error log instead — unless the install declares itself development, in which case the real message is passed through (see *File paths in a response are relative*).
- **CommandRunner asks nothing about who calls, so whoever reads a project through it asks first.** A workflow's declared data commands go through the access check together, for the request's own caller in the targeted project, before any of them runs; one refused leaves its refusal where its data would be. The allowlist is the second line: it holds only commands of `content.read` or of a category open to anyone signed in, and nothing adds to it while the engine runs, so a caller that forgot to ask would hand out nothing another category keeps apart. Command history and backup listings are deliberately absent.

## Command history storage

Every successful command is appended to the day's file, except `getCommandHistory` itself
and the reads that belong to no project, and so is the one refusal that names an authenticated caller:
`403 auth.forbidden`, which records that somebody who was signed in asked for
something they may not run on this project. An agent that calls for a person
([ARCHITECTURE.md](ARCHITECTURE.md) §3) leaves a line for whatever it was refused
(*An agent's refusals*, below). A command whose answer is a
file rather than the JSON envelope (a download: `downloadExport`, `downloadBuild`,
`exportProject` without `save`, `getSiteMap` answering as text) is recorded when
the request ends, with its HTTP status and the code `operation.streamed`, the log's
own word for an answer that carries no code; its `duration_ms` includes sending the
file. A record holds the command, the caller, the result, the timing, and **what the
command was asked for** — `params` beside `body`:

| Field | Holds |
|---|---|
| `publisher` | Who ran the command: `{user_id}` and never a person's name. `getCommandHistory` answers it as `{user_id, name}`, the name being the one that person has as the history is read, `null` once their account is gone; its `user_id` filter keeps one person's commands (the whole id), their agents' included. **When an agent called for them, `agent` stands beside,** `{id, name}`, the name it had at the call: the line keeps both, so an agent that has ended is still named. The answer gives it as it is written, and the `agent` filter keeps one agent's commands (its whole id). A line without that member was the person's own. |
| `result` | `http_status` and `code`: the answer's status and code, or `operation.streamed` for a download. |
| `body` | The decoded JSON body or a media upload’s form metadata, credential-shaped keys redacted, a command's secret parameters (*Secret parameters*) and a member command's note replaced whole, and an address a person types cut to its scheme, its server and its path. `null` when the command's body is never recorded (see *What is recorded, and what is stripped* below). |
| `params` | The request's **non-body** arguments, or `null` when there are none. `params.url` is the ordered URL path segments (`getStructure/page/home` → `["page","home"]`); `params.query` is the query string, redacted the same way a body is. Commands like `getStructure` carry no body at all, so this is the only record of what they operated on. |
| `last_of_hour` | `true` on the refused line that took the last of its hour's places (*Refused lines have a bound*, below). No other line has it. |

⚠ Redaction matches **key names**, so it covers `params.query` exactly as it covers
a body. **URL path segments are positional and have no keys, so nothing can match
them.** No command takes a credential in its path: every URL
parameter on the surface is an identifier. What is typed there after the name of a
command that takes a secret, or of a member command, neither of which reads anything
there, is recorded as sent, `[redacted]` for each part. A command on the body deny-list
has its parameters suppressed as well as its body.

**An agent's refusals are written, and hold nothing that was sent.** A person reads a
refusal on their screen as it happens; an agent's is read by nobody unless it is
written. So each command an agent asked for that did not succeed leaves a line, whatever
the reason: a right it does not have, a project another change is holding
(`409 project.being_changed`), a limit it has reached, a field that is wrong, a crash. The
line holds the command, the method, the status and the code, the person and the agent.
`params` and `body` are `null`, whatever was sent, and a `method` that is none of `GET`,
`HEAD`, `POST`, `PUT`, `PATCH` and `DELETE` is `null` too. What is answered before the
request is one of a command leaves no line, an agent's no more than anybody's: a command that
does not exist, a method the command does not take, a body too large for the server or that cannot be read, a request from a page
of another origin, a caller nobody recognizes, a project named by what no project can be.

**Refused lines have a bound: two hundred an hour** for a person's own, and two hundred for
each of their agents, counted apart. A command refused for a right the caller does not have
counts in no window of the write rate, so a script that asks for ever would otherwise make a project's history grow for as long. The hour
begins with its first refused line. The line that takes the last place says so,
`last_of_hour`, and the following ones are not written until the hour is over. A command that
succeeds is written whatever the count.

The store is **partitioned by project**, so a project's audit trail is readable
only by someone who holds the `history` category **on that project**:

```
<secure>/logs/p/<projectId>/commands_<YYYY-MM-DD>.jsonl   one directory per project
<secure>/logs/_global/commands_<YYYY-MM-DD>.jsonl         commands that target no project
```

**One entry per line.** A day file holds one JSON object per line, each ending with
a newline, and an entry is appended: the file is never read to write it, so what a
command costs to log does not grow with the day. Writers take a small `.lock` file
beside the day file for the length of one line, so two entries are never mixed; an
entry that cannot be written (its folder, its lock or its file unavailable, or the
lock not free within half a second) leaves a line in the server's error log saying
which file and why. A reader takes every whole line and leaves a last line still
being written.

- `getCommandHistory` and `clearCommandHistory` read and delete **only** inside the
  directory of the project named by the URL marker. Clearing one project's history
  can never touch another's, and there is no query that spans projects.
- **The `command` filter keeps every command whose name holds the text,** capitals
  aside; with `exact` true, that command alone: `build`, without `getBuild` and
  `deleteBuild`. `exact` is false unless it is sent, and filters nothing without
  `command`.
- **`changes_only` leaves out the commands that only read.** With it true, what stays is
  every command that counts against the write rate, refused or not, and `pagination`
  counts what stays. `testApiEndpoint` and `getRepeatEntry` are among them: they change
  nothing in the project and ask another server. A name that is no command any more, in
  an older line, stays too. It is false unless it is sent, and nothing less is recorded.
- **One question reads 366 days of history at most.** `getCommandHistory` reads the
  days from `start_date` to `end_date`, both included: without the first it begins
  seven days before today, and without the second it ends today. Only the days that have
  an entry count, so a range of any length is answered while no more than 366 of its
  days have one. A range that holds more answers `400 validation.invalid_date`, its one
  entry in `errors` giving the `reason` `too_many_days`, `days` (how many it holds) and
  `max_days`: ask for one range after another. A date that is no day of the calendar
  answers the same code, with the `reason` `no_such_day`.
- **Clearing is day-granular.** A day is a whole file, and its date comes from the
  **file name** — not from any record's own `timestamp`. Days are removed strictly
  *before* the `before` date, and a future date is refused, so the day in progress
  can never be cleared. Editing a record's timestamp does not move it to another
  day. The preview returns `stored_days`, every day the project holds, so a caller
  told "0 files" can tell whether the date was wrong or there is simply nothing
  older.
- **Deleting a project deletes its history with it.** A project id is a folder name,
  so the directory is purged on `deleteProject`, and a new project is never given an
  id whose log folder exists: no project starts with another's trail. The deletion event itself is
  recorded in `_global`, since the project it refers to no longer exists.
- **The operator's `log-prune` removes old days.** Run on the server
  (`<secure>/tools/`, whose README says how), it removes the day files older than an
  age, 90 days unless told otherwise, in every project's directory and in `_global`,
  and the directory of a project that no longer exists. Whether and when it runs is
  the operator's choice.

### A project is deleted whole or not at all

`deleteProject` works in three steps, and loses nothing of the project before the last. A project deleted with its owner's account goes the same way:

| Step | What happens | When it fails |
|---|---|---|
| 1. Set aside | The project's folder takes a hidden name, by one rename. From then on nobody reaches the project. | `409 project.busy`, and nothing has changed. Windows refuses the rename while any program holds a file of the project open; the command waits about a second for it first. A web server that may not write in the projects' folder gets the same answer, and `data.hint` says both. |
| 2. Told | The user interface is given the project's name and who deletes it, when it keeps members, then told that the project is gone. The shipped one forgets its roster, takes it out of the projects, the stars and the selection of everybody the roster names, and leaves a notice to each member, to whoever was invited and to whoever had asked to join, never to the one who deleted it. | The folder is put back under its name, whole, and the answer is `500 server.internal_error`. |
| 3. Removed | The files go, then the project's cached size, the answers its pages kept and the history above. | The project is deleted all the same: `200`, with what is left in `data.survived`. |

```json
{
  "status": 409,
  "code":   "project.busy",
  "message": "The project is in use: one of its files is held open. Nothing was deleted. Try again in a moment.",
  "data": {
    "project": "a7k2m9pqx",
    "hint":    "…"
  },
  "errors": []
}
```

`survived` is what could **not** be removed in the third step, and is there still, 50 entries at most: a
file held open by another process, or one the web server has no permission to
unlink, and each folder left standing because of it, up to the project's own (`.`).
Its paths are relative to the project, never absolute. No command reaches those
files: whoever runs the server removes the folder that holds them, which the
server's error log names. A deletion cut short by the server process itself is
theirs to finish or to undo too ([PROJECT_STRUCTURE.md](PROJECT_STRUCTURE.md), *A folder
named `.removing-<projectId>`*).

### What is recorded, and what is stripped

Each entry holds the command, the HTTP method, the caller (their user id alone, and the
agent that called for them when one did),
the response status and code, the duration, and the request body. **Credentials are
never stored.** Sanitization is deny-by-default and command-independent:

- Any body key whose name looks like a credential — `password` (in French, German,
  Spanish, Portuguese and Dutch too), `pwd`, `secret`, `token`, `bearer`, `jwt`,
  `credential`, `key`, `apiKey`, `privateKey`, `accessKey`, `clientKey`,
  `consumerKey`, `subscriptionKey`, `appKey`, `authKey`, `accountKey`,
  `licenseKey`, `masterKey`, `signingKey`, `service_role_key`, `appid`, `app_code`,
  `auth`, `authorization`, `signature`, `sig`, `salt`, a session's id (`session_id`, `sessionId`, a bare `session`
  or `sid`, a session cookie's own name), `cookie`, each in any spelling and with
  another word beside it (`aws_access_key_id`, `X-Sig`) — has
  its **value** replaced with `[redacted]`, at every depth of a nested body. A
  matching key discards its entire value, so an `auth` or `credentials` object is
  removed whole rather than walked into. The key itself is kept, so the trail still
  records *that* a credential was submitted. An ordinary word that only holds the
  letters of one is recorded as it is: `passengers`, `passport`, `compass`,
  `keepAssets`, `design`, `user_key`, a count of tokens (`max_tokens`),
  `designTokens`. A name of more than 200 characters counts as one of the first.
- Signing in and out and registering are no commands: the account door, which
  answers them, leaves **no entry here at all**. Their bodies carry only
  credentials, and the acts themselves belong to an account rather than to a
  project — the shipped implementation records them in the security trail below
  instead. The command log is not where a record of sign-ins lives.
- `uploadMedia` records the source URL or shipped photo name, and any description
  or alt text sent in its body. The uploaded file stays out of the log.
- An address a person types — `uploadMedia`'s `url`, `addApi`'s and `editApi`'s
  `baseUrl`, `getSiteMap`'s and `setSiteMapConfig`'s `baseUrl`, `setSiteMapConfig`'s
  `customUrls`, `setPrivacyHost`'s `host` and `privacyUrl`, `setPrivacyOperator`'s
  `noticeUrl`, `setApiKey`'s and `testApiEndpoint`'s `origin` — is recorded as its
  scheme, its server with its port and its path, in the body and in `params.query`.
  A name and a password before the server, the
  query and the fragment are left out, and the entry says which after the address:
  `https://example.com/a.png [left out: credentials, query]`. The address is read
  with the whitespace around it removed, and something of it is kept only when a
  server is found in it: an address that names a scheme and no server, a text with
  no server that holds an `@` anywhere, or one that cannot be read as an address,
  is recorded `[address left out]`; a text with no server and no `@` is a path of
  the site, kept as such. The key-name rule above cannot see a password or a key
  written inside an address, so the address is cut instead.
- `editStyles` records stylesheets over 5,000 bytes as their length and a 500-byte
  preview, whether submitted as `content` or `css`.
- A command's secret parameters (*Secret parameters*) are recorded as `[redacted]`
  whole, in the body and in `params.query`, whatever names they hold inside: an
  extra header of a test call, or its body, is keyed by the author. So is each part
  typed in the address after such a command's name, where a secret put by mistake
  would have no name to know it by.
- A member command's `note`, what a person writes to another, is recorded as
  `[redacted]`, in the body and in `params.query`: the entry says that one was
  sent, never what it held. So is anything sent under a name the command does not
  take, the name with it, and anything typed in its path, where a note may have been
  put by mistake.
  The other fields it takes, the ids and the roles among them, are recorded as sent.
- A number too large for PHP to hold is recorded as `[number out of range]`.
- Last, once every rule above has read the whole body, one that still weighs over
  20,000 bytes as JSON is shortened: a field of more than 2,000 bytes becomes its
  size (`bytes`), its first 500 characters (`preview`) and a `_note`. The shorter
  fields stay whole, so the entry still says which page or which language was
  written.
- One entry has a most, whatever was sent: 60,000 bytes for the body as the file
  writes it, 10,000 for the path's parameters and 10,000 for the query's. Past
  that, a body or a query keeps the fields the command takes, the shortest first,
  then the others in the order they were sent, each whole or not at all, and says
  how many were left out in its `_note`; a list of path parameters says it as its
  last item.

Because the rule keys on the *shape of the body* rather than on a list of known
commands, every command carrying a credential is protected, whatever its name.
Keys that merely resemble the pattern
are redacted too (a `tokenSource` pointer, for instance); erring toward redaction is
deliberate.

### The `_global` bucket — operators should manage this directly

Some actions belong to no project, and their records go to `<secure>/logs/_global/`.
**No API command reads this directory.** It exists so those actions leave a
forensic trail rather than going unrecorded; there is no installation-wide
administrator role to expose it to.

**What is written there is the project lifecycle, what a person changes of their own memberships, and the refusals no project can hold:**

| Recorded | Why it has nowhere else to go |
|---|---|
| `createProject`, `importProject` | The project does not exist yet when the command runs. |
| `deleteProject` | Rerouted here by the logger when the project's own directory is already gone, so the audit of a project's death outlives the project. |
| `acceptInvitation`, `declineInvitation`, `leaveProject`, `requestToJoin`, `withdrawRequest`, `dismissNotice` | Whoever runs them belongs to no project yet, or no more: they name their project in a field, not in the address. |
| A `403 auth.forbidden` with no project to file it under | `createProject` or `importProject` refused to somebody who may not create a project, or any command sent for a project that does not exist. |
| What an agent is refused, with no project to file it under | A command that targets no project, one of the reads below included, or one of a project sent with no project named. |

**Global-scope READS are deliberately not written.** `listProjects`, `help`,
`getLanguageList`, `listSiteTemplates`, `listMyMemberships`, `listMyInvitations` and `listMyProposals` answer without changing anything, and a bucket nothing reads is not the place for
a poll: the panel calls them constantly, and their records would be the bulk of
what accumulates. Dropping them is a signal decision, not a privacy one — nothing
in those entries is sensitive.

Because nothing serves it, `_global` is the operator's to manage. `log-prune`
removes its day files older than an age, 90 days unless `--days` says otherwise, as
it does every project's, and the operator can run it from cron (see `<secure>/tools/README.md`). Treat
the files like any other server-side log: archive what your retention policy asks
you to keep longer before that (each line is one JSON object, and nothing references
the files). Credentials are stripped before writing (see above), but the entries still
say, by user id, who did what and when.

## The security trail

Some things that matter are not commands and never touch a project: signing in,
failing to sign in, signing out, creating an account, changing a password,
deleting an account, connecting an agent and ending it. They are answered at the account door, so they cannot reach
the command log. Accepting or declining an invitation and leaving a project are commands,
with their line in the `_global` bucket (above), and they say who can reach a project, so
they are written here too. These events are written by the implementation of the user
interface that answers them: the shipped one writes each below, through the engine's
writer (`qs_security_log()`, `<secure>/src/functions/securityLog.php`); a
deployer's own implementation writes what it chooses, here or in a record of its
own. A project that is gone is written by the engine, whichever implementation there
is. The panel's sign-in, registration, first-run and account pages ask the door,
so what a person does there is written the same way as what a script does.

They are written to an installation-wide trail of their own:

```
<secure>/logs/_security/security_<YYYY-MM-DD>.jsonl
```

One entry per line, written as the command log's are (above).

| Event | Written when |
|---|---|
| `auth.signin_success` | A sign-in succeeded. Records the account; never the session's id or token. |
| `auth.signin_failure` | A sign-in was refused. Records a keyed digest of the username that was tried — never the username itself, so a password typed into that field never reaches the file either — and whether the refusal was the limit's wait (`reason`: `invalid_credentials` or `throttled`); never the password, and never whether the username exists. |
| `auth.signout` | A session was ended, and whether every other session of the account went with it. |
| `auth.unauthenticated_request` | A call arrived at the API without a usable session. Records the command that was reached for, which is unvalidated — it is what the caller typed. |
| `account.created` | An account was created. `via` says how: `self_registration` (the door's `register`, which the register page asks) or `first_run` (the door's `firstRun`, which the first-run page asks). |
| `account.password_changed` | A password was changed, every other session of the account ended. |
| `agent.changed` | A step of an agent's life (*Connecting an agent*). Records the agent's id and `action`: `linked` (its connection code made), `asked` (a program came with it), `second_asker` (another one did, once for a code), `confirmed`, `refused`, `connected` (its token given), `relinked` (connected again), `budget_changed` (with the new number, `changes`), `disconnected` (by its person), `removed` (one that had ended, out of the list, by its person), `ended_itself`, or an end nobody asked for, written the first time it is seen: `ended_unused`, `ended_last_end`, `ended_signed_out` (a password change, or signed out everywhere), and for a connection that was never made, `ended_no_request`, `ended_no_answer` or `ended_not_fetched`, the step that ran out. Never a code, a token, the number compared, nor the name its person gave it. The address of `asked`, `second_asker` and `connected` is the program's, and not its person's. An `ended_…` line holds the end's own time, `ended_at`; its address and its browser are those of whichever request was the first to see it, a stranger's sometimes, and `ended_itself` alone is the program's own. |
| `account.deleted` | An account was deleted, with how many memberships and invitations went with it, and the ids of the projects deleted with it when there were some (`projects_deleted`). Written once the record is gone, just before the session ends. Nothing else says that the account was deleted; what was written before, here and in the command history, still holds its id. |
| `project.deleted` | A project is gone, whoever deleted it: by `deleteProject`, with its owner's account, or by the user interface for another application, the actor then being nobody. Records the project's id. Written before its files go, since its own history goes with it. |
| `membership.changed` | An invitation was accepted or declined, or a member left a project. Asking to join, withdrawing a request and dismissing a notice grant nothing and are not recorded here. |
| `auth.throttle_unavailable` | The store of the sign-in's, the registration's or the search's limit (`findPeople`) could not be read or written, so an attempt waited 2 seconds and went ahead. Records which store (`login`, `registration` or `lookup`). Written once per such attempt, so a store left broken is seen. |

Each entry holds the event, the time, the user id of the account it is about when one is
resolved (`actor`, which holds no name; its `agent.id` says which agent called for that
person, when one did, and never what it was called, which the person typed: the account's
owner can say which one it is, while it is in their list or where a history names it), the request's source address and user agent,
and event-specific detail. **No
credential is ever written** — details go through the same deny-by-default
redaction the command log applies, so a password or a token cannot reach the file
under any detail field; and every detail field is chosen by the code that writes
it, never copied from a request, so a session id never reaches it. A record that cannot be written
never fails the request it describes: the sign-in still succeeds or fails on its
own merits; an entry that cannot be written, its lock not free in time included,
leaves a line in the server error log instead.

The digest a refused sign-in records is an HMAC keyed with a per-install secret of
the shipped implementation, `<secure>/data/user-examples/trail-key.txt`, which it
writes the first time it needs it and never regenerates; git ignores the folder.
While that key can be neither read nor written, a refused sign-in is recorded
without its digest. Repeated failures against one name share one digest, but nobody
without that file can test a guess against it — so keep it out of wherever the
trail's files are copied.

**No command reads this trail.** It is installation-wide,
and authority in QuickSite is per project — no role could be entitled to it. The
operator reads the file on the server, the same reasoning that makes the session
sweeper a script rather than a command. The operator's `log-prune` removes its day
files older than an age, 365 days unless `--security-days` says otherwise; treat it
like any other server-side log, and archive what your retention policy asks you to
keep longer before that.

## What is deliberately not a command

The command surface is a CLI for **developing a project**, with what a person does about
their own memberships beside it. Several other kinds of thing are served elsewhere — they are listed here
because this is where people look for them, not because they are part of this API.
Signing in and out, registering, changing your password, deleting your account,
listing your sessions, and connecting an agent and ending it are none of them either: they are the account door's
(*Authentication*).

Your storage total is served by the panel's own endpoint, `/admin/api`, which authenticates a person
as a command does: the session cookie **and** the session token as `Authorization: Bearer`; a request
from nobody is answered `401` with `WWW-Authenticate: Bearer`, as a command is. Its answer is not
the envelope: `{"success": true, "data": {…}}`, or `{"error": "…"}` for a refusal, with the HTTP
status. Its `data` holds the total, what makes it up, what is left of it where there is a limit, and each project
charged to you with its sizes; it is `null` where the installation's user interface keeps no storage. The
total is a reading, so any method but `GET` is refused `405`. What each of your agents has spent of its number
of changes is served there in the same way, by the agent's id: the engine counts it, so the account door's list doesn't
hold it; it is `null` where the installation offers no such list. The endpoint is the panel's
own, so a request another site's page sent is refused `403`, under any method and whatever the CORS
settings allow; and so is every request of an agent that calls for a person (*Authentication*), which uses
the commands.

The same endpoint gives the visual editor what opens a project's pages on the project's own host, where
the installation declares its hosts ([ARCHITECTURE.md §7](ARCHITECTURE.md), *Previews on hosts of their
own*). `POST /admin/api/p/<projectId>/preview-ticket` answers `{"ticket": "…"}` in `data`: it serves once,
within a minute, at that project's host alone. No command stands for it: reading a project's preview is
what everybody it belongs to may do, whatever their role. Anybody else gets one `403`, whether the
project exists or not, and any method but `POST` a `405`. The ticket is a file in `<secure>/tmp/`: where
the server closed that folder to PHP, the answer is a `500` with the code `server.data_folder_closed`,
whatever the project (*A folder the server closed*). On an installation of one address there is no such
name, and it answers `404`.

It also says which agents are changing a project, for the same members and with the same `403`, on every
installation. `GET /admin/api/p/<projectId>/agents-working` answers in `data`:

| Member | What it is |
|---|---|
| `working` | each agent whose last change of the project is less than two minutes old and that has not disconnected itself since, the last to have changed something first: `name`, its own as it was then; `person`, the display name its person has now, `null` once their account is gone; `yours`, whether that is you; `left`, for how many seconds more it is said to work when it changes nothing else, 1 to 120: a client that is answered no more stops saying it then |
| `changed` | the last change of any agent, at work or not: `ago`, how many seconds ago, and `mark`, four characters that tell it from the change before, but for one in 65,536, so that a client knows whether it has seen this one. `null` when the end of today's history and of yesterday's hold none |

A change is a command that succeeded and that the write rate counts, a backup or an export among them. What the command was, and anything
else of the history, is `getCommandHistory`'s to answer, to whoever may read it. Both members are empty
where the installation's user interface knows no agents. Any method but `GET` is refused `405`.

Every other row of the table below is the account door's, listed here for the same reason:
it answers as the door's tables say, in the envelope (a POST another site's page sent is refused
`403 request.cross_site`). An installation's user interface may not offer every one of them.

| You want to | Endpoint |
|---|---|
| See your storage total | `GET /admin/api/space-usage` (`?refresh=1` to re-measure) |
| See what each of your agents has spent of its number of changes | `GET /admin/api/agents-spent`, `data: {spent: {<id>: <number>}}` |
| Read how much you may keep, and what counts against it, without the projects | `GET /management/account/allowance` (the account door) |
| Show a project's pages in the visual editor, where each project has a host of its own | `POST /admin/api/p/<projectId>/preview-ticket` |
| See whether an agent is changing a project now | `GET /admin/api/p/<projectId>/agents-working` |
| Look someone up to invite them | `POST /management/account/findPeople` — `{display_name}` (the account door; their whole public display name, in any case; answers `{user_id, name}` matches, never the private username) |
| Keep, read or forget the people you have worked with | `POST /management/account/addContact` — `{user_id, display_name}`, `POST /management/account/listContacts`, `POST /management/account/removeContact` — `{user_id}` (the account door; your own list, which the panel adds to when you invite or propose somebody, so you need not type their exact name again) |
| Change which project the panel edits | `POST /management/account/selectProject` — `{project}` (the account door) |
| Star or unstar a project in your own project lists | `POST /management/account/starProject` — `{project, starred}` (`starred` true or false; the account door) |
| Choose the panel's simple or advanced menu | `POST /management/account/setPreference` — `{name: "menu_mode", value}` (`simple` or `advanced`; the account door; it decides which entries the menu draws, and grants or refuses nothing) |

**Why these and not others.** Managing the account you sign in with, and choosing
what your panel shows, are operations on an *account* — they say nothing about a
website, and a headless client scripting a site's structure has no use for them.
Who works on a project is another matter: both sides of a consent are commands, the
project's (see *Project members*) and the person's (see *Your own memberships*), so
a client without the panel can accept the invitation it needs to work.

**Not being commands relaxes none of their rules.** With the shipped implementation of the
user interface, which answers the search and the contacts, a caller can rely on this:

- **A private login username is never returned by any of them.** The search takes a
  display name alone, and answers display names and user ids.
- **The search is no directory.** It finds a whole name, never a part of one, and
  each person may make so many in a window (*Authentication*), whatever each finds.
- **Your contacts are a record of what you put there, never a directory.** The list
  holds only the people you added, which the panel does once you have named somebody
  to a project, and it is read back exactly as it was stored: `listContacts` takes no
  field, and `addContact` does not ask, nor say, whether that account exists. So
  nothing on the list can tell you anything you did not already know, and neither
  can be turned into a way of asking whether an account is real. The display name
  shown is the one recorded at the time; the `user_id` beside it is what an
  invitation actually uses. A deleted account is taken off every list as it is
  deleted, so the list is still never checked against the accounts when it is read;
  one that could not be written then keeps a line that names nobody, and an
  invitation to it is refused.

None of them leaves an entry in the command log or counts in the write rate: they are
not commands.

## See also

- [docs/ARCHITECTURE.md](ARCHITECTURE.md) — where the API sits in the three-layer model.
- [docs/WORKFLOW_SYSTEM.md](WORKFLOW_SYSTEM.md) — how multi-command workflows compose API calls.
- [docs/PROJECT_STRUCTURE.md](PROJECT_STRUCTURE.md) — on-disk layout.
