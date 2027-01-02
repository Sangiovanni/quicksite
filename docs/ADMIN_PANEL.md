# QuickSite Admin Panel

> Canonical reference for the admin panel's JS architecture, boot flow, and module map. See [ARCHITECTURE.md](ARCHITECTURE.md) for the system-level overview, [WORKFLOW_SYSTEM.md](WORKFLOW_SYSTEM.md) for the workflow engine, and [COMMAND_API.md](COMMAND_API.md) for the API commands the panel calls.
>
> Every claim in this file was checked, one by one, against the code of release 1.0.0-beta.12.

The admin panel is a server-rendered PHP shell plus a set of vanilla JS modules loaded per route. There is **no module bundler**. Load order is controlled by `secure/admin/templates/layout.php` (a page's own scripts by its template, which the layout includes: §2) and is the single most important contract in the front end — reorder a `<script>` tag and the panel breaks silently.

State lives on a small set of `window.*` globals owned by core files. Cross-module signalling uses a handful of custom events (§4).

---

## 1. Layered runtime model

```
secure/admin/AdminRouter.php                 → route + auth + page gate
secure/admin/templates/layout.php            → shell + script loader
                                               injects window.QUICKSITE_CONFIG
secure/admin/templates/pages/<page>.php      → page shell + page-specific
                                               config injection
public/admin/assets/js/core/                 → the core modules (§5.1)
public/admin/assets/admin.js                 → window.QuickSiteAdmin singleton
public/admin/assets/js/components/           → colorpicker.js
public/admin/assets/js/pages/                → page controllers
public/admin/assets/js/pages/ai/             → AI sub-pages
public/admin/assets/js/pages/preview/        → visual editor subsystem
public/admin/assets/js/lib/css-refiner/      → CSS analysis library
                                               (consumed by optimize.js)
```

**The page gate.** Before anything of a page is written, `AdminRouter::allowedCommands()` asks the user interface which of all the commands you may run: one question about the edited project's, one about those of no project ([ARCHITECTURE.md](ARCHITECTURE.md) §3, *Roles and permissions*). A page the router's table `PAGE_PERMISSIONS` names opens for whoever may run at least one of the commands it lists (Media: `listMedia` or `uploadMedia`), and sends anyone else to the Dashboard, with a notice that does not name the page; any other page opens for anyone signed in, but the visual editor, which needs a project. Where the user interface keeps no members, *Project members* opens for anyone signed in too, and says so (§9.12). The editor's list of workflows is drawn from the same answer (§8.12).

**What you may do: one list, asked once.** That answer is part of the one list a page says and offers things by (`AdminRouter::access()`), which is complete before the page's first byte:

| Key | Holds |
|---|---|
| `commands` | every command you may run: those of the edited project, and those of no project; without the member commands where the user interface keeps no members (§9.12) |
| `role` | your role in the edited project, as the user interface says it (`listMyMemberships`, below); `null` when it says none. A page shows it; it allows nothing |
| `name` | your display name; `null` when the user interface knows none |
| `projects` | what a page needs to speak of a project other than the edited one: for each of your projects, whether you may run `getBuild` there on *My memberships* (its **Builds** button, §9.12), and `deleteProject` on the Dashboard (a project's bin in *My total space*, §9). Empty on every other page |

Nothing of a page asks again. A template reads the list through `secure/admin/functions/AdminHelper.php` (`adminAccess()`, `adminMayRun()`, `adminRequires()`), and the layout puts it in the page as `QUICKSITE_CONFIG.access`, where the scripts read it (`QuickSiteAdmin.canRun()` for a command in the edited project, `canRunIn()` for one of `projects`). The header's name and role are drawn from it. An element that needs commands names them (`data-requires-command`, one written `a|b` being either of two) and arrives hidden for somebody who may not run them all (`data-not-allowed`), so no menu entry, button or section shows and then goes; `admin.js` (`filterByPermissions()`) marks what scripts draw the same way. No template and no script compares a role's name or a rank: a section follows its command. What a page shows or hides decides nothing: the page gate opens a page, and each command checks its caller. Every page of somebody signed in asks one thing more before its first byte, where the user interface keeps members: your memberships, by `listMyMemberships` (`AdminRouter::myMemberships()`), from which the header's role and the menu's counts are drawn and which the scripts read as `QUICKSITE_CONFIG.memberships`. The *Project members* page asks who belongs to the project too (`AdminRouter::members()`, §9.12).

Where this file says what a viewer, an editor *and up*, an admin or the owner sees, it says what the shipped implementation's roles grant as shipped.

Three pages sit outside the authenticated shell: `/admin/login` (the sign-in), `/admin/register` (registration, only while the user interface offers it) and `/admin/setup` (the first run, while no account exists). Each draws a form and sends it by script to the account door, showing the answer in place; none posts to a page. The layout's head scripts, `QUICKSITE_CONFIG` (with no token), `api.js`, `utils.js` and `admin.js` load there too (not the header, `members-badge.js`, `panel-mode.js` or the `apiUrl` line, §2), and they are served with `Cache-Control: no-store`. What each shows, and when, is in §9.14; the door's names and answers are in [COMMAND_API.md](COMMAND_API.md) (*Authentication*).

One page sits outside the layout altogether: **the routes page**, which the router answers on an nginx server, at the panel's entry (`/admin/`, or `/admin/index.php`), to somebody who is not signed in. nginx reads no `.htaccess` file, and the panel's entry is the one address that reaches QuickSite whether or not the server block holds QuickSite's routes: every other address of the panel would be nginx's own 404. So the page asks each namespace's route from the browser, goes on to the sign-in or first-run page when they all answer, and says which are missing and what the operator runs when one does not (§9.14, *The routes page*). It is its own document (`secure/admin/templates/routes-check.php`, with `pages/routes-check.js`), loads the panel's stylesheet and nothing of the signed-in panel, writes nothing, and is served with `Cache-Control: no-store`.

---

## 2. Boot flow

`layout.php` emits `<script>` tags in this exact order:

1. Inline `<script>` — the language bootstrap. Reads the admin language from browser storage and may redirect before anything else runs.
2. `core/panel-words.js` → defines `window.QSPanelWords`, the one way a script reads a panel word; the layout then hands it the word sections every page's scripts read (`__adminWords()`: `common`, `nav`, `writeRate`, `shortcuts`, `panelMode`, `commands`, `roles`, and `door`, the account door's answers, which every page says a refusal of the door in).
3. `core/storage-keys.js` → defines `window.QuickSiteStorageKeys` (the registry of localStorage / sessionStorage key strings, §6).
4. `core/dom.js` → defines `window.QSDom`, in `<head>` so page scripts can use it at parse time; then `core/controls.js` → defines `window.QSControls` (the panel's edit, delete and close controls, §5.1).
5. `core/site-words.js` → defines `window.QSSiteWords` (the one list of a site's words, §5.1).
6. `core/searchable-select.js` → the type-ahead select widget.
7. `core/bubble.js` → the panel's hover bubble (§5.1, *Tooltips*). Defines no global: it listens on the document and builds its element on first use.
8. The page template, inside `<main>`: its own word sections (`__adminWords()`) and its page-specific module(s). Their scripts run here, before the config and `api.js`: at parse time a page module can use what steps 2 to 7 define, and it reaches the rest from `DOMContentLoaded` on. For preview pages, `preview-config.php` runs first and exposes `window.PreviewConfig`.
9. Inline `<script>` defines `window.QUICKSITE_CONFIG` (apiBase, adminBase, baseUrl, projectFileBase, publicSpace, token, access, currentProject, globalCommands, starredProjects, keepsMembers, memberships, writeRate, panelMode, defaultLang, multilingual, adminLang), replacing any object of that name a page template set before it. The `token` is the panel session's **per-session token**, sent back on every management call as `Authorization: Bearer` so the server can tell the call came from a page of this session. It is not a credential on its own — the session cookie is — and it MUST come before the scripts below, because `api.js` seeds from it. So must `access`, what you may do (§1), which `admin.js` reads as it runs.
10. `core/api.js` → defines `window.QuickSiteAPI` (`request()`, `upload()`, the account door's client: `accountDoor()`, `doorSays()`, `assignedLogin`, §9.14, and `membershipSays()`, §7). Holds the session token in memory and sends it with every call alongside the session cookie. There is nothing to refresh or expire client-side: a session ends by signing out, by going idle, or by the account's session generation being bumped, and all three surface as a `401` that sends the user to the login page. `setTokenSource(fn)` lets an embedding platform plug its own token provider, and that is the only case with a transparent retry.
11. `core/utils.js` → defines `window.QuickSiteUtils` (toasts, the panel's dialogs `confirm()` and `prompt()`, escaping, prefs, pending messages).
12. `core/project-file.js` → defines `window.QSProjectFile`, `core/template-picker.js` → defines `window.QSTemplatePicker`, `core/workflow-runner.js` → defines `window.QSWorkflowRunner` (§5.1), and `core/members-badge.js` → your memberships for the page's scripts, and the Members nav badge after a change (signed-in pages only).
13. `admin.js` → defines `window.QuickSiteAdmin` (singleton: what you may run, read from `QUICKSITE_CONFIG.access`, the header's menus and height, page utility delegation).
14. `core/panel-mode.js` → the account menu's Mode row and the chooser (signed-in pages only, and only where the user interface keeps the person's preferences; for an account with no mode, the chooser's markup, `partials/mode-chooser.php`, comes just before it).
15. Inline `<script>` sets `QUICKSITE_CONFIG.apiUrl` (skipped on the sign-in, register and first-run pages).

Any reorder breaks the chain. Treat the load order as a published contract.

---

## 3. Global object ownership

| Global | Owner | Consumers |
|---|---|---|
| `window.QUICKSITE_CONFIG` | `layout.php` (a field a page template sets on it before the layout's block lasts only in a reference its script took as it loaded, §7) | most panel scripts: `api.js`, `admin.js`, the page modules |
| `window.QuickSiteStorageKeys` | `js/core/storage-keys.js` | `site-words.js`, `api.js`, all pages that touch storage |
| `window.QuickSiteAPI` | `js/core/api.js` | `admin.js`, every page module |
| `window.QSTemplatePicker` | `js/core/template-picker.js` | `preview-ai-tools.js`, `new-project.js` (§5.1) |
| `window.QSWorkflowRunner` | `js/core/workflow-runner.js` | `preview-ai-tools.js`, `new-project.js` (§5.1) |
| `window.QSNewProject` | `pages/new-project.js` (the Dashboard alone) | any script of the Dashboard that opens the New Project dialog: `open()`, or `open({ show: '<template id>' })` on that template's preview (§9.23) |
| `window.QuickSiteUtils` | `js/core/utils.js` | `admin.js`, the core modules that draw (`dom.js`, `controls.js`, `searchable-select.js`, `panel-mode.js`), the colour and easing pickers, nearly every page and editor module |
| `window.QSControls` | `js/core/controls.js` | every page and editor module that draws an item's edit or delete, a dialog's × or a form row's × (§5.1) |
| `window.QuickSiteAdmin` | `admin.js` | every page module (most broadly coupled global) |
| `window.PreviewConfig` | `templates/pages/preview-config.php` | `preview.js`, `preview-ai-tools.js`, `preview-js-interactions.js`, `preview-style-source.js`, `contextual-complex/complex-table.js` |
| `window.PreviewState` | `pages/preview/preview-state.js` | most `pages/preview/*` modules |
| `window.QSColorPicker` | `js/components/colorpicker.js` | `preview-style-editor.js`, `preview-style-theme.js`, `preview-transition-editor.js`, `pages/social-previews.js` |
| `window.CSSRefiner` | `js/lib/css-refiner/*.js` (loaded by `optimize.php`) | `pages/optimize.js` |

---

## 4. Event bus

Nine custom events, each with one emitter but `quicksite:memberships-changed`, which the two membership pages and the New Project dialog emit:

| Event | Emitted by | Listened for by |
|---|---|---|
| `quicksite:command-answered` | `js/core/api.js`, on `window`, for each answered command: its name, whether it succeeded, the project and its sender's mark, nothing it carried or answered | `js/core/site-words.js` — marks the site's words stale after a write of them |
| `quicksite:translations-changed` | `js/core/site-words.js`, on `window`, after a write of the site's words answered for the edited project, on the page or in another of its tabs | `js/pages/preview/preview.js` and `preview-translation.js` — the editor's words; `js/pages/translations.js` — the Translations page |
| `quicksite:panel-mode` | `js/core/panel-mode.js`, on `document`, whenever the mode's class changes (detail `{mode}`) | `js/pages/preview/preview.js` — draws the editor's view for the mode |
| `quicksite:write-rate` | `js/core/api.js`, when a counted command's answer carries the write allowance | `admin.js` — the header's figure; `js/pages/preview/preview-ai-tools.js` — the kept steps' Run button |
| `quicksite:routes-changed` | `js/pages/preview/preview.js` `refreshEditList()`, after a wizard's setup and after a phase of a run that changed something | the page's other copies of the routes: `preview-js-interactions.js` (the route pickers), `contextual-complex/route-input.js` (the links' suggestions), `contextual-complex/complex-oauth-button.js` |
| `quicksite:memberships-changed` | the membership pages, after a roster or inbox action; `js/pages/new-project.js`, after a project made while the panel stays where it is | `js/core/members-badge.js` — asks `listMyMemberships` again and writes the menu's counts |
| `quicksite:project-made` | `js/pages/new-project.js`, on `window`, once a project is made and the page stays on its own (detail `{project}`, the new project's id, `null` when no answer named one) | `js/pages/dashboard.js` — reads its project list and *My total space* again |
| `quicksite:membership-counts-updated` | `js/core/members-badge.js`, once at the load and after each change | `js/pages/dashboard-memberships.js` — fills the dashboard card; `js/pages/members.js` — names the other projects where a request waits |
| `quicksite:stars-changed` | `admin.js` `setProjectStar()`, on `document`, once the server answers with the account's starred projects (`detail.starred`) | `admin.js` `bindStarToggle()` — each star button; `layout.php` — the header's project list; `js/pages/memberships.js` — its project list |

Payload shapes are implicit — there is no schema or version field on any of them. Two more events stay inside one page: `qs:editor:structure-changed` (`preview.js`, heard by `preview-style-selectors.js`) and `command-success` on a command's form (`admin.js`, heard by `command-form.js`).

---

## 5. File inventory

File lists are grouped by role. Where useful, the entry point or main exported function is named in the Purpose column. Treat these tables as a map, not a contract.

### 5.1 Core

| File | Purpose |
|---|---|
| `js/core/panel-words.js` | `window.QSPanelWords`: the one way a script reads a panel word, by its key's whole path (`t(path, params)`), and a language's name in the panel's language (`languageName(code, own)`, the browser's `Intl.DisplayNames`: *Dutch* for `nl`; empty when the browser names none, or names it as the picker already does), which a picker of the installation's languages shows beside the language's own name and searches; a page hands it the word sections its scripts read (`__adminWords()`), the layout those every page reads. The first script file of every page. |
| `js/core/api.js` | `QuickSiteAPI.request` + `upload`; announces each answered command on the page (`quicksite:command-answered`: its name, whether it succeeded, the project and its sender's mark, nothing it carried or answered); in-memory session token sent with the session cookie (`setTokenSource` seam for embedders); keeps the write allowance current from each answer's headers (`getWriteRate`, `countsAsWrite`) and emits `quicksite:write-rate`. The two refusals any command may give are said in the panel's language: another change to the project still being saved (`project.being_changed`), and a write rate used up. A request still out when the page leaves, a reload included, answers `client.network_error` like any failed request, without a console error. A command answers an envelope, so an empty 2xx, a 204 included, answers `client.empty_response`, to an upload too: it came from something in between, and it is never read as a success. A value in a command's address with a part of one or two dots answers `client.address_refused`, and nothing is sent: a browser takes such a part out of the address, which would then name another command. The panel's own endpoint, `/admin/api`, is asked through `fetchHelper(action, params, query)` and `postHelper(action, body, project)` alone: a value goes into the address encoded, part by part between its own slashes (a nested page keeps its name), one with such a part is refused the same way, and `fetchHelper()` throws a sentence a page can show, the panel's own when nothing comes back. The account door's client: `accountDoor(name, fields)` (a POST of JSON to `/management/account/<name>`, with the page's token when it has one; a promise of `{ok, status, data}`, never a rejection), `doorSays(result, own, otherwise)` (the sentence for an answer: the page's own word for its code, else the panel's `door` word, else the answer's `message`, else the page's own sentence, `otherwise`, else the panel's *Error*) and `assignedLogin` (`keep()`, `read()`, `forget()`: the username just assigned, kept in this browser, §6). `membershipSays(result, own, otherwise)` says a member command's refusal by the same rule, from the panel's `membershipAnswers` words (§7): both are one function, `answerSays()`. The wait of a refusal that gives it as the `Retry-After` header alone, a command's or the door's, is put in the answer's `data.retry_after`, where every reader looks for it. `fetchSpaceUsage(refresh)` reads the storage total of the projects charged to you from the panel's own endpoint (`/admin/api/space-usage`), for the Dashboard, the Builds page and My memberships: a promise of the figures, `null` where the installation's user interface keeps no storage, rejected with a refusal's sentence. A person's own state of the panel goes to the door too: `setSelectedProject()`, `setProjectStar()` and `setPanelMode()` ask its `selectProject`, `starProject` and `setPreference` (§8.0; *The mode: simple or advanced* above). |
| `js/core/utils.js` | `QuickSiteUtils`: toasts, the panel's one modal (`openModal()`, which its questions `confirm()` and `prompt()` and every dialog a page draws are drawn in: *Dialogs* below) and where a list or popup a control opens is drawn (`popupHost()`: the dialog's layer the control sits in, else the page's body), escaping, prefs storage, pending messages, a role's name and the one chip a script shows it in (`roleName()`, `roleChip()`), a storage key's fixed prefix and its chip (`storageKeyPrefix()`, `renderStorageKeyPrefixChip()`: §9.10). |
| `js/core/storage-keys.js` | Constants for the panel's localStorage / sessionStorage keys (`window.QuickSiteStorageKeys`); the admin language's key, `quicksite_admin_lang`, is written in `layout.php` (§6). |
| `js/core/duration.js` | `window.QSDuration` reads, validates and names the retention durations on the Storage and Privacy pages. |
| `js/core/dom.js` | `window.QSDom`: shared `el()` element factory + `svgIcon()` + `icon(name)` (the panel's named icons: one map of names to drawings, each built with `createElementNS` in the text's colour; a new icon is one entry) + `tableWrapper()` (the scroller of a table of the panel) + `clear()` + `setSelectPlaceholder()` (resets a `<select>` to a single placeholder option) — the createElement/textContent idiom for dynamic DOM — and `followPointer()`, the one drag routine of the panel's handles (the editor's options panel, the device frame's edges), on pointer events, and `rememberFocus()` / `byFocusKey()`, which give the focus back to a control a redraw put in place of the one that held it. Loaded in `<head>` so page scripts can use it at parse time. |
| `js/core/controls.js` | `window.QSControls`: the panel's edit, delete and close controls, one look each (*Edit, delete and close: one look each*, below): `edit()` and `bin()` (an item's pencil and bin), `close()` (a dialog's ×), `removeRow()` (the small × of a form row), and `drawIcons()`, which gives a template's `data-qs-icon` buttons their icon once the page has loaded. Every icon is `QuickSiteUtils.ICON_PATHS`'. Loaded in `<head>`. |
| `js/core/bubble.js` + `css/bubble.css` | The panel's hover bubble: every `title` in the panel shows through it (*Tooltips* below). Loaded in `<head>`; exposes nothing — it listens on the document. |
| `js/core/members-badge.js` | Your memberships, for every script that shows them: `window.QSMyMemberships` (a Promise of your memberships, a row for each project, by its id) and `window.QSMembershipCounts` (a Promise of the counts: what awaits me, the queue awaiting my adjudication, in all and per project, `adjudicationByProject`, which the Project members page names), with the `quicksite:membership-counts-updated` event. Both come from what the page was drawn with (`QUICKSITE_CONFIG.memberships`), so a page load asks nothing; on `quicksite:memberships-changed` it asks `listMyMemberships` once and writes the Members nav badge, and each share on its entry (My memberships, Project members), again. A refusal leaves what the page had. Where the user interface keeps no members (`QUICKSITE_CONFIG.keepsMembers`) it asks and counts nothing. |
| `js/core/agents.js` | `window.QSAgents`, on the pages of somebody whom the user interface offers the list of their agents: `changed(list, spent)` draws the header's mark again after a change made on the page, as the server draws it with one (`qs_admin_agent_mark()`), and `beforeSignOut()` asks what becomes of the agents that live before an ordinary sign-out (§9.24). A page load asks nothing. |
| `js/core/searchable-select.js` | Type-ahead select widget for long option lists; loaded by `layout.php` and used by the header's project list, the visual editor's pickers, the console's pickers of project data, and the lists of the Dashboard's New Project dialog and of the Project members, Social previews and Translations pages. Named by its select's label, which opens it; an option's description shows as a line under it and, whole, in the bubble (§9.9.2). In a dialog its list opens in the dialog's layer, above the dialog (`QuickSiteUtils.popupHost()`, *Dialogs* below), and Tab from its search closes it, as from a native select. Opening a list focuses its search field. Closing it returns focus to the trigger, from which Tab moves on. An option of empty value is the list's placeholder, never a row, unless the list makes it a choice of its own (`emptyChoice`: Social previews' *The whole site* or *No territory*, chosen again after another, §9.19). |
| `js/core/panel-mode.js` | The mode (*The mode: simple or advanced* below): the account menu's **Mode** row, the chooser for an account with no mode, and what follows the first pick (the account menu open, the row's glow, the bubble). Loaded on every page of a signed-in account, after `admin.js`, where the user interface keeps the person's preferences. |
| `js/core/project-file.js` | `window.QSProjectFile.url(path)`: the address the panel draws a file of the edited project from, by its path in the project's `public/` (§9.15, *Where the panel draws a project's files from*). The one place a script makes such an address. Loaded on every signed-in page. |
| `js/core/media-pictures.js` | `window.QSMediaPictures.list()`: the pictures a shared link's card can show — Media's images, each named as Media names it (`images/<file>`), SVG left out. The one list the console's picture field and the Social previews page offer (§9.19); loaded by those two pages. |
| `js/core/media-alt.js` | `window.QSMediaAlt`: a picture's alt text per language, the one rule the Media page reads and saves it by (§9.15) — whether an alt is a translation key (the engine's test, `QSSiteWords.isAttributeKey()`; a text after the raw marker `__RAW__` never is), a new key's name (`freeKey()`), a picture's text in each of the project's languages and the languages it has none in, and the writes a save makes with what takes each back (`plan()`, `run()`). It sends nothing itself. Loaded by the Media page. |
| `js/core/site-words.js` | `window.QSSiteWords`: the one list of a site's words (§9.20) — the languages, every language's words read under that language, and on request where the site names each key and each key's state per language (by the rule of the `translation-keys-grouped` helper). A surface reads it when it opens: one cache per page and project, a failed read keeping the last list and saying so, a read older than a write never replacing what the write put in. Every write of the site's words answered on the page, made through it or by any other script (`quicksite:command-answered`), marks it stale and announces `quicksite:translations-changed`, to the page and to the project's other tabs in this browser. Holds the engine's test of a translated attribute's key (`isAttributeKey()`, the twin of `Translator::isAttributeKey()`: Media and the editor's snippet preview read it), and the panel's one **Create** (the word typed, in the language being edited alone; never over a text any language holds; a word required), the language calls (`addLang`, `deleteLang`, `setDefaultLang`: one language to two and back, the engine carries the words), and the editing language remembered per project (`editorLanguage`, §6). Loaded in `<head>`. |
| `js/core/srcset.js` | `window.QSSrcset`: a `srcset` read and written as the engine reads it: each file's address split by the HTML standard's rules, the same as `UrlPolicy::srcsetAddresses()` and the site runtime's copy in `qs.js`, with its descriptors; whether rows of one kind can hold a value, and the first reason they cannot; rows written back into a line, sorted by their descriptor; each row's problem; a picture's format by its extension. Draws nothing. Loaded by the visual editor: its srcset field (§8.1, *A srcset's field*) and the Workflows tool's outside pictures (§8.12). |
| `js/core/address.js` | `window.QSAddress`: where an address leads, read as the engine reads it: an address read once into its form (empty, a fragment, absolute with its server, another scheme, starting with one `/`, relative), the same as `qs_address_form()` in `siteSources.php`; whether it leaves the site (absolute, its server not one of the site's own: the twin of `qs_address_outside()`); an attribute's address trimmed at both ends as a browser trims it. Draws nothing. Loaded by the visual editor: the Workflows tool's outside pictures (§8.12) and the route picker, which reads a saved address not starting with one `/` as one typed in full. |
| `js/core/editor-bridge.js` | `window.EditorBridge`: the one channel between the visual editor and the page its frame shows. It sends, asks and hears, checks every message of the page before a tool sees it, and is the only script of the panel that names the frame's window. Where the project has a host of its own, it sends the frame there only once the browser holds a pass (§8.5). |
| `js/core/preview-pass.js` | `window.PreviewPass`: what lets the browser read the edited project's pages on their own host. It takes the pass before the frame asks for a page, renews it while the person is there, and says why none can be had (§8.5). Loaded by the visual editor where the installation declares its hosts, and nowhere else. |
| `js/core/text-markers.js` | `window.QSTextMarkers`: formatting inside one translated sentence, the editor's side of the grammar whose engine side is `textMarkers.php`, read from the one list of markers the editor's payload carries (`TagRegistry::editorPayload()`): a word's parts, the word as nodes, the word where formatting cannot show, a sentence written back as one word. Holds no list of its own. Loaded by the visual editor and the Social previews page. |
| `js/core/social-figures.js` | `window.QSSocialFigures`: a shared link's texts judged by `getSocialPreview`'s platform table — a text's length in characters or bytes, its cut at a platform's length, the platforms that draw a page's card (X by its card type), the platforms a text is longer than. Holds no figure of its own. Loaded by the Social previews page and the visual editor (the Description field's mark, §8.2). |
| `js/core/template-picker.js` | `window.QSTemplatePicker`: the site templates as a page offers them (§8.12, *Start from a template*), in one copy: the kinds they are grouped under (`groupKinds()`), a template's card (`renderCard()`), its large preview in a dialog of its own (`openPreview()`) or as the parts another dialog places among its own (`previewInside()`), the languages it shares with a list (`languageOverlap()`), their search (`createSearch()`), and a workflow field's rules: whether it shows (`isVisible()`) and what is wrong with its value (`validateParam()`). The page hands it the templates (what `listSiteTemplates` answers), the words and the addresses. Loaded on every signed-in page. |
| `js/core/workflow-runner.js` | `window.QSWorkflowRunner`: a workflow's run on one project (§8.12): `forProject(project, word)` gives a runner whose every request, and the place a stopped run's rest is kept in, name that project, whatever project the page is on. It resolves the phases as they are reached, counts the steps against the write rate, sends them one at a time, waits, retries and stops as the steps and the page say, and answers what stopped it: the step, its answer's status, code and words. Draws nothing: the page gives each phase its turn and shows what it is told. Loaded on every signed-in page. |
| `js/core/sitemap-tree.js` | `window.QSSitemapTree`: what the Dashboard's site map card and the Sitemap page (§9.8) draw a site's routes with, in one copy: a translation coverage figure's badge (`coverageClass()`), a language's flag (`flagEmoji()`, 🌐 for a language it has none for) and the routes as a tree of their segments (`buildRouteTree()`). Draws nothing. Loaded by those two pages, before their own script. |
| `js/core/project-keys.js` | `window.QSProjectKeys`: a project's secrets in the panel, in one copy: the form a set of keys is entered in (`renderSet()`, `renderSets()`), which the APIs page (§9.1) and the OAuth providers page (§9.22) draw; and what you may do with a build or an export that carries the real ones, which the Builds page and the Dashboard ask: whether you may ask for them (`mayInclude()`), the kinds a build says it holds (`kindsIn()`), and those that keep it out of your reach (`outOfReach()`, §9.16). It sends nothing itself. Loaded by those four pages, before their own script. |
| `admin.js` | Singleton `QuickSiteAdmin`: what you may run, read from the page's list (§1): `canRun(command)` (a script's one answer to whether a page shows a control: you may run the command, and a project-scoped command has a project), `canRunIn(project, command)` (the same about another project of yours, on a page whose list says it: false on any other page, and for a project the page was drawn without) and `filterByPermissions()` (hides what scripts draw and you may not use); the header's menus and height, the menu's groups after a switch of mode (`applyMenuGroups()`), delegation. |

**Tooltips: the panel's bubble.** A tooltip in the panel is a plain `title` attribute, in a
template or written by a script; `bubble.js` shows it instead of the browser. It shows on mouse
hover after half a second (at once when moving from one titled element to the next) and at once
on keyboard focus, below the element or above it when there is no room, always inside the
window. It shows the title as text, never markup, with its line breaks. It hides when the
pointer leaves or the focus moves on; Escape and a click hide it until the pointer leaves; so
does a scroll. A touch shows nothing, as a title never did.

| Case | What happens |
|---|---|
| Hover | The nearest title up the tree, as the browser picks it: an empty `title=""` on the way means none. |
| Keyboard focus | The focused element's own title, or that of the `<label>` it sits in. A title on a larger group does not show for each control inside it. A focus by mouse shows nothing. |
| While it shows | The element's `title` is set to `""` (which keeps the browser from drawing its own tooltip beside the bubble) and given back afterwards. A script that changes the title meanwhile is shown at once; one that clears or removes it leaves it cleared. |
| Screen readers | Nothing changes at rest. While it shows, the element is described by the bubble (`aria-describedby`), or named by its text (`aria-label`) when the title was its only name. |
| Stays the browser's | An `<iframe>`'s title (its accessible name), an `<option>`'s (a native list is drawn outside the page), and any title inside an element marked `data-qs-native-title` — the tag preview, which shows a visitor's markup as a browser shows it. |

**A disabled button.** An admin button (`.admin-btn`) that is disabled, or marked unavailable
with `aria-disabled="true"` while it still answers a click (Workflows' **Run them** before the
allowance is back), is dimmed with a not-allowed cursor: one rule in `admin.css` for the whole
panel. Hovering it keeps its colour, and its title still shows. The danger and success variants
dim their own way; a button that is not an admin button keeps its own rule.

**The three views.** The panel has three views and only three: normal, a computer, with no media
query; tablet, at `64rem` and under; phone, at `40rem` and under (1024 and 640 pixels at the
browser's default text size, so someone with a larger text size reaches the narrower view sooner).
Every media query of the panel is in `css/responsive.css`, the last stylesheet the layout links,
the tablet block before the phone block. On a computer and a tablet the visual editor's options
panel sits beside the page; on a phone it is one of its rows, under the tools and before the element
info, and pushes the page down rather than covering it. There it opens when a tool with options is
picked or an element is selected. A bar always there at its foot names the tool in use, with an arrow
pointing the way it will go, and that bar or the tool in use opens and closes it. On a computer and a
tablet a grip on the panel's edge says it can be dragged wider or narrower.

**The header.** A computer and a tablet have two bands. Band one holds the brand, then the write
rate, the project and Back to site, then the account menu; on a tablet Back to site is its icon
alone. Band two holds the menu, whose entries keep their words on one line and wrap between
entries. A phone has one row: the mark, the write rate (what is left, alone), the project (as much
of its name as the row leaves, then `…`), Back to site's icon, the account menu and a menu button.
The button opens a panel over the page holding the menu, so the row keeps its height; the panel
scrolls inside itself when it is taller than the screen, and a dot on the button says a count waits
inside it. One set of elements serves the three views: `.admin-header__panel` holds the menu, as
band two above `40rem` (`display: contents`) and as the panel at `40rem` and under. The page holds
the header's parts in the order the eye reads them, so the keyboard walks them that way in every
view. The header sticks at the top of the window all the way down the page, in every view.

A group's word is a link to its page. Its arrow, a button of its own, opens its entries, from a
tap, the keyboard or a click. A mouse also opens a group on hover, and leaving closes it. A click
pins a menu open, so a mouse straying off it does not close it: a click on the arrow of a group
hover opened leaves it open, and the next click closes it. While a menu is pinned, hover opens no
other. In the phone's panel a group expands in place and has no hover, and a press anywhere on its entry
opens or closes it (its arrow lies over the word; the word's link stays for the keyboard); it closes when another group
opens, with the panel, by its arrow or on Escape, never on the way to a press elsewhere in the
panel, which would move the next entry from under the finger. The **account menu**, which
your name and role open, holds My account, the panel's language, the mode, Log out and Log out everywhere,
and on a phone says your name and role as its first line. One helper opens and closes all three kinds of menu
(`QuickSiteAdmin.initHeaderMenus()`), so they close by the same rules: one at a time, but for a
group inside the open panel; on Escape, which puts the focus back on what opened it; on a click or
tap outside; when the focus leaves; and when the page changes. A menu's box stays inside the
window at any width. The **Members** group's count is everything that waits; its two entries each
show their share: **My memberships** what waits for you (invitations and notices), **Project
members** the join requests waiting for your validation, across the projects whose queue you may read.
Where the user interface keeps no members, the group is not drawn (§9.12).

**The mode: simple or advanced.** Each account chooses the menu it sees. **Simple** shows Dashboard,
Build (Visual Editor, Builds), Media, Site (Sitemap, Translations; its word opens Sitemap), Members (My memberships, Project members) and Settings
(Project Settings, AI, Agent access). **Advanced** shows every page: Commands, History and API Endpoints in
Build, Social previews in the **Site** group beside Sitemap and Translations, Authentication, Compliance (Storage, Privacy), Optimize, and Embed Security in Settings besides. The mode
decides the menu and nothing else: every page opens at its address for anyone its gate lets in (§1),
in either mode, and no permission, control or command reads the mode. A page the advanced menu reaches
and the simple one does not (Commands, History, API Endpoints, Social previews, Authentication, Storage, Privacy, Optimize,
Embed Security), opened in simple from its address or a link, says so in one line at its top, *This page is
in the Advanced menu: you reached it from its address or a link.*, with **Switch to Advanced**, the *Mode*
row's own switch (`qs_admin_menu_page_is_advanced()`; drawn in either mode, shown by the simple class). What simple shows is one definition
in code, `secure/admin/functions/panelMenu.php` (`qs_admin_menu()`): every entry with its words, its
icon, the commands it needs, what can take it off the installation (a setup switch, or a part the user
interface leaves out), and
whether simple shows it; an entry it does not mark simple is advanced. `layout.php` draws the menu from
it, every entry the installation offers, and marks each advanced one `data-menu-advanced`; the page's
`admin-body--simple` class, set by the server from the account's mode, hides those, and an entry whose
commands you may not run arrives hidden (§1), so the first frame is right and a switch needs no reload.
A group with no entry left is drawn as nothing, and a group with one entry left as that entry, in the
group's place, a plain link with its own words, icon and count: the page arrives so, and
`QuickSiteAdmin.applyMenuGroups()` does it again after a switch. The Visual Editor needs only what
reading a page needs and Builds only `getBuild`, so a viewer has both in the menu; Build's other entries
need `editStructure` too.

The mode is kept for the person by the user interface, as their starred projects are (ARCHITECTURE.md §3,
*The user interface*): it is the preference `menu_mode`, written at the account door by `setPreference`
(`{"name": "menu_mode", "value": "simple"|"advanced"}`, any other name or value refused with
`400 request.invalid_parameters`; COMMAND_API.md, *The account door*), so it follows the account to another
browser. **Where the user interface keeps no preferences there is no mode:** the panel draws the whole menu,
with no **Mode** row, no chooser and no line on a page of the advanced menu, and loads no `panel-mode.js`.
An account with no mode has not chosen: the first panel
page it loads while signed in, whichever page that is, opens the **chooser**, and the menu behind it is
simple. Sign-in, register and first run never show it. The chooser is the panel's one modal
(`QuickSiteUtils.openModal()`, see *Dialogs* below), opened once the page has loaded; it closes
only by a pick (Escape and the backdrop do nothing). Its two cards, Simple on the left and Advanced on
the right, each hold a drawing of the menu (inline SVG in the panel's colours, no words) and the list of
pages that mode's menu reaches for this role, from the same definition, the same entries hidden;
the Advanced list starts *Everything in Simple, plus:*, or says the pages are the same for now when the
role gives nothing more. A card is its button. In bold, it says the mode can be changed at any time from
the account menu. A pick that cannot be saved keeps the chooser open and says so. After the pick the
account menu opens, its **Mode** row glows three times where it is (with the system's *reduce motion*,
it does not), and a bubble under the row, with a ×, says the mode can be switched there at any time;
the bubble goes with its × or with the menu, and does not come back. The **Mode** row (*Mode: Simple |
Advanced*, under the language, the current mode marked) switches at once and saves; a save that fails
puts the menu back and says so in a toast. `js/core/panel-mode.js` answers the row and the chooser.

The visual editor draws a view of its own for each mode (§8.1, *The simple view*), so it hears a switch
both ways. Before it, `panel-mode.js` asks each function in `window.QuickSitePanelModeGuards` (an array
a page fills, whenever its script runs), with the mode about to be drawn, for `true` or `false`, or a
promise of one: one `false` and nothing switches. After it, `quicksite:panel-mode` fires on the document,
its detail `{mode}`, whenever the class changes (a switch, a failed save putting the mode back, the
chooser's pick). With no guard registered the switch happens at once, as on every other page.

`--admin-header-height` follows the header's real height at every width, in any language and at
any text size: `admin.js` writes it on `:root` from a `ResizeObserver`, and for the first paint `admin.css` holds
the two-band header's value (a computer and a tablet) and `css/responsive.css` the phone's. The sticky
notices, the toasts, the editor's height and the Optimize page's sidebar read it. The header's rows
never do; the phone's menu panel, out of the flow, takes its greatest height from it.

**What is wider than the screen.** A table of the panel sits in `.admin-table-wrapper`
(`QSDom.tableWrapper()`), which scrolls by itself and takes the keyboard's focus. A shadow at its
edge says there is more on that side, and goes when the end is reached; no script is involved. A
dialog fits the screen at any width: its body scrolls, its header and its buttons stay, and its
buttons wrap. What a pointer reveals on a computer (a media card's star and favicon) is in view
from the tablet down, as a finger has no hover; on a computer it shows too while the keyboard's
focus is on it or in its card (a media card's controls, the ↗ of a route on the Dashboard's site map).
On a phone a row wraps rather than run past the edge: a membership's or a member's
buttons go under its text, and a long value with no space in it (an id, an address, a path) breaks
where it must.

**A field that cannot be edited.** An `.admin-input` marked read-only, such as an API's fixed id,
reads muted with a not-allowed cursor.

**Dialogs: the panel's own.** The panel never calls the browser's `confirm()`, `prompt()` or
`alert()`. It asks with `QuickSiteUtils.confirm(message, options)`, a promise of `true` or `false`,
and `QuickSiteUtils.prompt(message, options)`, a promise of the text typed (`''` when left empty)
or `null`. A failure it must report goes to the error toast (`showToast(text, 'error')`). Because
the answer comes later, the action a question guards runs only once the answer is yes: a link
whose click it holds is followed afterwards, a mode or tab switch happens afterwards. It is the
panel's one question: no page builds a confirm of its own, and every delete asks through it first.

| | The panel's dialog |
|---|---|
| Where | Above every layer of the panel; a dialog opened from a dialog (the easing picker from the Transition wizard, the Animation Preview from the State & Animation Editor, a question) in a second layer above the first. Under the toasts, so a toast a dialog's form raises while it stays open is seen, and under the bubble. |
| Focus | It takes the focus: the confirm button, **Cancel** for a `type: 'danger'` one (a question before a delete or an overwrite: its button is red), the text field of a prompt (Enter there is OK), or the field of its body that `focus` names. Tab stays inside, from one control that is drawn to the next (a `<details>`' summary among them). Closing gives the focus back where it was, or, when the page drew that again while the dialog was open (a save, a delete), to what took its place: the same control, else the next one of its kind. |
| Keys | While it is open no key reaches the page: not the editor's shortcuts (Delete, Escape), not the panel's (`g d`, `?`), not a modal underneath. A key aimed inside it reaches the control it was aimed at first (a list's arrows, a field's Enter) and stops at the dialog. The × at its top right, Escape and a click on the backdrop answer no, as **Cancel** does; Escape is the dialog's only when no control inside used it, so an open searchable list closes its own dropdown first. A list or popup one of its controls opens (a searchable list, the visual editor's property picker, colour picker and keyframe list) is drawn in the dialog's layer, above it (`QuickSiteUtils.popupHost()`), its keys the dialog's too: Escape there closes the list or popup alone. Should the focus get out, a key aimed outside reaches nothing: Escape still closes, and any other key brings the focus back inside. |
| Words | The question's own: its `title` names the thing (*Delete the key “cartItems”?*), or, with none, its message is the question; its button says the verb (`confirmText`: *Delete*, *Remove*, *Unset*), never *Confirm* on a red one. The message keeps its line breaks and is shown as text. The button beside it is the panel's outline one: it says **Cancel** (`common`'s word, or the `cancelText` given), or the second verb (`otherText`) when both buttons act. A prompt has no title unless given, its question is the field's label, and `defaultValue` / `placeholder` fill the field. |
| Body and action | A question may carry a `body` under its message: what it is about (a word in each language, the links a removal breaks) or what it asks to choose (a language, a role, a reason, a date). With an `action`, its button runs it with the question still open and busy: the question closes when it succeeds, and stays open with the server's words when it is refused, so a choice made in its body is not lost. A question that needs something first (a date picked and what it would delete read) keeps its button disabled until its body allows it (`onOpen`). A form has no question icon (`icon: false`), takes a wider box for two columns (`wide: true`), and hides its button until its last step (`onOpen` hands it over as `verb`). |
| Two answers | A question with two verbs and no *no* (`otherText`, in **Cancel**'s place) answers `'other'` for the second, and `false` for the ×, Escape and the backdrop, which alone leave it unanswered: what *Logout* asks while an agent is connected (§9.24). |
| The one modal | Both are drawn in `QuickSiteUtils.openModal(box, options)`, which does the layer, the focus, Tab and the keys for any content, and so is every dialog a page draws: the Dashboard's (§9, §9.23), the APIs page's (§9.1), the Sitemap's (§9.7, §9.8), the Storage page's item and consent dialogs, the Privacy page's dialogs, Media's picture shown large, History's Details (§9.18), Optimize's Auto-refine (§9), the AI connections dialog (§9.21), the keyboard-shortcuts help (`?`), and the visual editor's: the page description (`preview.js`) and a template's preview (`core/template-picker.js`), Translate from CSV (§8.7), and the Motion tab's and the State & Animation Editor's (§8.11), the easing picker among them. A box a page's template holds waits there hidden, a dialog named by its title (`role="dialog"`, `aria-modal`, `aria-labelledby`); it is shown in the layer when it opens and put back where it was, hidden again, once it has faded out. A box a script builds goes with its layer. A page closes a dialog one way, whatever closed it (its ×, its **Cancel**, Escape, a click on the backdrop), and the focus goes back to what opened it. The mode chooser uses it with no dismissal, so Escape and the backdrop do nothing there and only its own buttons close it. |
| The one exception | Leaving the page with unsaved CSS Source edits (closing the tab, reloading) is the browser's own `beforeunload` question: a page cannot replace it (§8.10). |

**Edit, delete and close: one look each.** The panel draws them in one place, `core/controls.js`
(`QSControls`), every icon from `QuickSiteUtils.ICON_PATHS`:

| Control | Look | Where |
|---|---|---|
| An item's edit and delete | The **pencil** and the **bin**: ghost buttons holding the icon alone, grey; the bin turns red on hover and on keyboard focus. Each carries its word as its tooltip and its screen-reader label (*Delete “cartItems”*). Always visible: none waits for a hover, which a phone does not have. | A list's rows, a card's actions (`QSControls.edit()`, `bin()`). |
| The button that confirms a delete, a page's destructive action | The red button that says its verb (*Delete*, *Remove*, *Clear All*), with no icon. | The question's verb; *Delete my account*, *Delete Selected*, *Clear History*. |
| A dialog's close | One × at its top right, at every width (`QSControls.close()`, or a template's button carrying `data-qs-icon="close"`). A dialog has no *Close* button at its foot. | Every dialog, the confirm and the prompt included. |
| A row taken out of a form | The small ×, grey, red on hover. Nothing is written until the form is saved, so it asks nothing. | A parameter row, a CSS property before Save, a srcset row. |
| A menu's edit and delete | The menu's own item, its word beside the same pencil or bin; the delete is grey and red on hover. | Sitemap's ⋮ menu, Privacy's field menu. |
| The visual editor's actions on an element | A button each, its icon and its name: **Edit Params** orange with the same pencil, **Delete** red with the same bin (a template's buttons carrying `data-qs-icon`). With the tools' **Show names** off, the icon alone, its tooltip and its screen-reader label naming it. | Select's panel, and the Text tool's **Delete this text node** (§8.1). |

Every delete asks first, in its own words, through `QuickSiteUtils.confirm()` (*Dialogs* above): the
question names the thing and the red button says the verb. Where a page runs the delete in the
question itself, the question stays open while it runs and a refusal stays in it; elsewhere the page
acts once the answer is yes, and a refusal is its error toast.

### 5.2 Shared components

| File | Purpose |
|---|---|
| `js/components/colorpicker.js` | `QSColorPicker` widget (used by the editor's style, theme and transition tools, and by the Social previews page). Opened from a dialog, its popup is drawn in the dialog's layer, and Escape there closes the popup alone. One popup is open at a time on a page, and it closes when the focus goes anywhere but its field and itself. |

### 5.3 Top-level page controllers

| File | Purpose |
|---|---|
| `pages/dashboard.js` | Stats cards, the site map card, the edited project and what acts on it, the owner's space. |
| `pages/new-project.js` | The Dashboard's New Project dialog: a project left blank or started from a site template, its run in the dialog, and what it offers when that stops (§9.23). |
| `pages/dashboard-memberships.js` | Fills the dashboard memberships card from the `quicksite:membership-counts-updated` event (computed by `core/members-badge.js`). |
| `pages/memberships.js` | My Memberships page: my projects / invitation inbox / my join requests / my proposals / notices / request-to-join, on commands open to anyone signed in: `listProjects`, `listMyInvitations`, `listMyProposals`, and one for each action (§9.12). |
| `pages/members.js` | Project Members page: roster, pending queue, invite + propose (each naming somebody by a search, by their account id or from the people you have worked with), join-policy toggle, ownership transfer for the edited project. It draws the answer the page came with, and asks the same one command again only after a change (§9.12). |
| `pages/account.js` | My Account page: the account's sessions, change password, sign out everywhere, delete account, each an operation of the account door (§9.13). |
| `pages/agent-access.js` | Agent access page: the agents connected to the account, the form that connects one, the dialog of its three moments, and the person's own defaults, each an operation of the account door (§9.24); and, before the text is given, a backup of each project chosen (`backupProject`). |
| `pages/login.js` | Sign-in page: sends the username and the password to the account door, shows a refusal in place, and shows the username a registration or the first run just assigned; on the way to a preview, a sign-in asks the same address again (§9.14). |
| `pages/register.js` | Registration page: sends the display name and the password to the account door, keeps the assigned username in this browser, and goes to the sign-in page (§9.14). |
| `pages/setup.js` | First-run page: asks the account door for the setup key's file, then sends the key, the display name and the password (§9.14). |
| `pages/routes-check.js` | The routes page (nginx, the panel's entry, nobody signed in): asks each address the page lists, goes on when every one answers, and shows which do not. Every word is drawn by the template; the script only asks, shows and hides (§9.14). |
| `pages/command.js` | The command index's search. The template draws the index, what you may not run hidden (§9.17). |
| `pages/command-form.js` | Dynamic per-command form, helper widgets, execution. |
| `pages/history.js` | Command history listing, detail modal, CSV export, clear dialog (§9.18). |
| `pages/settings.js` | User settings + AI config status. |
| `pages/apis.js` | External API registry CRUD, the keys its APIs ask for, and the endpoint test UI (§9.1). |
| `pages/assets.js` | Media browser, upload, edit, delete; a picture's alt text per language and its badge; a picture shown large (the viewer). |
| `pages/sitemap.js` | Route tree + reachability graph + sitemap controls + resolver authoring. |
| `pages/builds.js` | Builds page: the project's single build — create, download, delete — plus what it carries of the project's keys, the space picture and the near-the-limit warning (§9.16). |
| `pages/social-previews.js` | Social previews page: the site's and a page's link-preview values, and each platform's card for a computer or a phone (§9.19). |
| `pages/embed-security.js` | Read-only view of the install-wide iframe embed policy. |
| `pages/optimize.js` | Admin shell for the CSS Refiner library. |
| `pages/oauth-providers.js` | The OAuth providers the installation offers, a how-to per provider, and the project's preview and build keys (§9.5 Tier 4). |
| `pages/storage.js` | Browser-storage registry + cookie-consent management (§9.10). |
| `pages/privacy.js` | Privacy helper — data-sharing registry + policy generation (§9.11). |
| `pages/translations.js` | Translations page: a site's words in every language side by side, and its languages, through `QSSiteWords` (§9.20). |
| `pages/api-import/openapi-converter.js` | OpenAPI → native-shape converter for the API registry's import modal (§9.1). |
| `pages/api-import/response-draft.js` | One test response turned into a draft response schema for the author to review, never saved by itself: types and names, never a value (`QSApiImport.draftResponseSchema`, its walks bounded by `DRAFT_LIMITS`) (§9.1). |

### 5.4 AI sub-pages (`pages/ai/`)

This folder holds the BYOK connection UI and the shared AI-call library; workflows are browsed and run in the visual editor's Workflows mode (§8.12).

| File | Purpose |
|---|---|
| `pages/ai/ai-connections.js` | BYOK connection wizard + connection list (cloud + local). Persists to the v3 store; no PHP roundtrip. A connection's form sets its streaming and its **output limit**: the most the AI may write in one answer, a whole number from 256 to 1000000 tokens (16384 until one is set), and for an Anthropic connection its **effort**, the level the Workflows tool's calls send, among those its default model takes (§9.21). |
| `pages/ai/lib/provider-catalog.js` | Pure data + per-provider HTTP helpers (URL / headers / body / parser). It holds the output limit every request asks for (`maxOutputTokens()`: the connection's own limit, else `DEFAULT_MAX_OUTPUT_TOKENS`, 16384; an explicit `max_tokens` wins) and reads why an answer ended (`parseFinishReason()`, `finishKind()`). A request carries a sampling value (`temperature`) only when its caller passes one; with none, the provider's own default applies. It carries an effort level (`output_config.effort`) the same way, and only to a provider that takes one: Anthropic, whose entry holds `effort` (the order its levels are shown in, `low` to `max`; a level it does not name comes after). Which levels a model takes is read from its entry in the provider's model list (`parseModelEfforts()`, from `capabilities.effort`), never written in the catalog: `effortLevels()` gives the levels of a connection's model, `effortFor()` the level a call sends (the saved one when the model takes it, else none), `effortLabel()` a level's word (`aiConnections.call.effortLevels`, else the provider's own name). A whole answer is read from every text block, in order. Each provider's model list has an address (`modelsEndpoint`); Anthropic's comes in pages (`modelsPageSize`, `nextModelsCursor()`). Its `defaultModels` are the built-in list a test offers only when the provider's own list cannot be read. A 404 is the category `not_found`. Used by `ai-connections.js`, `ai-call.js` and `preview-ai-tools.js`. |
| `pages/ai/lib/connections-store.js` | v3 storage CRUD (`aiConnectionsV3`), `getActive()`, `recordStatus()`. A connection keeps its `maxOutputTokens` (null: the default), and for Anthropic its `modelEfforts` (the levels each model takes, as the provider's list said when it was read) and its `effort` (the level saved; null: the provider's default, none sent). |
| `pages/ai/lib/ai-call.js` | Browser-direct AI dispatcher (`QSAiCall.call`) with SSE streaming + abort + typed errors; a 404's message says, in the panel's words, that the model does not exist at the provider (retired, or its name mistyped), with its name and the status. `QSAiCall.test()` reads the provider's model list, every page of it, and sends no message, so a test costs nothing; beside the models it returns the effort levels each takes (`efforts`), empty when the list was not read. Its result says why the answer ended: `finish` is `stop`, `length` (cut at the output limit), `other` (the provider stopped it) or null, and `finishReason` is the provider's own word. A stream that breaks off throws with what had arrived (`partial`). Its `usage` is the answer's token counts as the provider reports them (`input_tokens`, `output_tokens`), null when it sends none; a stream's counts are its events' put together, each count the largest it reached (Anthropic sends the input count when the answer starts and the output count when it ends). |
| `pages/ai/lib/stream-parsers.js` | Per-provider SSE chunk parsers consumed by `ai-call.js`. Each keeps the provider's reason the answer ended (`finish`) and reads an error sent mid-stream. |
| `pages/ai/lib/local-presets.js` | Prefill values for the local AI wizard (Ollama, LM Studio) including origin-scoped CORS instructions. |

### 5.5 Preview subsystem (`pages/preview/`)

| File | Purpose |
|---|---|
| `preview.js` | Main orchestrator — mode/node/iframe/layout/component/snippet/drag/mobile. **Monolith.** |
| `preview-state.js` | Shared state hub (getter/setter/listener); a class's or an id's selector, and a selector read back. |
| `preview-navigation.js` | Element navigation: to the parent, a sibling or the first child, by button and arrow key. |
| `preview-iframe-inject.js` | The editor's part inside the page: the outlines, a selection, a move, a text edited in place, and what the panel has the page show. The page loads it itself, as `scripts/qs-editor.js` under the project's own address (§8.5). |
| `preview-sidebar-resize.js` | Sidebar resize + persistence. |
| `preview-style-selectors.js` | Selector browser. |
| `preview-style-editor.js` | Property editor (color picker, `var()` support). |
| `preview-style-motion.js` | Animation / keyframe editor (§8.11). |
| `preview-style-source.js` | Source view — raw stylesheet editing in CSS mode (§8.10). |
| `preview-style-theme.js` | Theme variable editor (light / dark scope). |
| `preview-transition-editor.js` | The State & Animation Editor (CSS → Selectors → a selector → **Animate**): a selector's transitions and its base / trigger state styles with animations. |
| `preview-js-interactions.js` | Element-level interaction (event) editor + verb picker (§9.9). |
| `preview-translation.js` | Translation Manager mode (§8.9). |
| `preview-agent-band.js` | The band that says an assistant is working on the site (§8.2, *While an assistant works on the site*): what it asks, when, and what it says. |
| `preview-simple-add.js` | The simple Add (§8.1, *The simple Add*): what each item of the list sends, its keys' names, and taking back a refused add. |
| `preview-srcset-field.js` | A `srcset` edited as rows (§8.1, *A srcset's field*): the kind, the rows, `sizes`, `type`, the written line and its text; its rules are `core/srcset.js`'s. |
| `preview-ai-tools.js` | Workflows mode (`ai-tools`, the file named after the panel's first name, AI tools) — workflow list, runner, batch execution (§8.12). |
| `preview-drag.js` | Drag-mode UX. |
| `preview-repeat.js` | Select's repeats: the block that says where a list comes from, what is saved and removed, and one value put in one place (§9.7, *Repeating an element*). |
| `preview-repeat-form.js` | The form of a repeat: the lists of the page, the first entry of the one chosen, and the field chosen beside each part of the element. |
| `contextual-complex/` | Per-kind complex-element wizards (§8.7). |

### 5.6 CSS Refiner library (`lib/css-refiner/`)

A self-contained CSS analysis library consumed exclusively by `pages/optimize.js`:

- **Core** — `constants.js`, `css-parser.js`, `utils.js`
- **Analyzers** — `empty-rules.js`, `color-normalize.js`, `duplicates.js`, `media-queries.js`, `fuzzy-values.js`, `near-duplicates.js`, `design-tokens.js`
- **UI** — `components.js`, `diff-view.js`

All analyzers consume an AST and emit suggestions with diff metadata.

### 5.7 Code editor library (`lib/code-editor/`)

A small in-tree code-editor widget consumed by the Source view in CSS mode (§8.10):

- **`code-editor.js`** — textarea-over-pre widget. A transparent `<textarea>` handles all input (caret, IME, undo/redo, paste, selection); a `<pre>` behind it renders the tokenizer's coloured output; a left-side `<div>` gutter paints line numbers. All three scroll in sync. Pluggable tokenizer via `QSCodeEditor.tokenizers.<langKey>`.
- **`css-tokenizer.js`** — CSS tokenizer registered as `QSCodeEditor.tokenizers.css`. A frame stack tracks block nesting so selectors inside `@media` and other block at-rules classify as selectors, not properties. Token classes: `qs-tk-comment`, `qs-tk-string`, `qs-tk-atrule`, `qs-tk-selector`, `qs-tk-property`, `qs-tk-number`, `qs-tk-var`, `qs-tk-punct`.

The widget exposes `getValue / setValue / focus / destroy / resetScroll / setMatches / clearMatches / scrollRangeIntoView / scrollToLine`. Search-match overlay (used by Source view) paints into a separate `<pre>` layer between the highlight and the textarea.

### 5.8 Easing picker library (`lib/easing-picker/`)

A self-contained `cubic-bezier()` curve picker consumed by the Motion tab (§8.11) — the Animation Preview modal's timing-function field and the Transition wizard's easing input both open it.

- **`easing-picker.js`** — a dialog of the panel's one modal (§5.1), centred, in a second layer above the dialog that opened it, with a 220×220 SVG curve canvas, two `pointer`-event-driven control-point handles, 5 preset chips (`linear` / `ease` / `ease-in` / `ease-out` / `ease-in-out`), 4 numeric inputs (`x1`, `y1`, `x2`, `y2`) and an animated dot preview that runs the current curve over a horizontal bar (replay button to retrigger). The focus starts on `x1` and goes back to the button that opened it; its × at the top right, **Cancel**, Escape and the backdrop cancel; taller than a short screen, it scrolls.

Public API: `QSEasingPicker.open({ value, onConfirm, onCancel })` → on confirm returns the resulting easing string (named preset if values match exactly, otherwise `cubic-bezier(x1, y1, x2, y2)`). Also exposes `close()`, `PRESETS` (name → `[x1, y1, x2, y2]` array), and `parseValue(string)`.

---

## 6. Storage key registry

Almost every localStorage / sessionStorage key is declared as a constant in `js/core/storage-keys.js`. The exception is the admin language, which `layout.php` reads and writes directly as `quicksite_admin_lang`: it is needed by the language bootstrap that runs before any script loads, including the registry itself.

On an installation of one address, the panel and every project share **one
browser-storage origin** — a path is not part of an origin, so `/admin/` and
`/p/<id>/` address the same store. Where each project has a host of its own
([ARCHITECTURE.md](ARCHITECTURE.md) §7, *Previews on hosts of their own*), the panel has a
store of its own and so has each project, kept apart by the browser. One rule keeps the
three parties apart in a shared store, and holds in either case:

- **A site's keys are namespaced by project.** `qs.js` writes, reads and removes every
  author key as `qsp_<projectId>_<key>`, so two projects on one host cannot collide on
  an identically-named key (§9.10), and a page cannot reach the panel's own keys
  (`quicksite_`, `quicksite-`, `qs_`, `qs-`) whatever an author calls a key: `qs_x` on a
  page is `qsp_<projectId>_qs_x` in the browser.

The prefix is never hidden from the author: `/admin/storage` shows it as a fixed
chip in front of the key field while you type, each card carries a `stored as`
line, and the generated Cookies page prints the full physical name a
visitor will find in their browser. The registry itself stores only the declared
key — see §9.10.

Authentication keeps one thing in browser storage, and no password or token: the username a registration or the first run just assigned (`assignedLogin`, below), until the first sign-in in this browser. The session lives in an HttpOnly cookie the page cannot read, and the per-session token is page-embedded and held in memory (`api.js`).

The panel's pages set one cookie of their own: `qs_admin_lang`, the language picked in the panel's menu, a language code and nothing about anyone. It is the browser's choice, kept whether or not someone is signed in, so the sign-in page speaks the language picked before it: HttpOnly, `SameSite=Lax`, `Secure` when the page came over HTTPS, scoped to the panel's path, for a year from the last pick. Where the installation declares its hosts, the way to a preview sets another, `qs_open`, `HttpOnly` and scoped to the panel's path too: which page this browser was last sent on to, as a hash, and how many times in a row, for fifteen seconds (§9.14). The session's cookie is the user interface's, written by the engine at the account door: with the shipped implementation `__Host-qs_session` over HTTPS and `qs_session` over plain HTTP (ARCHITECTURE.md §3, *The shipped implementation*). Every cookie QuickSite sets has a name starting `qs_` or `qsp_` (§9.5, *A server call*), so an author may not give a cookie such a name: an API's CSRF cookie (§9.5) and a storage item of scope cookie (§9.10) refuse one, in any letter case. No page posts a form: a page's script sends its request to the account door, and signing out is an operation there too, never a link.

| Constant | Storage | Used by |
|---|---|---|
| `adminPrefs` | localStorage | `utils.js`, `admin.js`, `settings.js` |
| `pendingMessage` | sessionStorage | `utils.js`, `admin.js` |
| `apiAuthTokens` | localStorage, per project (the key gets `:<project>` appended): a panel key, which no page of any project reaches. The panel reads nothing under `qsp_`, so what a page keeps under the bare name `qs_api_auth_tokens` is the page's own | `apis.js` — the tokens typed for tests of Bearer and Basic APIs (§9.1): those of the rows the page shows, any other removed when it draws its list; never an API key, which the server keeps |
| `aiConnectionsV3` | localStorage / sessionStorage: written to localStorage when `aiPersist` is `'true'`, to sessionStorage otherwise (the other copy removed); read from localStorage first | `connections-store.js` (canonical), `ai-connections.js` |
| `aiKeysV2` | localStorage / sessionStorage | `connections-store.js` — read-only, for the v2 → v3 migration; `settings.js` — read-only, for the Settings page's AI status |
| `aiDefaultProvider` | localStorage / sessionStorage | `connections-store.js`, `settings.js` — read-only: the v2 default provider, read by the migration and by the Settings page's AI status |
| `aiPersist` | localStorage | `connections-store.js`, `ai-connections.js`, `settings.js` |
| `aiAutoExecute` | localStorage | `preview-ai-tools.js`, `ai-connections.js`, `settings.js` — **Run without stopping**: on only once `'true'` is stored (all three read it so) |
| `aiKeptSteps` | localStorage | `workflow-runner.js` — what a stopped run did not reach, per account and project (the key gets `:<account>:<project>` appended): the workflow and the run's parameters, the steps of the phase it stopped in that did not run, without any secret typed in them, and its later phases (by name, resolved when the kept run reaches them), and the stored path of each picture the run brought in by its link (`swaps`), dots in the place of a key in that link; offered again from the panel's banner, never run on their own (§8.12) |
| `styleSourceDraft` | localStorage | `preview-style-source.js` (visual-editor CSS mode → Source view; debounced draft of unsaved edits, kept with its project and offered back only in that project on the next entry, cleared on save, on **Cancel** (the file read again) and on discard) |
| `sidebarWidth` | localStorage | `preview-sidebar-resize.js` — the visual editor's options panel's width in pixels, as its handle left it; stored as `quicksite_sidebar_width` |
| `previewFrame` | localStorage | `preview.js` — the visual editor's device and each device frame's last size, as JSON (`{"device": "mobile", "sizes": {"mobile": [375, 667], "tablet": [768, 1024]}}`); one per browser, for every project. A missing, malformed or out-of-range part gives that part's default (§8.3) |
| `toolsShowNames` | localStorage | `preview.js` — whether the editor's tool row, and the actions of its Select and Text panels, show each button's name beside its icon (**Show names**): `'false'` hides them, anything else shows them; stored as `quicksite-tools-show-names` |
| `emulateComponent`, `emulatePage` | localStorage | `preview.js` — the sample values an Emulation fills the preview with, as JSON: per project and component (`qs_emulate_component:<project>:<component>`) or page (`qs_emulate_page:<project>:<route>`); kept in this browser, nothing written to the project |
| `addLastTab` | localStorage | `preview.js` — the tab the advanced Add form last opened on, any of its five, Text included; with none kept, the form opens on HTML Tag, its first tab |
| `addPreviewExpanded`, `addPositionExpanded`, `addAdvancedExpanded` | localStorage | `preview.js` — whether each folding section of the Add form is open (`'1'`) or folded (`'0'`); `contextual-add.php` names each on its header (`data-storage-key`) |
| `tagShowHtmlCode`, `addFavoriteTags` | localStorage | `preview.js` — the Add form's HTML Tag tab: whether a tag's example is shown as its HTML (`'true'`) or drawn, and the tags starred as favourites, newest first, as a JSON list of ten at most; stored as `tagSelector_showHtmlCode` and `qs-add-favorite-tags` |
| `editorLanguage` | localStorage | `site-words.js` — the language a site's words are edited in, per project (`:<project>` appended): the visual editor's toolbar **Language**, its Translations tool, the Translations page and the Storage and Privacy pages start on it, and a change in any of them is kept; a language the project no longer has reads as its default (§8.9, §9.10, §9.11, §9.20) |
| `socialPreviewDevice` | localStorage | `social-previews.js` — the device the Social previews page draws its cards for: `'phone'`, or anything else (or nothing) for a computer; one per browser, for every project (§9.19) |
| `workflowsList` | localStorage | `preview-ai-tools.js` — the Workflows panel's workflows last opened, newest first (three kept), and the groups left open once the list folds, as JSON (`{"recent": ["restyle"], "open": ["look"]}`); one per browser, for every project. A missing or malformed part reads as empty, and a failure to read or write is silent (§8.12) |
| `workflowsBackupNoteHidden` | localStorage | `preview-ai-tools.js` — the Workflows panel's backup message put away for good (`'1'`); stored as `quicksite-ai-tools-backup-note-hidden` (§8.12) |
| `workflowsOptions` | localStorage | `preview-ai-tools.js` — the Workflows panel's Options as JSON (`{"noAi": false, "nothingDeleted": false, "compact": true, "unrunnable": false}`): the two switches, the compact view and the box that shows the workflows the role cannot run; one per browser, for every project. A missing or malformed part reads as unticked, and a failure to read or write is silent (§8.12) |
| `assignedLogin` | localStorage | `api.js` (`QuickSiteAPI.assignedLogin`) alone — the username just assigned to an account made in this browser, by registration or the first run, as JSON (`{"login": "…", "at": <milliseconds>}`); the sign-in page shows it and fills the username field with it; dropped by the first sign-in in this browser, and read as nothing once 24 hours old; stored as `qs_assigned_login` (§9.14) |

---

## 7. PHP → JS config injection

| PHP file | Injects into | Notable fields |
|---|---|---|
| `templates/layout.php` | `window.QUICKSITE_CONFIG` + `QSPanelWords` | `apiBase`, `adminBase`, `baseUrl`, `projectFileBase` (where the panel draws the edited project's files from, §9.15; empty with no project), `publicSpace`, `access` (what you may do, the one list of §1: `commands`, `role`, `name`, `projects`), `currentProject`, `globalCommands`, `starredProjects` (the account's starred project ids, §8.0; `null` where the user interface keeps no stars), `keepsMembers` (whether the user interface keeps who belongs to a project, §9.12; `false` on the sign-in pages), `memberships` (what `listMyMemberships` answers you, its `data`; `null` when nobody told, and on the sign-in pages), `panelMode` (the account's mode, `null` until its first pick and where the user interface keeps no preferences: a display preference, never an authorization input), `writeRate`, `defaultLang`, `multilingual`, `token` (the per-session token), `apiUrl` (every page but the sign-in pages), `adminLang`; the words every page's scripts read: `common`, `nav`, `writeRate`, `shortcuts`, `panelMode`, `commands`, `roles` (the names of the shipped implementation's roles) and `door` (the account door's answers) |
| `templates/pages/settings.php` | `QUICKSITE_CONFIG`, before the layout's block, which merges its own keys into it + `QSPanelWords` | `aiSettingsUrl`, `quicksiteVersion` (`null` when the `VERSION` file cannot be read); the parts of `settings` its script reads |
| `templates/pages/dashboard.php` | `QSPanelWords` | `dashboard.projects`, `dashboard.newProject`, `dashboard.storage`, `dashboard.sitemap`; for the New Project dialog, the name of *Start from a template* and, one by one, the words of `preview` that the shared picker and runner read |
| `templates/pages/history.php` | `QUICKSITE_CONFIG`, before the layout's block, which merges its own keys into it + `QSPanelWords` | `commandUrl` (where a row's command links), `consoleEnabled`; the parts of `history` its script reads |
| `templates/pages/builds.php` | `window.QS_BUILDS_CONFIG` + `QSPanelWords` | the edited project and its label, and the two pages a missing build key is entered on (`oauthPageUrl`, `apisPageUrl`); `builds` |
| `templates/pages/apis.php` | `QSPanelWords` | `apis`, the storage-key picker's `complexWizard.storageKeyPicker`, and `storage.categories` |
| `templates/pages/embed-security.php` | `QSPanelWords` | `embedSecurity.errors`, `.blockEverything`, `.noRules` |
| `templates/pages/media.php` | `QSPanelWords` | `media` |
| `templates/pages/privacy.php` / `storage.php` | `QSPanelWords` | `privacy` / `storage`: every word the page shows, its dialogs' and toasts' included |
| `templates/pages/sitemap.php` | `QSPanelWords` | `sitemapPage`, and the counted `dashboard.sitemap.urlCount` / `routeCount` the Dashboard's card shares |
| `templates/pages/preview-config.php` | `window.PreviewConfig` + `QSPanelWords` | the editor's data — its addresses (`baseUrl`, `previewBase`, `adminUrl`, `structureUrl`), where the installation declares its hosts whether the project's id can be a host's name (`previewHost`, §8.5), the edited project, the special pages, the routes' resolvers and their sample defaults, the field names their endpoints' response descriptions give (`rowFields`, for whoever may run `getRepeatEntry`), the names of the APIs and endpoints they read (`sourceNames`, for whoever may run `listApiEndpoints`), the theme-mode settings and the languages (`multilingual`, `defaultLang`), plus `tagInfo` (`TagRegistry::editorPayload()` — the tag classification, mandatory params, per-tag defaults and translation-key params the editor works from), `controls` (the names of the editor's controls your commands allow, §8.1), the Workflows list's rows and groups (their words resolved by PHP in the panel's language, from the workflow files' keys); its words: the `preview` and `complexWizard` sections, the `socialPreviews` and `translations` sections its description field and Translation tool share with those pages, `aiConnections.call` (the AI library's messages) and `storage.categories` |
| `templates/pages/ai-connections.php` | `window.QSAC_ASSET_BASE` + `QSPanelWords` | the asset base the provider logos load from, so they resolve when the panel is not served from the domain root; `aiConnections` |
| `templates/pages/optimize.php` | `data-lib-ready` on `.optimize-page` + `window.CSSRefiner.t` / `.count` + `QSPanelWords` | `data-lib-ready` is `"true"` only when the CSS Refiner library is installed, and `optimize.js` does nothing otherwise; `CSSRefiner.t(name, params)` and `CSSRefiner.count(name, n, params)` are one-line callers of `QSPanelWords` with the prefix `optimize.cssRefiner.`, the words the Refiner's analyzers write; `optimize.cssRefiner` |
| `templates/pages/memberships.php` | `window.QS_MEMBERSHIPS_CONFIG` + `QSPanelWords` | `editedProject`, `buildsUrl`, `createUrl` (the Dashboard's *New Project* dialog; `null` for someone who may not run `createProject`), `trustWord` (the key of the sentence said where an invitation is accepted, §9.12); the parts of `memberships` its script reads, that sentence and `membershipAnswers` (a member command's refusals, below) |
| `templates/pages/members.php` | `window.QS_MEMBERS_CONFIG` + `QSPanelWords` | `project`, `projectLabel` ("Name #id"), `myUserId`, `command` (the one command the page reads its lists with, §9.12: `listMembers` or `getProjectRoster`), `answer` (that command's whole answer, as it was when the page was drawn), `keepsContacts` (whether the user interface keeps the people you have worked with, §9.12), `trustWord` (the key of the sentence said where somebody is let in, §9.12); the parts of `members` its script reads, those of `memberships` that say how a proposal is withdrawn, and `membershipAnswers` (a member command's refusals, below) |
| `templates/pages/account.php` | `window.QS_ACCOUNT_CONFIG` (through `qs_inline_script_json()`) + `QSPanelWords` | `loginUrl`; `account.password`, `account.sessions`, `account.delete`. Never the username — the deletion's typed confirmation is checked by the user interface (§9.13) |
| `templates/pages/agent-access.php` | `window.QS_AGENT_ACCESS` (through `qs_inline_script_json()`) + `QSPanelWords` | `list` (the whole answer of `listAgentTokens`), `spent` (by agent's id, how many changes each has made), `offers` (which operations are offered), `projects` (the person's, with their role in each, whether they read its history and whether they may save a backup of it), `editing`, `historyUrl`, `text` (the text to give, its places empty); `agentAccess`, `dashboard.storage.noMatch`. Never a token nor a connection code (§9.24) |
| `templates/pages/command-form.php` | `window.QS_COMMAND_GROUPS`, `QS_SNIPPET_CATEGORIES`, `QS_TAG_GROUPS` + `QSPanelWords` | the console's command groups (each category's name a word in the panel's language, resolved by the server), the snippet categories and the tag groups, as data through `qs_inline_script_json()`; the parts of `commandForm` its script reads and each snippet category's word |
| `templates/pages/oauth-providers.php`, `social-previews.php`, `translations.php` | `QSPanelWords` (Social previews also `window.QS_SOCIAL_CONFIG`) | `oauthProviders`, `socialPreviews`, `translations` |
| `templates/pages/login.php`, `register.php`, `setup.php` | `QSPanelWords` | `login.showPassword`, `login.hidePassword` (the password field's eye); the sign-in page `login.registered` (the assigned username's note); registration `register.passwordMismatch`, `register.usernameNotice`; the first run `setup.tokenWhere.file`, `setup.passwordMismatch`, `register.usernameNotice` |

**The one way a word reaches a script** is `QSPanelWords` (`js/core/panel-words.js`, the first script file of every page's `<head>`, after the inline language bootstrap). A page's template hands its scripts the sections they read, before them, with `<?= __adminWords([paths]) ?>` (`AdminTranslation.php`): each path's whole sub-tree in the panel's language, at its own path, written through `qs_inline_script_json()` so that no word can end the script; a path may be a part of a section another page owns (`complexWizard.storageKeyPicker`). No page writes an object of words of its own, and nothing copies words by hand. A script reads a word by its key's whole path: `QSPanelWords.t(path, params)` fills its `{name}` parts (the one placeholder of a script's word), and a path that holds no word answers the path itself, never English and never empty; `count(path, n)` reads a counted word's `<path>.one` or `<path>.other`, chosen by the browser's `Intl.PluralRules` in the panel's language (French counts 0 as one, English as other), the number written in that language; `parts(path, params)` cuts a word at its `{name}` parts and gives each its value as it is, a string or an element (a version drawn in a `<code>`), so a sentence holding an element stays one word; `list(items, type)` joins items the panel language's way; `number()` and `date()` write a figure and a date in the panel's language, and `QuickSiteUtils.formatSize()` a size, its units words of their own (`common.size.*`). A page's own lookup is a one-line caller with a fixed prefix (`QSComplexWizard.t()`, `complexWizard.`; the Sitemap's `t()`, `sitemapPage.`; `QuickSiteAdmin.t()` and `QuickSiteUtils.tCommon()` take the whole path and `common.` the same way), never a fallback of its own.

**How a word is written** — its placeholders, its counted forms, the join words the code reads for a label's punctuation (`common.join.colon`, `common.join.semicolon`), what stays English — and the French glossary are in `PANEL_TRANSLATION.md`.

**A template escapes every word it writes**: `adminEscape(__admin(key))` in HTML text, `adminAttr(__admin(key))` in an attribute, and `adminEscapeCode(__admin(key))` for a word that holds `<code>` on purpose (it escapes the word whole, then gives back `<code>` and `</code>` alone). `__admin(key, params)` takes its parameters and nothing else: there is no English second argument, and a key no language holds answers its path. Its PHP twins of the browser's rules are `__adminCount(path, n, params)` (a counted word, its category from the `intl` extension when it is there, else *one* for 1) and `__adminSize(bytes)` (the same tiers and words as `formatSize()`). A role's name is a word too: one of the shipped implementation's roles has `roles.<id>` (`QuickSiteUtils.roleName(id)` in a script, `__adminRole(id)` in a template), and any other implementation's role shows its id, as no word names it. A language's words are laid over the English ones **key by key** (`AdminTranslation`), so a word its file leaves out reaches every handed section and every `__admin()` call in English, even inside a section the file holds; only a word no file holds, English included, shows its path.

**The panel's own server answers are in the panel's language.** `/admin/api` answers through `AdminTranslation`, which takes the language there from the request's `Accept-Language` header alone and never opens the session (`AdminTranslation::takeLanguageFromHeader()`, called by `qs_admin_json_boot()` before anything reads a word): `js/core/api.js` sends the panel's language (`QSPanelWords.lang`) on every call to it. Its words are the `answers` section (a refusal, the one of a request another site's page sent included, *Unauthorized* on a 401, sent with `WWW-Authenticate: Bearer`), and the console's option labels the API serves are `commandForm.apiOptions.*`. A command's own message, passed through by an arm, stays as the command wrote it, in English; the one command that answers the panel's words, `listSiteTemplates`, takes its language the same way, after the one its `lang` names.

**A member command's refusal is said by its code**, in the panel's language, on the *Project members* and *My memberships* pages: `QuickSiteAPI.membershipSays()` reads the word `membershipAnswers.<code>`, or the page's own word where the code says more there (*Only the project's owner can transfer it.*). The answer is the user interface's (ARCHITECTURE.md §3, *Who belongs to a project*): a code of a deployer's own implementation that the panel has no word for shows the answer's own message.

`currentProject` is the user's **edited** project (§8.0) — the client prepends a `p/<currentProject>/` marker to project-scoped Management calls so the server acts on it; `globalCommands` is the set of commands called without that marker. There is no schema or runtime validation on injected objects. The layout writes its config after the page's template, all of it through one call of the inline-script encoder (`qs_inline_script_json()`), into the object the page may have started (`Object.assign(window.QUICKSITE_CONFIG || {}, …)`): a key a page sets stays, and a key both write is the layout's. Treat the injected globals as read-only by convention.

`writeRate` is the account's write rate as the page loads (COMMAND_API.md *Per-user resource limits*): every window with what is left of it and when it frees, the batch runner's wait limit, the commands that never count, and a short tag naming the account in browser storage (never its id). It is `null` on the sign-in pages. From then on `js/core/api.js` keeps it current from the `RateLimit` / `RateLimit-Policy` headers of every counted answer (`QuickSiteAPI.getWriteRate()`, `countsAsWrite()`), and says a write-rate refusal in the panel's language. Whenever a window is set, the **header shows what is left** of the window closest to its limit — every window, one per line, in the panel's bubble on hover and on keyboard focus — and redraws when an answer moves it or a window refills; with no window it shows nothing. Every Management call in the panel goes through the API client, so no write escapes the figure.

---

## 8. Visual editor (preview subsystem)

The visual editor is the panel's flagship feature. It runs in the admin shell driving a preview iframe loaded with `?_editor=1`. The renderer (server side) emits `data-qs-node` and `data-qs-struct` attributes so the iframe can map clicks back to JSON paths.

### 8.0 Which project the editor edits

The panel edits one project at a time — the user's **selected project** (a per-user preference; ARCHITECTURE §7), or, with none selected, the first of their projects by name, then id. The header carries a **project picker** listing the projects the user is a member of, each as **"Name #id"** and sorted by name (a project without a name of its own is shown by its id; two projects may share a name, the id tells them apart); changing it asks the account door's `selectProject` and does a cache-busted reload, so the header badge, the editor's command target, and the preview iframe all follow together. The dashboard's project switch, the *Edit this project* and **Builds** buttons on My Memberships, the switch to another project where a request waits on Project members, and New Project's second try at switching go through the same name, and each says a refusal in the panel's words (`QuickSiteAPI.doorSays()`). Accepting an invitation asks the same name to open the project: when that is refused, the invitation stays accepted and the page stays, with no refusal said.

This pointer is **not** a command. Which project a person has open is theirs, not any project's: the user interface keeps it for them (ARCHITECTURE.md §3), and the command API names its project in the URL marker instead and has no notion of a current one. The door's `selectProject` takes `{"project": "<id>"}` and refuses a project that is not among the caller's with `403 account.project_not_yours`, the same answer whether the project exists or not (COMMAND_API.md, *The account door*), so the panel can never open a project it cannot edit. The value is a UX default and never an authorization input: every request is authorized afresh in the project it names.

**The header's project list.** It is the panel's searchable dropdown (§9.9.2): its first line is the edited project's name, whole, which the header may cut; under the search are the other projects. Type a part of a project's name or its id, and only the matching projects stay. The account's **starred** projects come first, each with ★ before its name, then the others by name. The header sets no star — the ☆ on the dashboard's first line does, for the edited project, and so does the one on each row of My Memberships → *My projects*; a star set there re-orders this list at once. With one project the header shows a plain badge. A switch the server refuses, or one that fails, puts the list back on the edited project, under the error toast; choosing the edited project again sends nothing.

**Where the list reads from.** It shows the projects the user interface answers for you (ARCHITECTURE.md §3, *Which projects are theirs*), asked once as the page is drawn, without one whose folder is gone; the dashboard's lists and My Memberships → *My projects* read the same answer (`listProjects`). A project you join, leave or are taken out of shows or goes with the next page you load.

**Starring** is yours too, kept for you by the user interface where it keeps stars (its optional part `UserStars`, ARCHITECTURE.md §3): the door's `starProject` with `{"project": "<id>", "starred": true}` (or `false`, also taken as the text `true` or `false`; any other value is `400 request.invalid_parameters`, its `errors` naming `starred`) writes the star and answers every star you have then (`data.stars`). A project that is not among yours is refused as selecting one is (`403 account.project_not_yours`), to unstar it too; a star on a project you no longer belong to is never read back. A refused star says so in a toast, in the panel's words (`QuickSiteAPI.doorSays()`). A star decides nothing but the order of your own lists. The page receives the stars as `QUICKSITE_CONFIG.starredProjects`, asked of the user interface once, before the page is drawn (`AdminRouter::panelChoices()`); `QuickSiteAdmin.orderProjectSelect()` orders a project dropdown from them and `starredFirst()` a list of rows, each again whenever a star changes (`quicksite:stars-changed`). **Where the user interface keeps no stars**, `starredProjects` is `null`, no page draws a star (`QuickSiteAdmin.keepsStars()`), and the door answers `starProject` with `404 account.unknown`.

An account that is a member of no project has nothing to edit. `/admin/preview` sends it to the dashboard with a note saying the editor needs a project and pointing at creating one or being invited to one — the editor is never opened bound to nothing, and the header's "Back to site" button is hidden, since there is no site to go back to. This applies only when there is no membership at all; asking for a project you are simply not a member of is refused by the usual gates. The note, and the dashboard's own line for an account in no project, speak of creating one only to somebody who may (`createProject`); anyone else is told to ask a project's owner for an invitation, or to ask to join a project. On the dashboard that line is *You have no project yet.*, then *Create your first one: start blank, or from a template.*, for somebody who may create one, which the first person of an installation sees first; anyone else reads *You are not a member of any project yet.*, then that ask. The New Project dialog opens when its button is pressed, never by itself.

The preview iframe loads the edited project in editor mode through its per-project live view (`/p/<id>/?_editor=1`) — the same way for every project, since none is privileged. That view registers the shared fatal handler (ARCHITECTURE §8), so a PHP fatal inside the previewed project shows a neutral error page under a `500` rather than a stack trace, and the details go to the PHP error log — or into the page too, if the install declares itself development. "Back to site" resolves to that same view. On an installation of one address, every project authenticates on the panel's own session cookie — the iframe is a plain browser navigation with no headers of its own, and the cookie covers the whole origin. Where each project has a host of its own, that cookie never reaches it: the browser reads the project's pages by a pass, which the editor takes before it sends the iframe there (*How it works*, below). The iframe URL carries a per-load cache-buster so a switch always loads the new project fresh — the editor's command target and the iframe DOM can never drift onto different projects.

### 8.1 Modes

The row under the toolbar exposes seven tools, each backed by a `data-mode="..."` button (Select, Move, Text, CSS, Interactions, Translations, Workflows). Source: `secure/admin/templates/pages/preview/tools.php`. Add is an eighth mode with no button of its own (`add`: the form Select's **Add** and **Edit Params** open, `contextual-add.php`). Select also carries the four arrows to the parent, the siblings and the first child, and, on a component, **Variables**, **Enums** and **Emulation** (Emulation also on a page whose route has a parameter or a resolver), and **Translate from CSV** on a table (§8.7); the Text tool is not offered while a component is the edit target.

| Button | Mode | What it does |
|---|---|---|
| **Select** | `select` | Click an element → inspect node, add a sibling/child (a child only where the element can hold one: not a text, a component or a void element such as an image), **edit its params + class + mandatory attrs in place** (via **Edit Params**; a class is kept as it is written, `md:flex` or a component's `{{variant}}`, and one typed with a space is refused, with the reason), duplicate, save as snippet / component, or delete (after a question): each action is its icon and its name, one per line, **Add** green, **Edit Params** orange with the shared pencil, **Delete** red with the shared bin. With **Show names** (at the start of the tools' row) off, each action is its icon alone, in one row that wraps, its tooltip and its screen-reader label naming it; the Text tool's **Delete this text node**, red as well, follows the same choice. |
| **Move** | `drag` | Drag an element before, after or into another of the same structure (`preview-drag.js`, the drop zones in `preview-iframe-inject.js`). A drop into an element makes it that element's last child, and is saved as `moveNode`'s `inside-end`. **Undo** and **Redo** save the restored position within that same structure. No drop into an element is offered over a text, a component, or a void element such as an image: there, only before and after. A press selects an element, and **Lock** keeps it selected through any number of drops. A finger scrolls the page: a tap selects, and only a locked element is dragged, by a press on it. |
| **Text** | `text` | Inline-edit a text node's translation **for the currently selected language**. A translated text takes bold, italic and underline (Ctrl+B, Ctrl+I, Ctrl+U) and a line break (Shift+Enter), written as the word's formatting markers (§8.8); a text that takes no formatting stays plain. Edits the value, never the key. A paste is plain text on one line — the clipboard's text, each run of line breaks a space — inserted as typing is, so Ctrl+Z undoes it; when an edit ends, the element holds exactly the text saved. |
| **CSS** | `style` | Click an element → CSS panel (Theme / Selectors / Motion tabs); edits apply to the element's selector with full pseudo-state support. The Theme tab includes an inline **+ Add variable** form per section (Colors / Fonts / Spacing) for scope-aware writes (current light/dark scope, optional "also other scope" when dark mode is enabled). Its **Theme Mode Settings** (dark mode support, the default mode — Light, Dark or System — and whether a visitor can switch, saved by `setThemeMode`) say under *Visitor can switch* that with System the site follows each visitor's device even without a switch; when the **Theme mode** workflow saves the mode, the three controls show what it saved, System included. The Motion tab carries two sections: **Selectors with motion** (transitions + animations + a "hover-state-only" diagnostic) and the **Keyframes library** below — see §8.11. In advanced mode, a designer and the roles above it also see a top-row **Source** advanced view that opens the whole `style.css` in a code editor — see §8.10. |
| **Interactions** | `js` | Event editor (`preview-js-interactions.js`). Three CRUD-capable panels: **per-element interactions** (the selected node's `onclick`/`oninput`/etc.), **Page Events** (page-level `onload`/`onresize`/`onscroll`), and **State Stores** (page-scoped state). Each interaction is a `{{call:fn:args}}` chain using a QS.* verb from the catalog. An element's event list offers the events the interaction commands accept, in two groups: **Common for** the element's tag, and **Less common**. |
| **Translations** | `translation` | Site-wide translation key manager (`preview-translation.js`). Per-language coverage % + counts, scope picker (Pages / Layout / Components), inline row-expand editor, per-row + bulk delete. Mono- and multi-lingual. See §8.9. |
| **Workflows** | `ai-tools` | In-editor workflow runner. A searchable list of the workflows, grouped by what you want to do, each row saying in words what a run does; picking one swaps the panel into a 3-zone runner (INPUTS / AI EXCHANGE / EXECUTION). Element clicks in the iframe behave as in Select mode — workflows with a `selector` parameter auto-fill from the current selection. See §8.12. |

**Which tools a role sees.** Each tool, and each of Select's buttons, is offered only to a role that holds the commands it sends, in either mode: one definition, `secure/admin/functions/editorTools.php` (`qs_editor_controls()`), names the commands of each, and one a role may not use arrives hidden (§1). Select reads, so every role has it. Its repeat controls require `getStructure`, `getSiteMap`, `getRepeatEntry` and `editStructure`. A viewer has Select alone, with none of its buttons that write (Emulation, which writes nothing, stays); an editor has every tool but CSS; a designer and the roles above it have them all. Workflows needs what adding an element needs: every shipped workflow but one writes the site, and the one left runs what is pasted into it. A tool not offered cannot be entered (`switchMode()` goes to Select instead), and the Delete key acts only where Select's bin is offered. The server still checks each command. The toolbar's **Title** and **Description** fields are in the same definition (`toolbar.title`, `toolbar.description`): each is shown only to a role that holds the command it saves with, `editTitle` and `setSocialPreview`, so a viewer sees neither. The Interactions tool's **Response Mapping** (§9.2) is in it as well (`interactions.response-mapping`, which needs `editApi`): the page holds it hidden, and the script that shows it reads in `PreviewConfig.controls` whether it is offered.

**The simple view.** In simple mode (§5.1) the editor leaves out what a beginner does not need: the **Interactions** tool, CSS's **Source** and **Motion** (the tab, and a selected selector's **Animate**), and Select's **Repeat from server data**, **Save as Snippet** and **Save as Component**. Select's **Add** opens the simple Add in place of the five tabs. The same definition marks each of these `data-editor-advanced`, which the page's simple class hides, so a switch shows or hides them at once. A switch that would close the tool in use (Interactions, Source, Motion) or start an open Add form again first asks, **Switch** or **Stay**, saying what not saved there would be lost; **Stay** changes nothing. After **Switch** the editor leaves a tool the mode no longer shows for Select (Motion for Theme, Source for the page), and an open Add form starts again in the new mode on the same element and position. With nothing open, the switch happens at once. The mode decides what is drawn and nothing else.

**The simple Add.** A list of nine plain elements, each with a small form of its own, Before / After / Inside, Cancel and Add (`_simple-add.php`; what each sends, `preview-simple-add.js`):

| Item | What is added | Its form |
|---|---|---|
| **Text** | a paragraph, `<p>` | its text |
| **Title** | `<h1>` (Big), `<h2>` (Medium) or `<h3>` (Small) | its size, three cards side by side, each word in its own size; its text. It starts on Big on a page with no big title and on Medium on one that has one; while Big is picked on such a page, it says search engines read a page's big title as its subject, so one per page is best — a hint, never a refusal |
| **Button** | `<button>` with its text: `type="submit"` where it lands inside a form (it sends the form), `type="button"` anywhere else | its text, and a line saying which: it sends the form, or it does nothing until an action is given to it in Advanced, under Interactions |
| **Link** | `<a>` with its text and `href`; `target="_blank"` and `rel="noopener"` when **Open in a new tab** is ticked (unticked at first) | its text; where it goes: a page of the site from a list (a page whose address takes a parameter is not listed) or an outside address, written in full (`https://`, `http://`, `mailto:` or `tel:`) |
| **Image** | `<img>` with its `src`, and its short description as its `alt`, a key of its own; no description: the picture's own `alt` from Media as Media holds it (its key, §9.15), when it has one, else no `alt` | a file from Media; the short description |
| **Video**, **Audio** | `<video>` / `<audio>` with its `src`, and its play controls (the engine's default) | a file from Media |
| **List** | a bulleted list, `<ul>`, an `<li>` per line | its lines: three to start, **+ Add an item** adds one and each line's **×** removes it (one always stays); a line left empty takes its placeholder's words (*Item 3*) |
| **Block** | a plain box, `<div>`, empty | nothing: it is selected once added, an empty box you can see, to add elements inside |

There is no class, no ID and no key-or-literal choice: each text gets a translation key of its own, its word written in the language being edited only (the other languages hold no word for it, and the Translations tool lists the key there as unset), and named as the engine names the keys it generates: `<page>.item<N>` (a nested page's slashes as dots), `menu.item<N>`, `footer.item<N>`, `component.<name>.item<N>`, after the highest such number already used. Image, Video and Audio take their file with **Choose…**, which opens the Media picker; there it carries **Upload a file…** above the list, for a role that may upload, and the file uploaded is picked at once. Nothing opens by itself: **Add Element** with no file says so and puts the focus on **Choose…**. The form opens on **Inside** when the element selected is empty and can hold others (a new Block, an empty form), on **After** otherwise. Every item goes through the same commands as the advanced form: `addNode`, and for the List `addComplexElement` (its `list` kind), which adds the whole list or nothing. The keys are written first (`setTranslationKeys`, one call, in the language being edited); when the element is then refused, the keys that add wrote are deleted again (`deleteTranslationKeys`), the form stays open and says why. The list is fixed in code: each item needs a form of its own.

**The embed warning.** A banner above the page warns while the structure being edited (a page, the menu, the footer or a component) holds an embed (`<iframe>`) that the installation's embed policy does not cover: its address names no host the policy lists (the host itself or a subdomain of it, matched as `IframeSandbox` matches it), it has no host of its own (a relative address, which is this site), it names this site's own host, or it carries a `srcdoc`. Such an embed runs with the policy's default sandbox, the strictest the deployer set, and may stay empty. The policy is read with `getIframeSandbox`, once per page load; the check runs on the first structure shown, on every move through the Edit list and after every change of structure. The banner's **View policy** link to Embed Security is there only where the installation shows that page (setup item 11; §9's Embed security row); its × hides the banner until the page is loaded again. In the editor an embed lets the pointer through, so a click on it selects it, wherever it sits on the page (one at a page's top level included).

**Picking a target.** Picking the Menu or the Footer in the Edit list selects nothing, as picking a page does, and scrolls it into view in the frame. The frame shows a page with its menu and footer around it, so in Select a click on an element outside the target, whichever of the three it is, asks whether to switch: a yes moves the Edit list there with nothing selected, and a no leaves the outline and the panel on what was selected before. Workflows asks nothing, as a selection there acts on nothing, and Select does not take over a selection another tool made outside the target.

**Add-flow + canvas cues.** Adding an element (sibling/child) **auto-selects the newly inserted node** and scrolls it into view, so consecutive adds chain naturally without re-clicking. An element added *inside* one that holds text takes that text (`addNode` moves the target's text into the new element when the new element can hold children), and the canvas shows it there at once, the text once, without a reload. Empty / zero-size elements get a faint dashed outline — a min-size "empty-element hint" — so they stay visible and clickable on the canvas, an element just added included; it clears once the element gains content. (The hint reveals *empty* elements, not `display:none` ones.)

**Saving a selection as a snippet.** Select mode's *save as snippet* flow asks for a name, an id, a category and an optional description, and offers one checkbox: **"Save to my personal snippets (reusable in all my projects)"**. Leave it unchecked and the snippet belongs to the project you are editing, where every member of that project can use it. Tick it and the snippet goes to your own library instead — it follows you into every project you work on, and nobody else can see it, insert it, or delete it. The Add panel's **Snippet** tab lists all three tiers in one picker — the snippets shipped with the engine, your personal ones, and the current project's — with each entry labelled by the tier it came from. See [COMMAND_API.md](COMMAND_API.md) for how a name that exists in more than one tier resolves.

**The snippet preview.** Picking a snippet in the **Snippet** tab shows it in a small frame as a page will render it: a translation key shows its text in the project's default language (then English, then the key itself when the snippet has neither), with its formatting as a page draws it (a word's `<b>`, `<i>`, `<u>`, `<strong>`, `<em>` and `<br>` markers as elements; removed inside an `option`, a `textarea` or the other elements that show no formatting: [ARCHITECTURE.md](ARCHITECTURE.md) §2), a raw text (`__RAW__`) shows as written, and `alt`, `title`, `placeholder` and the `aria-*` labels translate a key the same way, their markers removed. **Show keys**, under the frame, shows every key and raw text as stored instead (`snippet.card.title`, `__RAW__Hello`). **Without current project style**, shown when the snippet carries CSS of its own, leaves the project's stylesheet out. Neither choice is remembered between visits. The frame is sandboxed without scripts and holds a fixed empty document: the editor builds the snippet in it element by element, so nothing the snippet carries, its CSS included, is ever read as HTML, and a tag the engine does not render is left out of the preview too.

**The tag picker's Text group** offers Bold (`b`), Italic (`i`) and Underline (`u`) after Strong and Emphasis. A tag that needs one of two params asks which first. A `<source>` holds `src` or `srcset`, never both (in a `<picture>` its `srcset`, in a `<video>` or an `<audio>` its `src`), so its parameters open on *One of: src, srcset*, required, with a choice of the two and none made, and a line saying which goes where; the chosen one's row appears alone, and a row not chosen is not sent, whatever it holds. **Add Element** with nothing chosen says *Choose one of: src, srcset.* and outlines the choice. Edit Params opens on the one the element holds; an element holding both (written another way) shows both rows and a line saying so, and keeps both until one is chosen. `addNode` refuses one with neither.

**A video or an audio names its file by `src`, or by `<source>` elements inside it**, one per file (the browser plays the first it can). Its parameters open on *File:*: a `src` row marked *Optional*, with Media's button, and a line saying it may be left empty and `<source>` elements added inside the element, one per file. The picker shows no star on either tag. Made empty, the element is a video being built: select it, then **Add Element** a `<source>` with *Inside*; *go to first child* (Select's arrow down) reaches a `<source>`, which draws no box of its own. Edit Params opens on the `src` the element holds, if any; clearing it is refused while the element holds no `<source>` (it would name no file), and every other change is saved, the class or the poster of a video fed by its sources among them.

**A srcset's field.** A `srcset`, the files of one picture at several sizes from which a browser loads the one that fits, is edited as rows, in Add and in Edit Params: on a `<source>`, once **srcset** is chosen (above); on an `<img>`, through **+ srcset: other sizes of this picture** under `src`, whose field closes again with the × at its top right (most images need none, so the form stays short). The field asks first what the pictures are for, one choice for the whole list: **Lighter files on small screens** (each picture's width, `480w`) or **Sharper on high-resolution screens** (a density, `2x`). Each row is a picture, from Media through its 📁 button or an address typed, with its width or its density and a × to remove it; **+ Add a picture** adds one. A picture from Media brings its width as Media holds it, shown read only; a picture whose width Media does not hold, and any typed address, takes the width typed. A density is a slider from 1x to 4x by 0.5. The rows sort themselves by their width or density once one is set. With widths, **Shown across:** sets `sizes`: the whole width of the screen (`100vw`, the default), half of it (`50vw`), a third (`33vw`), or **Other…** with any value typed. On a `<source>`, **Format (type):** is filled from the pictures' format (Media's, else the file's extension) while they share one, and asked when they differ or one is unknown; a format chosen is kept. Under the rows, **Written:** shows the `srcset` the rows make, read only, and **Edit as text** turns the field into that text; **Edit as rows** turns it back when the rows can hold it. A row's problem is said in the row and stops the save, its words in a toast: two pictures with the same width or density, a width missing, an address holding a space or starting or ending with a comma. A value the rows cannot hold opens as text, a line under it saying why: widths and densities mixed, two pictures with one descriptor, a picture a browser would skip (a descriptor that is neither a width nor a density), a height, or a density the slider cannot set (`1.25x`). Saved unchanged, it is kept; changed as text, it is saved as typed, except a mixed list, a duplicate or a picture a browser would skip, which are refused as a row's problem is. Nothing is rewritten that was not changed: Edit Params gives back the `srcset`, `sizes` and `type` the element holds, byte for byte, until the rows or the text change, and only a change writes the rows' line. The field writes `srcset`, and `sizes` and `type` where it shows them, through `addNode` and `editNode` as any parameter is. An element's `sizes` beside densities, and a `type` on a `<source>` with no `srcset`, stay rows of their own under **Advanced**, and the field takes such a row in when it comes to show that control. A preload link's `imagesrcset` is an ordinary parameter.

**The tag preview.** Picking a tag in the **HTML Tag** tab shows a small example of it under the picker, and its **`</>`** button switches to the example's HTML as the page holds it once parsed: a boolean attribute reads `open=""`, a table row sits in the `<tbody>` the browser adds, an `<option>` is closed. A tag that renders nothing visible (`script`, `meta`, `template`…) reads "No visual preview". The examples come with the page, one `<template>` per tag written by `_tag-selector.php` from `_tag-examples.php`, so picking a tag copies its example and parses nothing.

**The Selectors tab and `@media`.** The **Selectors** tab of the CSS mode lists every rule of the stylesheet: tags, classes, ids and attributes outside any `@media` block, and under **Media Queries** each block with the rules it holds; after them, the tags, classes and ids the page shown uses that have no rule yet, and never `:root` (the Theme tab's). A rule written for one of those is added before the stylesheet's first `@media` block (and the comment directly above it), so it never overrides a width block: on a phone or a tablet the block's rule for the same element still wins; a rule that exists is edited where it is. A chip with a rule is that rule: a chip under `@media (max-width: 768px)` is the rule inside that block, not the rule of the same selector outside it. Selecting it marks that chip, the box under the list shows `@media (max-width: 768px)` beside the selector, and **Edit Styles** (its pencil), **Copy From…** and **Animate** read and write the rule inside its block — the style editor's and the State & Animation Editor's headers show the query too, and the style editor's live preview applies only where the rule does. **Copy From…** offers every other rule, a rule inside a block with its query; from a rule inside a block, the rule of the same selector outside it is one of them. The Motion tab's **Apply to selector…** and **+ Add transition** list the rules the same way and write the one picked, inside its block (§8.11). A selector holding `+` (`h1 + p`) is read as written. The editor's own script in the preview is never listed as an id. A class or an id whose name holds a character a selector reads otherwise (`md:flex`, `w-1/2`, `404`) is listed as a stylesheet writes it, `.md\:flex`, and a search finds it either way. The pickers of **Interactions** offer it by its name and save that same selector (§9.9.4). A rule opened with **Edit Styles** is shown with this tab alone: under another tab, or **Source**, it stays open with what is not saved, the page still previewing it, and comes back with **Selectors**.

**A slider's number.** A property the editor sets with a slider (`opacity`, from 0 to 1) has a number field beside it, and the two move together: a number typed within the slider's bounds moves it at once; on leaving the field, a number outside them becomes the nearest bound, and anything that is not a number goes back to the last value. In a narrow sidebar the slider gives way and the number field keeps its width. The slider shows in the style editor's new property row (Selectors → **Edit Styles** → **Add Property**) and in the State & Animation Editor's add rows; a property the style editor already holds is a text field.

**Add-Element conveniences.** The advanced Add form's five tabs are HTML Tag, Component, Snippet, Complex and Text; it opens on the tab last used in this browser (`addLastTab`, §6), HTML Tag the first time; the Text tab starts on **Inside**, the others on **After**. A position you pick is kept from tab to tab, until the form opens again or another element is selected; a tab that does not offer it shows one it does, and yours is back on the next. At the root there is **Inside** alone. The HTML Tag flow carries an optional **ID** field beside CSS Class — validated against CSS-safe id rules (starts with a letter or underscore; then letters, digits, hyphens, underscores; no spaces), flagged red on blur and hard-blocked at add time. A **Save & add another** button (beside Add) keeps the form open for repeated adds — available for HTML Tag, Component, and Complex (not Text or Snippet). For **Tag** it clears the id + params but keeps the tag + class; for **Component** and **Complex** it leaves the previous values in place so the next instance starts pre-filled. In all three the target selection is preserved, so repeated adds land at the same anchor.

### 8.2 Context selectors

The toolbar carries an **Edit** list (the menu and the footer, every route in `routes.php` then the `404` page when it has a structure, and the project's components) and a **Language** dropdown (any active language). Switching either reloads the iframe. The editor keeps the selected target in its address and restores it on reload. If the target is missing, the address follows the default selection. Changing the target adds no Back step. In Text mode the language dropdown decides which translation file is being edited. Beside **Reload**, a button hides the toolbar's lists, the tools, the element info (with the band of an assistant at work, below) and the options panel, leaving the page alone under the header, and brings them back as they were; the tool in use and what is selected stay as they are, and a page opened anew has them back.

While the site offers dark mode (the CSS mode's Theme tab, *Theme Mode Settings*), the toolbar's **Theme** switch shows **Light** and **Dark**: the mode the preview shows, and the scope the Theme tab edits (`:root`, or the `[data-theme="dark"]` block), one switch with that tab's own Light and Dark buttons. It starts on the site's default mode; for **System**, on the mode this computer's setting gives, which the page in the preview resolves: neither button is lit until the first page has loaded. Every load of the preview (a page or a language picked, **Reload**, a save that reloads it) shows the mode chosen, and a Theme colour edited and not saved yet stays shown in it until it is saved or reset. Saving the Theme Mode Settings moves the switch to the default saved.

While a page is the edit target, the toolbar's **Title** field holds that page's title in the language shown — on a one-language site, the title the page reads from `default.json`. **Enter**, or leaving the field, saves it through `editTitle`; **Escape**, or an emptied field, puts the saved title back; a refusal says why in a toast. Its placeholder is the title the preview shows: for a page with no title of its own, the last part of its address, readable — *Get started* for `get-started` (see [ARCHITECTURE.md](ARCHITECTURE.md) §6.3, *How captured params flow*). The field hides for the menu, the footer and a component. It reads the title again, and the Description field below reads the description again, after each part of a Workflows run (§8.12) that leaves this page the edit target.

Beside it, the **Description** field holds the page's description in the language shown: the translation key `page.descriptions.<route>`, what a shared link's card and a search engine show under the title. It behaves as the title does — **Enter**, or leaving the field, saves it, through `setSocialPreview`; **Escape** puts the saved description back — except that an emptied description is saved empty, which removes it. It holds at most the length `setSocialPreview` writes. A mark after it, ⚠ and a number, counts the platforms that would cut the text as it stands, judged as it is typed by the figures of `getSocialPreview`'s platform table (characters, or bytes where the platform counts bytes, as Discord does); what it judges is the description's words as the page's tags carry them, its formatting markers removed (a marker kept by its backslash, or one that does not work, counts as the text it shows); its bubble names each platform and its length. The button at the field's end (⤢, *Edit the whole description*) opens the whole description in a dialog titled *Description of home*, with the language on a multilingual site (*(EN)*): a text area, the number of characters of the most the field holds, and the platforms that would cut it in one sentence, as it is typed. **Save** or **Enter** puts the text in the field and saves it as the field does (a line break becomes a space, as the field holds one line); **×**, **Cancel**, **Escape** and a click beside the dialog leave the field as it was. While the dialog is open no key reaches the editor behind it. It hides for the menu, the footer, a component and a special page (the `404` page), which carries no link-preview tag. The cards themselves are on the Social previews page (§9.19).

**The Edit list follows what changes under it.** A wizard that makes routes (the OAuth button) and a workflow run change the project without leaving the page, so the list is read again: after the wizard's setup, whether it finished or stopped half way, before its element is added; and after each phase of a run that changed something, before the preview reloads. `getRoutes` answers the Pages group, `listComponents` the Components group, and both are rebuilt whole. A new route or component is on the list at once, a deleted one is gone, and the target stays selected. A read that fails changes nothing and says nothing: its group stays as it was.

**A target that no longer exists is left.** The list, the editor and the preview move together to the first page, or to the menu on a project with no page left, and a toast names both. A title being typed for it is dropped. Open forms close as on any other move through the list, except that Workflows stays open, so a run's review and answer stay on screen. An element a wizard was about to add is not added. A phase names the page it writes to, so the move changes nothing of where the next phase writes. A route changed in another browser tab reaches the list at the next reload of the panel.

#### While an assistant works on the site

An assistant that a person connected on Agent access (§9.24) may change the site while somebody has it open here. A band then says so, to everybody who may open the project in the editor, whether or not they may read its History: *Your agent Claude, the opening hours is working on this site.*, or *Claude, the opening hours, of Marie, is working on this site.* for somebody else's. With several at work it names two of them, then how many more; the names are read whole, each with its person, when the pointer rests on them. An agent whose person has no account any more is *of a former member*, as in the History.

- **It begins with the agent's first change of this project, and ends two minutes after its last one**, or as soon as the agent says that it has done (its own `disconnect`). What an agent reads, what it is refused, and what it does in another project begin nothing. Nor do a person's own changes.
- **An older page.** Where the page shown was loaded before the last change, the band adds *This page may have changed.* and a button, **Load it again**, which does what **Reload** does. It is offered once for a change: after it, or after any other load of the page, nothing until the next one. It stays when the assistant has done, as *An assistant may have changed this page.*, since the page is still the older one.
- **It holds nothing back.** No tool is closed, the page is not veiled and nothing in it changes by itself. A press that comes within a second of the button's appearing does nothing: it was meant for what stood there before.
- **Where it stands.** At the end of the element info row, which is always there: nothing moves when the band comes or goes, and only the agents' names are shortened when room is short. On a phone that row is too narrow, and the band stands at the bottom of the screen, over the page, whose end is still reached by scrolling.

The editor asks the panel's endpoint for it (`GET /admin/api/p/<projectId>/agents-working`, ARCHITECTURE.md §3) every fifteen seconds while its tab is shown, at once when the tab comes back, and no more once ten minutes have passed with nothing done in the panel's page (a key, a press, the pointer moved over it) and no command sent from it and answered, a text saved in the page for one, so that an editor left open does not keep a session alive; the next thing done asks at once. Reading and scrolling inside the page alone do not count: the panel does not see them, and does not take the page's word for it, or a page of the site could keep its editor's session alive. An answer that does not come changes nothing and says nothing. Where the installation's user interface knows no agents, there is no band and nothing is asked.

### 8.3 Device preview

Three devices: Desktop, Tablet and Mobile. Desktop is the iframe's full available width rather than a fixed pixel size, so it follows the window. Tablet and Mobile show the page in a frame of the size it is given, in CSS pixels, 768 x 1024 and 375 x 667 the first time, and the frame keeps that size: smaller than the room around it, it is centred across it and starts at its top; larger, the room scrolls both ways, and the frame's top-left stays in reach. A slim bar at the top of the room, in view as the room scrolls, sets the size, as do handles on the frame's right edge, bottom edge and corner, which a mouse or a finger drags. The bar holds a list of common sizes of the device chosen, each set in the orientation it is listed in (Mobile: 360 x 800, 375 x 667, 390 x 844, 430 x 932; Tablet: 768 x 1024, 810 x 1080, 820 x 1180, 1024 x 1366), a width box and a height box, applied on Enter or on leaving the box, and a button that swaps the two. The list shows the entry that matches the frame either way round, and the frame's own size first when none does. A size is held to 200 x 200 at least and 3840 x 10000 at most: a value past a limit becomes that limit, the box showing what was applied, and anything not a number puts the size back. Each device keeps its own last size. The device chosen and both sizes are remembered by the browser, for every project (`previewFrame`, §6). The project's media queries apply automatically, and the tools work in a frame as they do on Desktop. The switch sits at the right end of the tools' row. A tablet has no Tablet button and shows the page at its own width unless Mobile is chosen, which it shows in its frame, with the bar and the handles; a phone has no switch, bar or handle and shows the page at its own width. A device chosen on a wider window comes back when the window is widened.

### 8.4 Shared regions

Menu and footer are global — editing them in any page's preview applies site-wide. The editor surfaces them inline so the operator always sees the page as visitors will.

### 8.5 How it works (technical)

```
┌───────────────┐   postMessage   ┌────────────────┐
│  Admin sidebar│ ◄─────────────► │ Preview iframe │
│  (UI modules) │                 │ (?_editor=1)   │
└──────┬────────┘                 └────────┬───────┘
       │ Management API calls               │ data-qs-* attrs added by
       ▼                                    ▼ JsonToHtmlRenderer in editor mode
┌───────────────┐                 ┌────────────────┐
│ /management/* │                 │ Server-rendered│
│ (commands)    │                 │ HTML           │
└───────────────┘                 └────────────────┘
```

1. Iframe loads with `?_editor=1` → renderer adds `data-qs-node` / `data-qs-struct`, and the page loads the editor's part.
2. Click → the page's script sends the node path via `postMessage`.
3. The element info row shows the selected node, and the panel the tool's actions for it.
4. Edit → API call to `editStructure` / `editNode` / `setStyleRule` / `setTranslationKeys` / etc.
5. The preview updates in place where it can (a text, an add, a delete, a duplicate, a changed element, a stylesheet reloaded alone) and reloads otherwise.

An add, a delete or a duplicate updates the page in place: the engine renders the new node, and the
editor renumbers the nodes after it **within the same structure only** — the page, the menu and the
footer each number their nodes from 0, so a change to one never moves the ids of another. When the
page cannot show a change in place, or does not say it could, the editor reloads it.

**The page and the panel exchange messages, and nothing else.** The panel never reads or writes inside the page.
In the editor's version of a page, and in no other, the server ends the `<head>` with three tags: the overlay's
stylesheet, the grammar of a text's formatting markers and the editor's script. They answer under the project's own
address, `scripts/qs-editor.css`, `scripts/qs-editor-markers.js` and `scripts/qs-editor.js`, from the panel's own
files, and a project's file of one of those names never answers for it. On the panel's side `EditorBridge`
(`core/editor-bridge.js`) holds the frame:

| | |
|---|---|
| **One shape** | `{ qs: 'editor', v: 1, epoch, type, id?, re?, data }`, both ways. A question carries an `id`, its answer the same number as `re`. |
| **A page starts** | It says `ready` once it has loaded, with what it is made of (its title, its tags, classes and ids, whether it holds a menu, a footer, a consent layer). The panel answers `hello`: the tool in use, the mode to show, the previews not saved yet. The loading veil lifts once the page has taken them, so an unsaved rule, a theme variable or the Source view's text survives a reload and a change of page. |
| **Each side checks the other** | The panel takes a message from its frame's own window, at the site's origin, in the current page's `epoch`, of a type it lists. The page takes one from its own parent, at the panel's origin. A page opened in a tab of its own has no parent, and the script does nothing. |
| **Silence** | Three seconds after a load with no `ready`, the frame shows something that is no page of the editor (an error, another address): the panel says so. |

**What the panel believes.** The editor's script shares the page with the site's own scripts, so a message proves
that the page said it, and nothing more. Every field has a shape the bridge lists (a structure the Edit list knows, a
node's digits and dots, a tag of the engine's list, a yes or no), and a message with one that has not is dropped whole;
any other text is shown as text and used for nothing else. A selection is kept only in what the frame shows: the page or
the component the editor sent it to, and with a page its menu, its footer and its consent layer (the menu and the footer
are edited in the home page, so with either of them edited that page is the one shown). And only in a tool that selects.
On a message's word alone nothing is saved, with two exceptions, the two gestures made in the page itself: a **text
edited in place**, while the Text tool is on; and an **element moved**, while Move is on. A text takes the place of a
text and of nothing else, by the server's word: its key is one of the site's words, or the node it names is a raw text
already, which the panel reads before it saves. Thirty in a minute at most: past that the panel stops, says so and
loads the page again.

What stays possible, therefore: while the Text tool is on, a script in the page could change the words that page shows,
as the person editing can; while Move is on, the order of its elements. With any other tool on, nothing is written on
the page's word. No project can put a script of its own in a page (ARCHITECTURE §8); this is the wall behind that rule.

The frame carries `sandbox="allow-scripts allow-same-origin allow-forms"`: a page shown in the editor cannot send the
whole tab to another address, nor open a window.

**Where each project has a host of its own** ([ARCHITECTURE.md](ARCHITECTURE.md) §7, *Previews on hosts of their own*),
the browser reads the project's pages by a pass, and the frame is sent nowhere before the browser holds one.
`PreviewPass` (`core/preview-pass.js`) takes it. It asks the panel for a ticket
(`POST /admin/api/p/<projectId>/preview-ticket`), which serves once, within a minute. It then takes the ticket to the
project's host itself, as the body of one request, and the answer gives the browser the pass, a cookie sent with
everything the frame asks there. No address ever holds the ticket, and no script of the project's pages sees it. The
frame that shows a component alone waits for the same pass.

**The pass is renewed at half its time, for somebody who is there:** when they have done something in the panel since the
last one was asked for (a key, a press, the pointer over it, its tab shown again), else at the next thing they do. A
renewal uses their session, so by a timer alone an editor left open would never let that session end. What they do is
what the panel's own page sees; nothing the page in the frame says or does counts.

**When no page can be shown, the panel says why in the frame's place** (`preview/frame-notice.php`):

| What happened | What it says, and offers |
|---|---|
| Nothing answers at the project's address, or something that is not this installation | The address, what whoever runs the server can check (the name, the web server, the certificate), and an address to open in a new tab, which shows what is wrong, or nothing at all when all is well. **Try again** |
| The browser holds back the pass in the frame | To open the page in a tab, use another browser, or allow cookies for that address. **Try again**, **Open in a tab** |
| The project's id can be no host's name | How such an id is written, and that a clone gets one that can |
| The project is not the person's any more | That they were taken out of it, or that it was deleted |
| The server gave no pass | The server's own sentence (that its folder `<secure>/tmp/` is closed to QuickSite, for one: ARCHITECTURE.md §8), or that it did not recognize them. **Try again** |

A session that has ended leads to the sign-in page. A page that left for another address is said as on one address
(*Silence*, above), once the project's host has answered that it is there.

A page asked for with no pass gets the `404` of the project's host, which says so to the panel by one word, `nopass`: the
panel asks for another pass once and loads the page again; said again, the notice is the second one above. Any page can say
that word, so it brings another pass once in half a minute at most, and only when the person has done something in the
panel since the last one.

**A consent choice and a visitor's sign-in are tried in a tab** (**Back to site**), not in the frame. Where the previews
are on another domain than the panel's, a browser gives the frame none of the site's own cookies, and a `localStorage` of
its own, which is not the one a tab of the same site has. The **Cookie banner** and **Cookie popup** toggles (§9.10) work
in the frame everywhere, as they only show the two layers.

A duplicate's copy keeps its words in every language: each new key takes the original's word in
each language that holds one (`duplicateNode`). A key the editor makes for a new text (a component
placed, an element given its first text) starts with an empty word in the site's default language.
These words are written as every other word is, through the shared translation writer: a word in
the way (a word where a group of words must go, or the reverse) refuses the change with the
server's words, and nothing is written.

**A page with no nodes still has something to click.** Selection is anchored to
elements carrying `data-qs-node`, so a page whose last element was deleted would
otherwise render as a blank iframe with nothing selectable — and the add form
only opens with a selection, leaving no way back in. In editor mode the renderer
emits a dashed placeholder standing for the structure root; selecting it and
adding an element inserts the first node. The placeholder is editor-only: the
published page renders nothing.

**A new structure starts empty.** A new project's home page, menu and footer, a
page `addRoute` creates and a parent page it creates on the way, and a component
made with the **+** beside the Edit list, all start with no
nodes, so each shows its own placeholder ("The menu is empty…", "This page is
empty…") and an author can tell what nobody has built yet from what they emptied.
An emptied structure stays empty: nothing is put back. A component keeps one root,
so its first element stands inside a plain `<div>`, which goes with its last one;
where a page places an empty component, the editor marks the place with the
component's name, to be selected, moved or deleted, and the site shows nothing. The one exception is a new
project's **404 page**, which a visitor can reach before anything else is built:
it starts with a heading, a sentence and a link back to the home page, three
ordinary nodes whose texts (`404.title`, `404.message`, `404.backHome`) are written
in the project's language (the engine's starting words for it, English where it
has none) into the word files the project starts with, for the author to rewrite.

**Which tags the editor offers, and which params it asks for, come from the
server.** `TagRegistry` is the single source of truth, and
`preview-config.php` emits `TagRegistry::editorPayload()` as
`PreviewConfig.tagInfo`; the editor keeps no list of its own but one: the
`<img>`, which it offers an optional `srcset` field (§8.1, *A srcset's field*;
the other element HTML gives a `srcset`, a `<source>`, asks for one among its
one-of params). Adding a mandatory param or a per-tag default is
therefore one edit, in `secure/src/classes/TagRegistry.php`; a new tag also takes its
entry in the picker's groups (`getUICategories()`, same file), its description among
the panel's words and, to show a preview, its example in `_tag-examples.php`.

**Translated attributes are picked, not typed.** Where an attribute on a tag
holds a translation key — `alt` on `img` and `area`, `title` on `iframe` — the
add and Edit-Params forms show the searchable translation-key picker (the same
one the Complex Element wizards use, which can create a key inline) instead of a
plain text box. It is optional: leaving it empty writes no attribute at all,
and nothing is generated on the author's behalf. Picking a media file through the
browse button pre-fills `alt` from that file's own metadata when it has some
and the field is still empty. Media holds a picture's `alt` as a translation key
whose text it writes per language (§9.15), so the key is what arrives.

### 8.6 Commands the editor calls

| Group | Commands |
|---|---|
| Routes / structure | `getRoutes`, `getSiteMap`, `getStructure`, `getRepeatEntry`, `editStructure`, `addNode`, `editNode`, `deleteNode`, `duplicateNode`, `moveNode`, `addComplexElement`, `addRoute`, `setRouteLayout`, `setRouteResolver` |
| Components | `listComponents`, `addComponentToNode`, `findComponentUsages` |
| Snippets | `listSnippets`, `getSnippet`, `createSnippet`, `deleteSnippet`, `insertSnippet`, `injectSnippetCss` |
| Translations | `getTranslation`, `getTranslations`, `getLangList`, `getTranslationKeys`, `validateTranslations`, `getUnusedTranslationKeys`, `setTranslationKeys`, `deleteTranslationKeys`, `importStructureTranslations`, `editTitle`, `getSocialPreview`, `setSocialPreview` (the Description field) |
| Styles | `getStyles`, `editStyles`, `listStyleRules`, `getStyleRule`, `setStyleRule` |
| Theme | `getRootVariables`, `setRootVariables`, `setThemeMode` |
| Animations | `listKeyframes`, `getKeyframes`, `setKeyframes`, `deleteKeyframes`, `getAnimatedSelectors` |
| Interactions / events | `listJsFunctions`, `listDataBindings`, `listInteractions`, `addInteraction`, `editInteraction`, `deleteInteraction`, `getPageEvents`, `addPageEvent`, `editPageEvent`, `deletePageEvent` |
| State + integrations | `getStateStores`, `setStateStores`, `listApiEndpoints`, `editApi`, `listOAuthProviders`, `listStorageItems`, `addStorageItem` |
| Media / misc | `listMedia`, `uploadMedia` (the Media picker's upload, in the simple Add), `getIframeSandbox` (the embed warning), `backupProject` |

A workflow's run (§8.12) also sends whatever commands its steps name.

For the full per-command reference see [COMMAND_API.md](COMMAND_API.md).

### 8.7 Complex element wizard

The fourth tab of **Add Element** (alongside HTML Tag, Component,
Snippet). Builds multi-node subtrees that would be tedious to assemble
node-by-node — form scaffolds with the validate+fetch chain pre-wired,
selects with all their options, lists, field rows with the
`[data-error-for=...]` span already in place.

**Where it lives in the UI**

`secure/admin/templates/pages/preview/contextual-add.php` adds the
"Complex" tab. When selected, the wizard area shows:
1. A **kind picker** listing every registered wizard: the panel's own
   dropdown (`QSSearchableSelect`, §9.9.2), with a search field. Under
   each kind its description shows as a line (two lines at most), and
   whole in the bubble on hover — a browser's native list is drawn outside
   the page, where neither could reach.
2. The **kind-specific form** rendered by that wizard's
   `renderWizard(container)`.
3. The form's **Add Element** button (and **Save & add another** beside it) calls the controller's
   `validate()`, then its optional `preSubmit()` (a wizard's own setup calls: the OAuth button makes its routes there; an answer of `false` ends the save without a word, the form as it was filled: the author said no to its question), then `getConfig()`, then `POST /management/p/<projectId>/addComplexElement`.

**Architecture — builder + wizard pairs**

| Side | File pattern | Job |
|---|---|---|
| Server | `secure/src/classes/complexElements/<Kind>.php` (class extends `ComplexElementBuilder`) | Pure: config in → node spec out. No I/O. Validates the config, throws `ComplexElementBuilderException` on bad input. |
| Client | `public/admin/assets/js/pages/preview/contextual-complex/complex-<kind>.js` | Renders the wizard form, returns `{ getConfig, validate, destroy }`, registers itself under `window.QSComplexWizard.registry[<kind>]`. |

After save, the emitted subtree is **indistinguishable** from a
hand-built one — same JSON shape, same renderer. The wizard is
build-time only; nothing at render time knows the element came from
here. You can re-edit any of its nodes with the normal visual-editor
tools.

**Builder contract** (`ComplexElementBuilder` abstract base)

```php
abstract public function kind(): string;              // 'list', 'select', etc.
abstract public function build(array $config): array; // → single root node spec
public function startingTexts(array $config): array;  // → starting texts of the keys it names (optional)
```

Helpers exposed to subclasses: `stripWizardKeys`, `requireField`,
`validateHtmlId`. The dispatcher (`addComplexElement` command)
auto-discovers builders by globbing `complexElements/*.php` — drop a
new file, no registration.

**Starting texts.** A translation key an element names that has no text
yet would show the missing-translation marker. `startingTexts()` answers
a text for it, and `addComplexElement` writes that text into every
translation file the project's pages read — each listed language's file
that exists and `default.json` on a multilingual project, `default.json`
alone on a monolingual one — **only where the key has none** (absent or
empty): a text is never replaced, no language file is created, and the
texts are checked against the size limits together with the structure, so
a refused insert writes nothing. A starting text is either a **word**,
read by key from `<secure>/src/translations/<lang>.json` — one file per
language, English and French shipped; a language without a file takes its
base language's (`pt` for `pt-br`), else English; its `{{name}}` markers
filled — or a **text** the same in every language. No word is written in
code: a new language is a new file. Today the **Sign in with OAuth**
button's label gets the word `complexElements.oauthButton.label`
(*Sign in with GitHub*, *Se connecter avec GitHub*), each **Form
Scaffold** field's label gets the field's name (`first_name` → *First
name*), and a **Breadcrumb**'s name, `breadcrumb.label`, gets the word
`visitor.aria.breadcrumb` (*Breadcrumb*, *Fil d'Ariane*). Edit any of
them like any translation; the answer's `startingTexts` lists what was
written.

**Wizard contract** (JS)

```js
window.QSComplexWizard.registry['<kind>'] = {
    label: QSComplexWizard.t('<kind>.label'),               // its name in the kind picker
    description: QSComplexWizard.t('<kind>.description'),   // its line there, plain text (`<nav>`, not `&lt;nav&gt;`)
    renderWizard: function (container) {
        // Populate `container`. Return:
        return {
            getConfig: function () { /* → JSON-serialisable config */ },
            validate:  function () { /* → null on OK, error string on failure */ },
            destroy:   function () { /* clean up listeners + DOM */ }
        };
    }
};
```

Same auto-discovery pattern client-side — `preview-config.php` globs
`complex-*.js` so dropping a new wizard file is enough.

**Shared primitives** for wizard authors:

| Primitive | What it does |
|---|---|
| `QSComplexWizard.createRowEditor` | Variable-cardinality row list with reorder/add/delete + keyboard nav. Used by every wizard that has a "list of N things" section (Select options, FormScaffold fields, List items). |
| `QSComplexWizard.createTextKeyPicker` | Translation-key picker — searchable list of existing keys + inline "Create" form for new ones. Matches the component-variables panel UX. |
| `QSComplexWizard.createStorageKeyPicker` | Storage-key picker — the declared keys, a form that declares a new one, the `qsp_<projectId>_` chip. Takes `getScope` and `setScope` from the field beside it; `setValue()` shows a key without reporting a change. The parameter editor's storage attributes, the Interactions tool's `storageKey` argument, a state store's start value and the API page's token sources all use it (§9.10). |
| `QSComplexWizard.t` / `codeText` / `requiredMark` | The wizards' words (`wizard-text.js`, loaded first). `t(key, params)` is `QSPanelWords.t('complexWizard.' + key, params)` (§7), over the `complexWizard` section the editor hands; a key no file holds shows as its path (`complexWizard.<key>`). `codeText(text, codes)` turns a sentence's `{name}` markers into `<code>` elements, so a hint can name an attribute without markup in its translation. `requiredMark()` is the asterisk of a required field's label. |

**Built-in kinds**

| Kind | Emits | Notes |
|---|---|---|
| `field-row` | `<div class="field"><label/><input/><span data-error-for/></div>` | Single form field, ready for `QS.validate` per-field error wiring. Building block for Form Scaffold. |
| `form-scaffold` | `<form>` + N field rows + submit button, with `onsubmit` chain pre-wired (validate + fetch) | Sends the form to an endpoint of the API registry, or to a URL. **A password field is never sent by `GET`:** the wizard refuses one in a form whose HTML method is `GET`, or sent by a URL submit or an API endpoint whose method is `GET` (or `HEAD`), and `addComplexElement` refuses the same when it builds the form, and a password field added to a form whose own `method` is `GET` (the Field Row tool shows its sentence). A URL submit's method is one of the list's five. Reuses `FieldRow` internally for each field. Each field's label key gets the field's name as its starting text where it has none (*Starting texts* above); the submit button's key is yours to pick and gets none. **Auto-seed from request schema**: when the picked API endpoint declares a `requestSchema.properties`, a `⤓ Pre-fill from request schema` button appears in the API group — click to populate every field row with `{name, type, required, labelKey}` inferred from the schema. Type inference: standard JSON Schema (`boolean` → checkbox; `number` / `integer` → number); QuickSite-permissive aliasing — any HTML5 input name typed directly into `type` (`password` / `email` / `tel` / `url` / `date` / `color` / …) maps to that input type; `format` on a `string` (email / tel / url / date / time / date-time / color / **password**) → matching HTML5 type; `writeOnly: true` → password; a property name containing *password*, in any letter case → password (last-resort); else `text`. **Reset behaviour**: with fields already populated, the button label flips to `⤴ Reset to schema fields (clears N)` and asks in the panel's own confirmation dialog (**Replace** / **Cancel**) before replacing them — useful after picking the wrong endpoint or to recover from typos. |
| `select` | `<div class="field"><label/><select/><span data-error-for/></div>` with N `<option>` children | Same outer shape as field-row so a select sits alongside text inputs in a form-scaffold and picks up the same QS.validate hook. Optional placeholder option + required + multiple. |
| `list` | `<ul>` or `<ol>` with N `<li><textKey/></li>` children | Simple flat list. `<ol>` supports `start` and `reversed`. |
| `radio-group` | `<fieldset class="field">` + `<legend>` + N (`<label><input type="radio">`) + `<span data-error-for>` | All radios share one `name`. Layout `inline` / `stacked` (adds `field--inline` class). Optional default-selected value (a `<select>` rebuilt from the live option values). |
| `checkbox-group` | Same as radio-group with `type="checkbox"` | Optional `arraySubmit` toggle emits `name="<name>[]"` for PHP-style array submission (error span still uses the bare name). Multi-select default values. |
| `table` | `<table>` + optional `<caption>` + optional `<thead>` + `<tbody>` of M rows × N columns of `<td>` | Spreadsheet paste (TSV/CSV) with hybrid mode radio — **RAW** (`__RAW__`-prefixed literals, same in every language) or **Translatable** (auto-generated keys `table.<id>.head.<col>` + `table.<id>.body.<r>.<c>` written via `setTranslationKeys` for a user-picked language). Empty pasted cells skipped (no orphan keys). The texts are saved as soon as the grid is applied, and stay if the table is then cancelled: the form says so. When `id` is set the `<table>` is stamped with `data-qs-complex="table"` + `data-qs-complex-id="<id>"` so the **Translate from CSV** workflow (see below) can find it. |
| `definition-list` | `<dl>` with N (`<dt>`, `<dd>`) pairs | One translation key per term and per description. Each term has one description (a single `<dt>` per `<dd>`). |
| `accordion` | `<div class="accordion">` with N native `<details>` / `<summary>` disclosure items | No JS or ARIA wiring — browser handles toggling. Per-item `openByDefault` adds the `open` attribute. |
| `nav-menu` | `<nav>` / `<ul>` with N `<li><a href="…">` items | Per-item **external** toggle adds `target="_blank" rel="noopener"`. Each `href` input attaches the shared routes datalist for autocomplete (external URLs still work). |
| `breadcrumb` | `<nav aria-label="…">` / `<ol class="breadcrumb">` with N `<li>` | Last item auto-renders as plain text with `aria-current="page"` (no link); its href input is auto-greyed-out in the wizard. Same routes datalist as nav-menu for intermediate hrefs. The `<nav>`'s name, which a screen reader reads, is the key `breadcrumb.label`, given its starting text in each language (*Breadcrumb*, *Fil d'Ariane*; *Starting texts* above). |
| `tab-set` | `<div class="tabset" id="<setId>">` + `<div role="tablist">` + N `<button role="tab">` + N `<div role="tabpanel">` | ARIA roles and relations (`role`, `aria-controls`, `aria-labelledby`, `aria-selected` on the first tab). A click moves the `tab--active` class and shows the panel; `aria-selected` and `tabindex` stay as built, and the arrow keys do not move between tabs. Click-to-switch wired via existing QS verbs (`removeClass` / `addClass` / `hide` / `show` chain in each tab's `onclick`), with no runtime of its own. User-provided `setId` scopes the per-tab click chain so multiple tab sets coexist on one page. Each panel content is a single `<p>` with a `textKey` — edit further via the regular editor after save. |
| `paged-navigator` | `<nav class="paged-nav" data-state-pagenav="<storeId>" …>` (empty at build time; runtime populates buttons) | Numbered-page navigator bound to a state store. Reads the store's `totalPages` field to size itself, marks the current `page` with `aria-current="page"`. Smart-ellipsis windowing (`1 … 4 5 [6] 7 8 … 100`). Optional ‹ Prev / Next › chevrons. Hides itself when `totalPages` is missing or ≤ 1. Click delegation: one listener attached to the `<nav>` (via WeakSet guard) survives re-renders — calls `setState(storeId, pageField, N)` then `fetchState(storeId)`. Pair with an offset-pagination store (see §9.6). |
| `oauth-button` | `<a class="qs-oauth-button qs-oauth-button--<provider>" href="/auth/oauth/<provider>/start">` with an optional icon `<span>` and the label's text | The wizard makes the start and callback routes and their resolvers first (its `preSubmit()`), then adds the button; the label gets its starting text (*Starting texts* above). A route that is set for this provider already keeps its resolver as it is, a callback address of one's own included. **Where one of the two holds another resolver, which would be lost, the wizard asks first** (*Replace this resolver?*) and names each one with its route: **Cancel** leaves the routes, the page and the form as they were. |

**Adding a new kind — 2-file recipe**

1. Drop `secure/src/classes/complexElements/<MyKind>.php` declaring a
   class that extends `ComplexElementBuilder`. Auto-loaded.
2. Drop `public/admin/assets/js/pages/preview/contextual-complex/complex-<my-kind>.js`
   that registers itself under `QSComplexWizard.registry['<my-kind>']`.
   Auto-loaded. Its words go through `QSComplexWizard.t()`, with their keys under
   `complexWizard.<myKind>` in the panel's translation file.
3. Reload the admin page. The kind appears in the picker, the wizard
   renders, save dispatches to your builder.

No `routes.php` edits, no `categories.php` edits — those are wired once at
the `addComplexElement` command level.

**textKey allocation**

When a wizard emits a translatable string (label, placeholder,
button text, list-item label), the wizard's textKey picker either
points at an existing translation key OR creates one with its word, at
once, from its own **Create** button: a word is required, and it is
written in the language being edited only. The picker uses the standard
`setTranslationKeys` command, which enforces the leaf-vs-branch collision rule
(can't have both `form.email.label` AND `form.email.label.placeholder`
in the file — pick a different sibling).

**Atomicity**

The whole subtree reaches the structure file in one locked write, by reusing
`addNode`'s insertion helper. If the builder throws or returns a
malformed node, nothing is written. Half-built subtrees never reach
the structure file.

**Translate from CSV** (a table only)

A table given an id carries the `data-qs-complex="table"` +
`data-qs-complex-id="<id>"` attribute pair on its root and is
**translatable in bulk**: select the rendered
table in Select mode, click **Translate from CSV** in the action
toolbar (the button shows for a table carrying both attributes in a page's own structure), paste a CSV
in another language, pick the target language, click Apply. The table
must be in a page's structure. The
`POST /management/p/<projectId>/importStructureTranslations` command validates that
the pasted grid has the table's header cells and its number of body rows
(a body row that is too short is filled with empty cells, one too long is
cut; a mismatch returns a 422 with a diff — no partial writes), refuses a grid that
gives different words to cells showing the same translation key (a 422 that names
the cells, said in the dialog, nothing written), and writes
each value to the corresponding cell's own key in the picked language.
Cells without a single translation key are skipped. The page JSON is **not modified** — this is a
translation-only workflow. The dialog is the panel's one modal (§5.1): the
focus starts in the paste area, and its ×, **Cancel**, Escape and the
backdrop close it, the focus back on **Translate from CSV**. The words go through the shared translation
writer, as every other word does: on a one-language site they reach
`default.json` too, the file its pages read, so the import shows on the
site; a word in the way refuses the import with the server's words, and
nothing is written.

The Table builder and the Paged navigator stamp the markers; only a table
is read by this workflow. Another kind needs three things: the two
attributes on its root, its kind accepted by `importStructureTranslations`
with its own dimension scan, and the editor's button, which shows for
`table` and measures a `<table>` (`_updateTranslateCsvButton` in `preview.js`).

### 8.8 Text authoring (Add → Text tab, inline edit, RAW + key)

Text in a page lives in `{ "textKey": "…" }` nodes. There are two flavours:
a **translation key** (looked up against the language file at render time, e.g.
`home.greeting`) and a **RAW literal** (`__RAW__`-prefixed, rendered verbatim —
for separators / one-off labels like `" / "`, `"—"`). Both are first-class.

**Tag elements add empty.** A new tag has no text child. To add text to a tag, use **Add → Text** (below); **Text mode** then edits it inline.

**Add → "Text" tab.** A 5th tab in the Add panel (after HTML Tag / Component /
Snippet / Complex), remembered as the others are (`addLastTab`, §6). Pick the type:
- **Translation key** — opens a searchable picker (the same
  `QSComplexWizard.createTextKeyPicker` the variables panel uses): type to
  filter existing keys; if your query doesn't match an existing key, an inline
  "Create '<query>'" form appears with a value input. **Create** writes the key
  (via `setTranslationKeys`) with its value, which is required, in the language
  being edited (nothing is written in the others) and the picker carries the new key.
- **RAW (literal)** — a plain value input. Stored as the node's `textKey` =
  `"__RAW__"+value`, rendered verbatim in every language.

The Add button (bottom Cancel / Add) posts `addNode` with `nodeKind:"text"` plus either `textRaw:true + textValue` (RAW) or the picked `textKey` (key), at the position the picker holds. The positions follow the selection, as the preview reports it. **Inside**, chosen by default, adds the text at the element's end (`position: "inside-end"`), so a sentence goes on in the order it is written. **Before** and **After** show only beside an element the page displays inline — a bold word, a link, an image, as the browser computes it after the project's CSS — where the new text continues the same line. Beside a block (a paragraph, a section) the text goes inside it; where neither fits (a rule, which holds nothing and displays as a block), the form says so and **Add** is disabled. At a structure's root the text goes in first, as every add there does.

**Text mode — inline editing of both flavours.** The Text-mode tool clicks any
text node in the preview and makes it `contenteditable`. On commit:
- For a translation-key node, the text opens as its word is stored, its
  placeholders as written (`{{__lang}}`, a parameter's `{{param:…}}`) rather than
  as the page filled them, and the new value is saved, through the one list of
  the site's words (§9.20), to the current-language translation file. A word
  holding a placeholder is drawn again, filled, once saved.
- For a `__RAW__` literal, the new value is saved via `editStructure`
  by updating the node's `textKey` to `"__RAW__"+value` — *not* a translation
  entry (literals don't have one).

**A formatted sentence.** A translation-key text is edited as the sentence the
page shows, with its formatting, and saved as one word carrying its markers
([ARCHITECTURE.md](ARCHITECTURE.md) §2): bold, italic, underline, strong and
emphasis as their markers, a line break as `<br>`, any other formatting as its
words alone, and a `<b>` typed as text with a backslash before it, so it stays
text. The keys while a text is edited: **Enter** saves, **Escape** puts the text
back as it was, **Shift+Enter** breaks the line, and **Ctrl+B**, **Ctrl+I** and
**Ctrl+U** (Cmd on a Mac) make the selected words bold, italic or underlined; a
paste arrives as plain text. A sentence saved unchanged writes nothing, and one
whose formatting nobody touched is written back exactly as it was stored. Every
other place on the page showing the same key shows the new sentence, with its
formatting, at once. A `__RAW__` literal takes no formatting: the shortcuts do
nothing there, and **Shift+Enter** saves as **Enter** does. A translated text
inside an element that shows no formatting (an option, a textarea) is edited
the same way, as plain words.

In the renderer (`JsonToHtmlRenderer::renderTextNode`), editor mode wraps both
key-based AND `__RAW__` text in the `data-qs-textkey` selection span
(with a `data-qs-raw="true"` marker on literals), so RAW text gets a selection
handle just like translation-key text.

| Concern | Where |
|---|---|
| Add Text tab markup | `secure/admin/templates/pages/preview/contextual-add.php` |
| Add Text dispatch + picker mount | `public/admin/assets/js/pages/preview/preview.js` (`addTextNode`, `ensureAddTextKeyPicker`) |
| TextKey picker primitive | `public/admin/assets/js/pages/preview/contextual-complex/text-key-picker.js` |
| Inline RAW-vs-key save branch | `preview.js` `handleTextEdited` + `saveRawTextEdit` |
| Renderer editor wrapping | `secure/src/classes/JsonToHtmlRenderer.php` `renderTextNode()` |
| Backend insert | `secure/management/command/addNode.php` (`nodeKind:'text'` mode) |

### 8.9 Translation Manager (Translations mode)

A sixth editor mode that **manages translation keys site-wide for the current project** — a dense table view of every key the site references plus every key the chosen language file has, classified into three buckets. Complements Text mode: Text mode edits values inline on the rendered page; Translations mode is the bird's-eye where you find orphans, set bulk values, and audit coverage.

**Where you land it from:** the **Translations** tool → `setMode('translation')` → `#contextual-translation` shows + `PreviewTranslation.enter()` reads the one list of the site's words (`QSSiteWords`, §5.1, the reading and the writes the Translations page shares, §9.20) — at every opening, and again whenever a write of the site's words is announced while the panel is open (a picker's Create, Text mode, **Add Element → Text**, the Translations page in another tab), so a key written elsewhere shows without a reload; a word being edited is kept until its editor closes. The first opening shows the loading state; a later one keeps the rows and the chosen scope on screen until the new data is in.

**One editing language** — the panel opens on the toolbar's **Language** (the one remembered for the project in this browser, `editorLanguage`, §6) and keeps its own picker: a change in either moves both. A language changed while the panel is open reloads the preview in that language and leaves the panel open; the other tools return to Select at a language change, as at a move to another page.

**Status taxonomy** — every key is one of:

| Status | Definition | Lives where |
|---|---|---|
| 🟢 **Used** | The site uses it AND it has a non-empty value in this language | translations + the site |
| 🔴 **Unset** | The site needs it in every language but it is missing from translations OR has `""` value | the site only |
| 🟡 **Unused** | In the translation file but nothing on the site names it (orphan) | translations only |

These three are mutually exclusive — a key never appears in more than one bucket.

**What the site uses** is the engine's one answer, the one the translation commands share ([ARCHITECTURE.md §5](ARCHITECTURE.md)): not only a page's, the menu's, the footer's and a component's texts, but their translated attributes (a picture's `alt`, a `title`, a `placeholder`, …), the consent layer's words, page titles and descriptions, a call argument a page looks up, an API's sentences, the key each picture's description holds in Media, the site's name in link previews and the words the Storage and Privacy pages write. A picture's description is never unused while Media holds it or a page shows the picture. A key that is optional (a page's description, the site's name, the Storage and Privacy words) is used where the language holds it and never unset.

**Coverage math** — `used / (used + unset)`. Unused does NOT distort the denominator; orphaned translations are a clean-up concern, not a "translation done" signal. `0/0 → 100%` (nothing to translate = done).

**Panel layout (top to bottom)**

| Region | What it does |
|---|---|
| Toolbar — Language picker | Switches the language file being managed. Hidden on a one-language site. |
| Toolbar — Scope picker | "Whole site" / Pages optgroup (page routes) / Layout optgroup (menu, footer) / Components optgroup (`component:<name>`). The site's own sources (`site:consent`, `site:media`, `site:api`, `site:link-previews`, `site:storage`, `site:privacy`) are grouped apart, in a **Site** optgroup, each named by its words (Consent layer, Media pictures, API sentences, Link previews, Storage descriptions, Privacy texts). |
| Toolbar — Coverage strip | `Coverage: 78% (142/172)` text. Recomputed per-scope. |
| Filter row — substring | Case-insensitive contains-match on key name. Counts in chips narrow with substring. |
| Filter row — status chips | 🟢 Used / 🔴 Unset / 🟡 Unused, each with a count + visible label. Toggle to filter rows. Counts are scope-aware (and substring-aware) but NOT status-aware (a chip can't depend on its own checked state). |
| Row list | One row per filtered key: status dot · `<code>key.name</code>` · value preview (100-char truncate, full value in `title=`) · its edit (a pencil, or `+` on an unset key) and its bin, always in view. Alphabetical by key name. |
| Bottom action | "Delete the unused keys" button. Enabled when the language shown holds an unused key, whatever the scope and the filters. Asks first, listing the keys (below). |

**Inline edit (row expansion, not modal)** — clicking the pencil icon on a row expands an editor panel directly below: textarea pre-filled with current value, Save + Cancel buttons. Saves through the one list (`QSSiteWords.write()`: `setTranslationKeys`, its answer checked, a refusal's words shown and nothing changed). Keyboard: **Esc** = cancel, **Ctrl/Cmd+Enter** = save. The textarea auto-focuses with cursor at the end of existing text.

For unset rows the Edit icon becomes a `+` (Set value) icon and the panel pre-fills empty — the textarea is the same; the affordance just signals "this is fresh-set, not a re-edit".

After save success the panel reads the list again so the row's status flips naturally (unset → used, etc. — the "stale-sibling sweep"), then calls `PreviewState.reloadPreview()` so the iframe shows the new value live.

**Per-row delete** — the row's bin asks first, in the panel's confirm (§5.1): its title `Delete {key} in {languages}?`, which follows the multi-language checkbox, the word it holds as its message (cut at 200 characters), for a key a page may never have shown, and, when ≥2 languages exist, the multi-language checkbox in its body (default OFF — you're usually editing one language); its red **Delete** runs `deleteTranslationKeys` for each target language, one after another (`QSSiteWords.remove()`); a 404 from any language is treated as success (the key is already absent from that file).

**Bulk remove-unused** — the same question applied at scale, list first: its title `Delete the {n} unused keys?`, its message `These {n} keys and their words will be deleted in {languages}:`, which names each language and follows the multi-language checkbox, and in its body the list of every unused key with its word (cut at 120 characters), which scrolls inside the question, and the multi-language checkbox (default ON — orphaned keys are orphaned everywhere); its red button says `Delete {n} keys`. One `deleteTranslationKeys` call per target language, one after another. It offers only keys nothing on the site names, so it never removes a word a page, the consent layer, Media or a registry still uses.

**Deleting an element keeps a word something else still uses** — the editor's element delete and its text-only delete (`deleteNode`) remove a word the deleted element named only when nothing else on the site uses it: a text shown by another element, a picture's description another page or Media holds, keep their words in every language. The text-only delete's *Keep translation keys* box keeps every word.

Both deletes run with the question open, and the list is read again before it closes. Partial failure (some languages succeed, others fail) is said in the question, which stays open: `Failed for 2/3 languages: FR: <details> | DE: <details>` (one failed language alone reads `Failed to delete: [FR] <details>`). The user can retry without losing the choice made in it.

**Scope-aware counts** — chip counts + coverage % reflect the active scope + substring filter (status excluded). Site-wide totals drive ONLY: the "no translation keys yet" empty state, and the bulk-button enabled gate. So `Used 8` next to the chip when scoped to `home` page is correct ("8 keys on the home page are used"); the bulk button stays enabled iff the language shown holds *any* unused key, not just on the scoped page.

Unused keys naturally drop out for non-`site` scopes — they belong to no source by definition.

**A one-language site** (one language listed: a site is multilingual with two or more) — the runtime ignores per-language files and loads `default.json` exclusively (see [Translator.php:77-80](../secure/src/classes/Translator.php#L77)). The panel detects this from `getLangList`'s `multilingual_enabled` field and:
- Sets `_availableLangs = ['default']` (NOT the configured `LANGUAGES_SUPPORTED`)
- Hides the language picker + its label
- A write is sent in the site's language code, which the shared writer copies into `default.json`; a delete removes the key from both files
- The multi-language checkbox auto-hides (one language, no choice to surface)

This matters because a one-language site still lists its one language (`'en'` or similar) and keeps that language's file beside `default.json` — managing `en.json` alone would be invisible to the rendered site, which loads `default.json`. `getTranslation`, `getTranslationKeys`, `getUnusedTranslationKeys`, `validateTranslations`, `setTranslationKeys` and `deleteTranslationKeys` accept `'default'` as a language code for one-language writes; `analyzeTranslations`, `editTitle` and `importStructureTranslations` take a language of the project only.

**Default.json visibility (multilingual)** — hidden from the language picker. It's a plumbing file (the words of a one-language site), not a user-facing translation target.

**Live reload after writes** — every write path (save, per-row delete, bulk delete) ends with `_reloadPreviewIframe()` → `PreviewState.reloadPreview()`, the same hook every other write flow (style, JS interactions, animations) uses. Authoring feels real-time.

**Links in the preview** — a link clicked, a form sent or a button that submits goes nowhere in the editor, in every tool and from the first moment of the page: the editor's script runs in the page's `<head>`, before anything is drawn. Otherwise a click in the preview could leave the page the Edit list names, a silent drift of what is edited.

**Files**

| Concern | Where |
|---|---|
| Panel template | `secure/admin/templates/pages/preview/contextual-translation.php` |
| Tool button | `secure/admin/templates/pages/preview/tools.php` |
| JS module | `public/admin/assets/js/pages/preview/preview-translation.js` |
| Mode wiring | `public/admin/assets/js/pages/preview/preview.js` (`setMode('translation')`) |
| Its words | the `preview` section (`preview.translation*`) and the Translations page's `translations` section, handed by `preview-config.php` through `__adminWords()` (§7) |
| CSS | `public/admin/assets/admin.css` (`.preview-contextual-translation__*`); its tablet and phone rules in `public/admin/assets/css/responsive.css` |
| Shared list | `public/admin/assets/js/core/site-words.js` (`QSSiteWords`: the reading, the states, the writes, the event) |
| Server: the states' rule | `public/admin/api/index.php` case `'translation-keys-grouped'` (the console reads it; the list makes the same partition from the commands it reads) |
| Server: scan commands | `getTranslationKeys.php`, `getUnusedTranslationKeys.php`, `validateTranslations.php`, on `qs_site_translation_keys()` (`translationHelpers.php`) |
| Server: write commands | `setTranslationKeys.php`, `deleteTranslationKeys.php` |
| Server: shared key validator | `secure/src/functions/translationHelpers.php` (`isValidTranslationKey`) |
| Runtime translator | `secure/src/classes/Translator.php` (mono = `default.json`; multi = `{lang}.json`) |

### 8.10 Source view (CSS mode)

An advanced sub-view of CSS mode that exposes the entire `style.css` as a code-editor surface for designers / developers who need to read or edit the whole file in context, without leaving the visual editor. Hidden for roles without the `editStyles` permission, and left out of the simple view.

**Where you land it from:** the **CSS** tool → top-row **Source** button above the Theme / Selectors / Motion tabs. Activating it hides the three tabs and swaps the iframe canvas for the editor; deactivating restores both.

**What it shows.** Source reads `style.css` (`getStyles`) every time it is opened, so it catches every writer — the Theme, Selectors and Motion tabs, the console, a workflow, another window, another member.

| When Source opens and… | It shows |
|---|---|
| there are no unsaved edits | the file as it is now |
| there are unsaved edits, and the file is still the version they were made on | the edits, as they were left |
| there are unsaved edits, and the file has changed since | the edits, **and the conflict notice** |

The **conflict notice** sits between the toolbar and the editor, in the draft banner's look: *style.css was changed elsewhere*, with two choices. **Reload** discards the edits and loads the file as it is now. **Overwrite** saves the edits over the current file, undoing the other change. While it stands, Save is disabled and the status reads *Changed elsewhere*.

**How a save checks first.** Save reads the file again before it writes, and writes (`editStyles`, the whole file) only when it is still the version the edits were made on. If it is not, nothing is written: the conflict notice appears and a toast says the save did not happen. Overwrite writes over the version the notice was raised for, and stops the same way if yet another change lands after it. `editStyles` answers with the content it replaced; if that is not the version Source checked — a change landed in the moment between the check and the write — the save stands and its toast says it replaced that change, instead of *style.css saved*.

**An empty stylesheet is asked about first.** When the text to save is empty or only spaces, Save and Overwrite first ask *Empty the stylesheet?* — saving it removes every style of the site — with **Empty it** and Cancel. Overwrite asks before the conflict notice goes, so Cancel leaves the notice standing; Cancel on Save leaves the edits as they are. `editStyles` itself accepts an empty file.

**Canvas (editor surface):**

| Region | What it shows |
|---|---|
| Toolbar | Filename label (`style.css`) on the left; search bar on the right (Find input, ▲ ▼ nav buttons, match count). |
| Gutter | Line numbers, scroll-synced with the editor. |
| Editor | Textarea-over-pre widget (§5.7) — a transparent `<textarea>` handles input while a `<pre>` behind it renders the CSS tokenizer's coloured tokens. |

**Sidebar (narrow column while Source is active):**

| Element | What it shows / does |
|---|---|
| File row | Static `File: style.css` label. |
| Status indicator | Green dot + "All saved" when the content is the version it was read or saved as; amber dot + "Unsaved changes" otherwise, or "Changed elsewhere" while the conflict notice stands. |
| Save button | Disabled when clean, and while the conflict notice stands. Asks first when the text is empty (see *An empty stylesheet is asked about first*), checks the file first (see *How a save checks first*), saves via `editStyles` (whole-file write), then hot-reloads the iframe's `<link rel="stylesheet">`. |
| Cancel button | Disabled when clean. Asks first (*Discard unsaved changes and reload style.css from the server?*, a red **Discard**), then discards the edits and loads the file as it is now — the conflict notice's Reload, asked first. |
| "Refine in CSS Refiner →" link | Same-tab navigation to `/admin/optimize`. When dirty, the panel's question (*Leave the page with unsaved Source edits?*, its button **Leave**) says the edits leave the editor and come back as a draft on return; the draft is written at once, and the native `beforeunload` prompt is suppressed once to avoid a double-prompt. Modifier-clicks (Ctrl/Cmd/Shift/middle) skip the question — they don't leave the current page. |

**Search bar:**

| Action | Shortcut |
|---|---|
| Focus the Find input | `Ctrl/Cmd+F` (while Source is active) |
| Focus with `:` prefilled (jump-to-line trigger) | `Ctrl/Cmd+G` |
| Next match | `Enter` or ▼ button |
| Previous match | `Shift+Enter` or ▲ button |
| Close + clear matches | `Esc` |
| Jump to line N | Type `:N` in the Find input + `Enter` |

Match highlighting paints into a separate `<pre>` overlay layer (between the highlight and the textarea) so every match is visible at once; the current match gets a stronger amber + outline. Substring search is case-insensitive.

**Live preview.** While Source holds unsaved edits, every keystroke (debounced ~200ms) is sent to the page, which shows it in a `<style>` at the end of its `<head>` (`EditorBridge.live()`). The iframe is hidden while Source is active, but exiting Source (tab click, mode switch) immediately shows the unsaved edits applied — no save needed. Because the injection is the whole stylesheet as edited, it also covers what the other tabs change until the edits are saved, reloaded or cancelled, which remove it and hot-reload `style.css`. A reload of the preview, or a move to another page, keeps showing them. With no unsaved edits there is no injection, so the preview shows the file itself.

**Draft persistence.** While the content differs from the version it was made on, it is debounced-written (500ms) to `localStorage` under `styleSourceDraft` (see §6), together with that version and the project; leaving the page writes it at once. When Source mounts, a draft of the same project that differs from the file is offered by a banner between the toolbar and the editor: **Restore** (the edits come back, on the version they were made on) or **Discard** (clear the draft). When the file has changed since the draft was made, the banner says so, and Restore brings the conflict notice with the edits. A draft of another project is not offered; one without its version or its project is dropped. The draft is cleared on a successful save, on Reload and on Cancel.

**Content restrictions.** A whole-file save (and every structured style write) is validated before it lands:

- **Remote `@import` is rejected.** An `@import` that points at another origin — anything carrying a URL scheme (`https:`, `http:`, `data:`, …) or a protocol-relative `//host` — is refused. This keeps the generated site dependency-free (no third-party fetch on a visitor's behalf) and closes an exfiltration channel. Relative and same-origin imports (`theme.css`, `/style/extra.css`) are allowed; to use a web font or external sheet, download it into the project instead.
- **A few legacy vectors are blocked** regardless of how they are spelled (comments or CSS escapes inserted mid-keyword do not evade the check): the `javascript:` / `vbscript:` schemes, IE `expression(...)` and `behavior:`, Firefox `-moz-binding:`, `data:` URIs carrying HTML, an HTML `<script` or `<style` tag, and a PHP opening tag. `scroll-behavior` and ordinary quoted values (`font-family: "Segoe UI"`, `content: "→"`) are unaffected.
- **Size limit.** A stylesheet is capped at 512 KB at most — the largest the CSS engine parses within the server's memory budget; an installation's file cap can lower it, never raise it. This applies to the whole-file save and to every incremental write (variables, rules, keyframes, snippet CSS injection).

Selectors, media queries, variable names, and declaration blocks additionally may not contain a raw `{` or `}` (which would break out of the rule) — the `>` child combinator, pseudo-classes, and attribute selectors are all fine.

**Dirty guards.** Leaving Source discards nothing: the edits stay in the editor, in the draft and in the preview.
- Closing Source while dirty — its **Source** button again, the way back to Theme / Selectors / Motion, whose tabs are hidden while Source is shown → the panel's question (*Switch away from Source with unsaved edits?*) says the edits are not saved and stay in Source, shown in the preview, until they are saved or cancelled. Source closes (and the tab opens) on its **Switch**; Cancel stays in Source.
- Switching to another tool while dirty → the same question (`setMode`'s guard); the mode switches once the answer is yes.
- Closing the browser tab / refreshing while dirty → the draft is written at once, then the native `beforeunload` prompt.

**Cross-tab cache invalidation.** A Source save, Reload or Cancel rewrites or re-reads the whole `style.css`, so the three structured tabs' caches are invalidated (`PreviewStyleTheme.invalidate()` + `PreviewSelectorBrowser.reset()` + `PreviewStyleMotion.reset()`). The next view of any tab triggers a fresh fetch — visible both from the tab-click handler and from `deactivateSource()` so all exit paths converge. See `DESIGN_DECISIONS.md` "Source / structured-tabs cross-tab cache invalidation" for the accepted trade-off (a structured tab's unsaved edits are lost on the next view after a Source save). The other direction needs no hook in those tabs: Source reads the file again every time it opens.

**Files**

| Concern | Where |
|---|---|
| Source button + advanced row + sidebar panel | `secure/admin/templates/pages/preview/contextual-style.php` |
| Canvas mount + toolbar + restore banner + conflict notice | `secure/admin/templates/pages/preview/main-area.php` |
| JS module | `public/admin/assets/js/pages/preview/preview-style-source.js` |
| Code-editor widget library | `public/admin/assets/js/lib/code-editor/` (see §5.7) |
| Mode wiring + cross-tab guards | `public/admin/assets/js/pages/preview/preview.js` (`activateSource` / `deactivateSource` / `initStyleSource` / `initStyleTabs`) |
| Its words | the `preview` section (`preview.styleSource*`), handed by `preview-config.php` through `__adminWords()` (§7) |
| CSS | `public/admin/assets/admin.css` (`.preview-source-canvas__*`, `.preview-source-sidebar__*`, `.preview-contextual-style-source-btn*`, `.qs-code-editor__*`, `.qs-tk-*`, `.qs-search-match*`) |
| Storage key | `styleSourceDraft` in `js/core/storage-keys.js` (see §6) |
| Server: read | `getStyles` (returns `{ content, file, size, modified }`) |
| Server: write | `editStyles` (whole-file replace with `preservePalette: false`; the stylesheet scan every CSS writer runs; writes both live + project copies; answers with `backup_content`, the content it replaced) |

### 8.11 Motion tab (CSS mode)

The third tab of CSS mode — manages CSS transitions, animations, and the `@keyframes` library for the current project.

**Where you land it from:** the **CSS** tool → click the **Motion** tab.

**Two top-level sections:**

| Section | Default state | Content |
|---|---|---|
| **Selectors with motion** | Expanded | Transitions / Animations / Hover-state-only sub-groups. Lists every selector currently using a `transition:` or `animation:` declaration. |
| **Keyframes library** | Expanded | Every `@keyframes` rule in the stylesheet, with per-row actions to preview, apply to a selector, edit, and delete. |

**Selectors with motion** lists three sub-groups:

| Sub-group | What goes here |
|---|---|
| **Transitions** | Selectors with a `transition:` declaration. Tops the list with a "+ Add transition" button that opens the Transition wizard (below). |
| **Animations** | Selectors with an `animation:` declaration. |
| **Hover-state-only** | Diagnostic group (collapsed by default) for selectors that change appearance in `:hover` / `:focus` / etc. without declaring a `transition` (`getAnimatedSelectors`' `triggersWithoutTransition`): each selector with its states folded under it, as a transition's are, and their count; with none, *No selectors that change only on hover*. A click opens the State & Animation Editor on it, to give it a transition. The section says it has no selector with motion only when all three groups are empty. The header carries an ⓘ icon + tooltip explaining what the group means. |

Click a row or activate its selector name with the keyboard to open the State & Animation Editor (`modals/transition.php`) for that selector.

In the State & Animation Editor (reached too from Selectors → a selector → **Animate**), each state lists its properties. **+ Add Property** opens a row — the property, its value, then **Cancel** and **+ Add** — and a property is written the moment it is added or removed, the preview refreshing. A property's bin, always in view, asks first, naming the property and the state's selector (*Remove “opacity” from .btn:hover?*, a red **Remove**); a state's animation has its bin too, which asks the same way (*Remove the animation “fadeIn” from .btn?*). Each removal runs with its question open, and a refusal stays in it. **Save** first adds what an open row still holds, then writes the `transition` declaration only when the transition line under the settings changed since the editor opened: with nothing else to do it closes, so a rule never gains a transition nobody set, and an untouched rule keeps its own as written.

Its **Properties** setting is **All Properties** — one duration, delay and timing for every property — or **Specific Properties**: a row per property, each with its own property (the searchable picker of every CSS property; one already in a row is not offered again), duration and delay with their units, timing (a `cubic-bezier()` in its four fields) and its small × (the row leaves the form; nothing is written until **Save**), with **+ Add Property** under the rows, which adds a row with the settings of the row above it; the × on the last row leaves one empty row. Switching to Specific gives a row to each property the rule's states set, each with All's settings (none set: one empty row); switching back to All keeps the first row's settings. The editor reads the rule's own transition as written: a single transition of `all` opens as All, anything else as Specific, a row for each transition with its own settings (`all` inside a list as one row's property), its parts in any order, its units kept; a timing the picker does not offer (`steps(4, end)`, `step-start`) stays in its row as written, one more choice of that row's timing list. The line under the settings shows the whole value (`color 300ms linear, background-color 1s ease`), and the rows keep what the author changes while properties are added to or removed from the states.

**Keyframes library** lists `@keyframes` rules with four row actions:

| Action | What it does |
|---|---|
| ▶ Preview | Opens the existing Animation Preview modal (`modals/animation-preview.php`) running the keyframe over a sample logo; the × at its top right closes it. |
| → Apply to selector… | Opens the **Apply-keyframe modal** — pick from a searchable list of what the Selectors tab lists (the stylesheet's rules, a rule inside an `@media` block showing its query, and the page's tags, classes and ids with no rule yet, marked *no CSS rules yet*), or a selector typed in the search that none of them is (*Use custom:*); a selector with no rule gets one; writes `animation: <name> 1s ease;` to that rule, inside its block, via `setStyleRule` (its `mediaQuery`), and the toast names the rule with its block. Default value is one-shot; users can refine via Selectors → Edit Styles. |
| The pencil (*Edit “fadeIn”*) | Opens the keyframe editor (`modals/keyframe.php`) on this keyframe. |
| The bin (*Delete “fadeIn”*) | Asks first (*Delete the keyframe “fadeIn”?*, a red **Delete**), then removes the `@keyframes` rule via `deleteKeyframes`. |

The editor shows one frame per position on the timeline. A key naming several positions (`0%, 100%`, `from, to`) opens as one frame per position, each with the same declarations — the same animation — and is saved that way, `from` and `to` as `0%` and `100%`. A position named by two keys becomes one frame, the later key winning for a property both set. A decimal position (`12.5%`) is kept, and a frame's position can be typed as a decimal. An animation with a key the editor cannot place — neither `from`, `to` nor a percentage up to 100% — does not open. A frame's × and a property's × take it out of the form, written only on **Save**; the last frame and a frame's last property stay (a toast says so); saving under a name another keyframe already holds asks first (*Replace the keyframe “fadeIn”?*, a red **Replace**).

If the keyframe is used by ≥ 1 selector, a **used by N** chip appears next to the frame count. Clicking it expands an inline list below the row, each line showing a selector and its bin, which asks first (*Remove animation from .btn?*, a red **Remove**). Removing one, here or in the State & Animation Editor, takes every animation out of that rule, written as `animation` or in properties of its own (`animation-name`, `animation-duration` and the like); what you change of an animation in that editor is written as the one `animation`. The data is pivoted from the same `animatedSelectorsData.animations` cache that drives the Animations sub-group, so the badge count updates immediately on any apply / remove inside the session.

**Transition wizard** (modal opened from "+ Add transition" at the top of the Transitions sub-group):

| Field | Affordance |
|---|---|
| Selector | Search input + filterable list of what the Selectors tab lists, as in the Apply-keyframe modal (the page's selectors with no rule yet marked, a typed selector offered as *Use custom:*): the rule picked is the rule written, a new one when it has none. |
| Property | Preset chips (opacity / transform / color / background-color / border-color / box-shadow / all) plus a free-text input for any custom CSS property. Chip and input stay in sync. |
| Duration | Number input (ms; default 300). |
| Easing | Button showing the current value; opens `QSEasingPicker` (see §5.8) pre-loaded with that value. |
| Delay | Number input (ms; default 0; omitted from the output when 0). |

Picking a rule reads it (`getStyleRule`, inside its block when it has one) and its `transition` through the State & Animation Editor's own parser (`PreviewTransitionEditor.parseTransitionList()`): when it holds one, the form pre-fills from its first transition, the property, duration, easing and delay (CSS times normalised to integer ms), and an amber "will overwrite" hint appears; when it holds none, there is no hint. Submit waits while the rule is read, then writes `transition: <prop> <dur>ms <easing> <delay>ms;` to that rule, inside its block, via `setStyleRule`, and the toast names the rule with its block. The Selectors cache is reset and the Motion tab reads its data again at once, so the new entry shows in the Transitions sub-group; `PreviewState.hotReloadCss()` flushes the iframe's stylesheet.

**Easing picker** (`QSEasingPicker`, §5.8) is shared between the wizard's easing field and the Animation Preview modal's Timing Function "custom curve" button.

**The dialogs.** The keyframe editor, the State & Animation Editor, the Animation Preview, the Apply-keyframe modal, the Transition wizard and the easing picker are boxes of the panel's one modal (§5.1). Each opens with the focus where a person starts — the keyframe's name (its first frame's position when editing, the name being fixed), the State & Animation Editor's body (it scrolls, and its rows load after it opens), the Animation Preview's Duration, the selector search, `x1` — and its ×, **Cancel**, Escape and the backdrop close it, the focus going back to the control that opened it, or, after a save that draws the Motion tab again, to that control drawn in its place. The Animation Preview opened from a state's ▶ in the State & Animation Editor, the easing picker, and the questions the dialogs ask (a frame's position, *Replace the keyframe…*, *Remove the animation…*) open above, and their Escape closes them alone. In the State & Animation Editor, **+ Add Property** puts the focus on the row's property picker, and Escape in the row folds it, not the editor; the property picker, the colour picker and **+ Add Animation**'s list of keyframes are drawn in the dialog's layer (§5.1), the keyframes as buttons the arrows move between, Escape or Tab closing the list with the focus back on **+ Add Animation**. **Preview Hover** steps the editor aside while the hover state shows on the page and brings it back with the focus on **Preview Hover**; Escape meanwhile closes the editor. The keyframe editor's **Preview animation** does the same: the editor steps aside while the keyframe plays twice on the element selected in the CSS tool (the page when none is selected), then the preview stops and the editor comes back with the focus on **Preview animation**. In the property picker's list and **+ Add Animation**'s, the row the arrow keys reach is shaded and ringed. Where the two states, or the two animations, do not fit side by side, they stack.

**Files**

| Concern | Where |
|---|---|
| Panel template (sections + groups + tooltip) | `secure/admin/templates/pages/preview/contextual-style.php` |
| JS module | `public/admin/assets/js/pages/preview/preview-style-motion.js` (window global `PreviewStyleMotion`) |
| State & Animation Editor | `public/admin/assets/js/pages/preview/preview-transition-editor.js` (`PreviewTransitionEditor`), its modal `secure/admin/templates/pages/preview/modals/transition.php` |
| Modals | `modals/keyframe.php` (the keyframe editor), `modals/animation-preview.php` (the Animation Preview), `modals/apply-keyframe.php`, `modals/add-transition.php` |
| Apply-keyframe modal | `secure/admin/templates/pages/preview/modals/apply-keyframe.php` |
| Add-transition wizard modal | `secure/admin/templates/pages/preview/modals/add-transition.php` |
| Easing picker | `public/admin/assets/js/lib/easing-picker/` (see §5.8) |
| Its words | the `preview` section (the keyframes', transitions' and easing picker's words), handed by `preview-config.php` through `__adminWords()` (§7) |
| CSS | `public/admin/assets/admin.css` (`.preview-keyframe-item*`, `.preview-animations-*`, `.preview-keyframe-modal*`, `.transition-editor*`, `.animation-picker-dropdown*`, `.apply-keyframe-modal*`, `.add-transition-modal*`, `.qs-easing-picker*`) |
| Server: read | `listKeyframes`, `getAnimatedSelectors`; `getKeyframes` (one keyframe's frames, for its preview and its editor) |
| Server: write | `setStyleRule` (apply-keyframe, remove-from-selector, add-transition all go through it; both animation bins pass the shorthand and its individual properties in `removeProperties`); `setKeyframes`, `deleteKeyframes`. A new animation, and a rule that did not exist, are written before the stylesheet's first `@media` block |

### 8.12 Workflows (mode `ai-tools`)

The Workflows mode lets the operator pick a workflow, fill its parameters, and run it without leaving the visual editor. The workflows are listed by what you want to do, each row saying in words what a run does; picking one swaps the panel into a runner organised in three zones — INPUTS, AI EXCHANGE, RUN.

#### Backup-first banner

An amber-bordered banner sits at the top of the panel: `⚠ Workflows modify your site directly. Changes cannot be easily reverted. We recommend creating a backup before running any workflow you're not sure about.` *Don't show this message again* puts the message away for this browser (`workflowsBackupNoteHidden`, §6) and leaves the button. The button sends `POST` to the `backupProject` command (timestamped folder copy into `secure/projects/<active>/backups/<timestamp>/`) and confirms via toast on success or failure.

#### Workflow list

- **Search** — over each row's title, description and second line, its group's name and its file's tags (which nothing shows); case and accents ignored, and a search of several words keeps the rows holding every one. `delete` finds every workflow that can delete
- **Options**, a line under the search, closed by default (a button: `aria-expanded` says whether it is open). Open, it holds:
  - **No AI**, which keeps the workflows that ask no model, and **Nothing deleted**, which keeps those that can delete nothing (a workflow whose AI answer may send any command can)
  - **Compact view**
  - **Show workflows my role can't run**, offered only to a role that cannot run some workflow (*What is listed*, below)

  All four start unticked, and this browser keeps them as they were last left (`workflowsOptions`, §6).

  The line names the switches that are on and how many rows they take from what the search keeps: *Options: No AI · 7 hidden*. When they take every row, the list says so with a button named by what it turns off, *Turn off: No AI · Nothing deleted*: those of the two switches that are on, and nothing typed in the search. A search that finds nothing says *No workflow matches your search and switches.*
- **Groups, by what you want to do,** in the order of the schema's `meta.category`: *Start a new site* (Replaces what is there), *Add to my site* (Keeps what is there), *Change the look* (Colours, styles, animations), *Texts and languages* (Words, translations, the switch), *Cookies and privacy* (Your consent banner and pages), *Tools* (For when you know what you want); alphabetical within. A group's title stays at the top of the panel while its rows scroll under it, until the next group's title takes its place. A group with no workflow shows nothing, and a group name the schema does not hold is listed last, under its word key's path (`workflows.categories.<name>.title`)
- **A row** carries the workflow's icon and title, then what a run does, one line per fact, each but *Changes* after its icon (`QSDom.icon()`: a spark for AI, the spark struck through for no AI, a bin for what can be deleted, a plug for a need), then its description cut at two lines:
  - AI or not, and how many requests a run sends (*one request*, or *several* when two AI workflows are in its reach or a `forEach` repeats one), with how long the answer runs when the file says (`meta.answerLength`); *No AI: you paste the commands* for a `pasteOnly` workflow
  - **Can delete:** the groups any step of its reach can delete, in the run review's own words (*Pages*, *Media files*…), in the warning colour
  - **Changes:** the groups it changes and does not delete; for an AI workflow, those of the commands its answer may send (`relatedCommands`)
  - *Can run any command, one that deletes included* when its answer may send any command (`answerRules.anyCommand`)
  - what the project needs first (`meta.needsKey`): *Needs a cookie banner*

  These facts are read from the workflow's file and every workflow it may reach, through `WorkflowManager::rowFacts()`, when the editor loads: nothing is fetched, so each says what a run *can* do. A file without `answerLength` or `needsKey` says less. Opening the row shows the run's plan in the Batch (closed until opened), which marks each phase and step that deletes or changes on this project; the review before a phase names what
- **From 30 workflows** each group folds to its name and count, *Change the look (6)*: the first is open until the reader opens or closes one, a search opens every group holding a match, and the browser keeps which are open (`workflowsList`, §6). **Recently used** then comes first, with the last three workflows opened in this browser; it is not shown during a search or while a switch is on. Both numbers are conventions, named at the top of `preview-ai-tools.js`
- **The compact view** shows small cards side by side, every one the same size, wrapping as the panel narrows: the workflow's icon, bigger, its name under it on three lines at most, then "…" (the whole name is the card's hover text and accessible name), and the facts' icons alone, each with its words as its hover text and its accessible name. A workflow that can delete always shows its bin, in the warning colour. A tap or a click anywhere on the card opens the workflow, whose review says what it does. The full rows teach the icons
- **What is listed** — a workflow is offered when you may send, in the edited project, every command a run of it may send: its related commands and its steps', and those of every sub-workflow it may reach, whatever their conditions (`WorkflowManager::runCommands()`). The others reach the page in a list of their own (`aiToolsUnrunnable`), which nothing that opens a workflow reads: **Show workflows my role can't run** draws them in their groups, greyed, each opening with *Your role can't run this workflow*, with nothing to press. They follow the search and the switches, and the Options line does not count them

#### Setup Languages, the two Create Websites and Translate Site

*Create Website: one AI request* asks its AI for the whole site in one answer: the pages, their texts in every language, the stylesheet. *Create Website: several AI requests* builds the same site in several requests, one phase each, and takes the same parameters. After `fresh-start`, `setup-languages` and, when multilingual, the language switch, its own phase writes the pages, their texts in the default language and a base stylesheet of their layout. Then one **Translate Site** phase per other language, named by it (`Translate Site — Français`), and **Restyle** last, which designs the look from that stylesheet. Its AI phases share one *Your prompt*. Both take three options that reach the AI only when ticked: **Include dark mode** (the light/dark button placed by the AI, its dark colours, then **Theme mode** switching dark mode on), **Let the AI bring its own pictures** (each brought in by its link), and **Include my starred files in the prompt** (their descriptions, and the pictures listed to attach) ([WORKFLOW_SYSTEM.md](WORKFLOW_SYSTEM.md) *Create Website's options*). Both run *Fresh Start* keeping the project's languages: each is reset as the default language is, keeping in its own words what the consent banner, the storage and privacy registries and the kept pictures own, and *Setup Languages* then adds and removes only what the run asks for.

*Setup Languages* sets the project's languages and its default. **Several languages** is the form's choice between one language and several, with nothing stored behind it: ticked, the site takes the languages chosen (two or more); unticked, one. A site with two or more languages is multilingual, and the words cross with the second language added and the last one removed (`addLang`, `deleteLang`). A run on a project already set as asked has no step. Its box **Update the language switch** (ticked by default) runs *Update Language Switch* after it, which rebuilds the site's language switch only when the switch no longer lists the project's languages, in their order: when a run adds or removes one, going back to one language included, or when the switch was already out of date. A switch changed by hand that still lists them is left as it is; unticked, the switch is never touched. Both Create Websites update the switch themselves and do not pass the box. Its **Languages** and **Default language**, like the two Create Websites' and *Start from a template*'s language fields, show each language by its own name and by its name in the panel's language (*Nederlands (Dutch)*), and a field's search finds either.

*Translate Site*, listed on its own too, translates every text of the site from one of its languages (**Translate from**, the default language unless another is chosen) into another (**Language to write**), for a language just added, whose texts are still a copy of the default's. Its AI answers one `setTranslationKeys` per group of texts, merged, so a cut answer keeps every whole group. Both fields show the project's languages by name and send their codes. **Language to write** never offers the **Translate from** language, so it opens on another, and a change of Translate from that takes its language moves it to the first one left; on a project of one language it has no option, says `Required`, and Run waits.

#### Fit my cookie banner and Fit my consent pages

Each gives a part of the site that QuickSite generated the site's look: *Fit my cookie banner* the banner and its popup, *Fit my consent pages* the Cookies page and the privacy page. Generate them first, on the Compliance pages. Each is one short AI answer of style rules: the prompt states the elements' structure, gives the site's stylesheet and QuickSite's default styles for those elements, and asks for rules that follow the first and override the second. Its box **Colours only** sends the site's CSS variables instead of its stylesheet: a much shorter prompt, with no corners, shadows or buttons to match.

An answer may only send `setStyleRule`. A rule must begin with the part's own selector, `#qs-consent-banner` or `#qs-consent-popup`, or `.qs-cookie-policy-page` or `.qs-privacy-policy-page`, since the default styles reach the page after the site's stylesheet and a plainer rule would lose to them. It may style what is inside the part, not what follows it: a `+` or `~` straight after its selector is left out. A rule that sets `display`, `visibility`, `position`, `z-index` or `all` is left out, as is one whose property name is not written plainly (an escape, a comment): QuickSite shows, hides and places these elements, and `all` would reset that. The rules go into the site's stylesheet, so generating the banner or a page again keeps them; a Fresh Start or a Restyle that replaces the stylesheet can lose them, and running the workflow again brings them back.

#### Start from a template

One row of *Start a new site* builds a ready-made site: it runs *Fresh Start* and *Setup Languages* (and the light / dark button's workflow with dark mode), then the picked template's own steps. No model is asked. A template is a file ([WORKFLOW_SYSTEM.md](WORKFLOW_SYSTEM.md) *Site templates*), so the picker grows with the folder and the list keeps one row.

- **Template** — a group of radio cards, one per template: its picture (its icon when it has none), its name and, when it has one, a line. The arrow keys move between the cards shown, and each is named by its template. **Run** stays off until one is picked.
- **The kinds** — the cards come kind by kind, each kind under its name (*Services*, *Food and stays*, *Shops and makers*, *Events and groups*, *General*). Above them, a row of buttons named **Show**: **All**, then one per kind, each with the number of its templates. A press shows that kind's cards alone, and the button says it is pressed; the buttons wrap where the panel is narrow. The kind buttons keep the picked card under its own kind’s name when another kind is shown. The kind shown lasts while the editor's page is open, and nothing of it is stored. The kinds are the row's own list, and each template states its kind in its file.
- **Search templates** — each word can match anywhere in the template’s name, description or kind in the panel’s language, ignoring case and accents. Search works with the kind buttons. A line under the field says how many templates match, or that none does, to the eye and to a screen reader. The card picked never leaves the grid, whatever is typed. Escape clears a nonempty search.
- **Preview** — under a card whose template has a built preview. It opens the panel's dialog on the pages the engine built for that template, with every option on: all its languages, and its light/dark button. **Light** and **Dark** open the preview in either theme, for a template that has both. The pages sit in a frame that is given no access to the panel: it has no same-origin, and it runs scripts only when the preview keeps one (the theme switch's, and the one that speaks for its outside links). **A link that leads out of the preview** (the sample's booking page, a call, a letter) goes nowhere there: a press on it shows a line under the dialog's note, *This link is switched off in the preview. On your site, it works.*, read aloud by a screen reader, which goes when the frame shows another page. The dialog acts on that one message alone, from its own frame's window alone, and shows only its own words: a message from anywhere else, or of another shape, changes nothing. The dialog closes by the **×** at its top right, by Escape while the focus is outside the frame, or by a click beside it. The × is the panel's own, named *Close* for a screen reader, and it stays at the top right at every width: **Light** and **Dark** sit beside the title where there is room and under it where there is not.
- **Several languages** — shown once a template written in more than one language is picked. Ticked, it shows **Languages**. Picking a template starts with the languages it shares with the site. **Run** stays off while fewer than two are ticked (*Pick at least 2*).
- **Main language** — the language a visitor gets first: one of the template's, or one of those ticked. If the site and template share no language, choose one before running. The confirmation names each language the run will remove.
- **Include dark mode** — shown for a template that has dark colours. Ticked, the site gets them and a light/dark button in its menu; a visitor sees the light theme first.
- **Name**, **Phone number**, **E-mail address**, **Address**, **Booking or ordering link** — shown only for a template that asks for them (the templates by type of business), all optional. What is typed lands in every place the site shows it, in each language, and in the links that call, write or book. A field left empty keeps the template's sample, which says of itself that it is one. **Run** stays off while a phone number, an e-mail address or a link is not written as one.

Templates that read installation help offer **Build for another server**. Tick it to enter the full HTTPS
**Public address of the QuickSite installation**. The Dashboard's **New Project** dialog offers the same fields.
Leave the box clear for a site served inside this installation.

Pages with live data draw from the template's samples in **Preview**. When data is missing from any of the
preview's pages, the dialog displays **No sample data for one or more pages** outside the page.

A preview is shown only while it matches its template's file; a template changed since shows no **Preview** button until `<secure>/tools/template-previews.php` has built it again. A page that needs the site's runtime (a search field's, say) is not in the preview, nor a page that only such a page leads to: a link to it says that it works on a real site, as a link leading out of the preview does.

#### Runner — INPUTS zone (accent border)

- **Your prompt** — one field per request of the run (*A run, phase by phase* below): an AI phase's own, or its parent's when its sub-workflow entry says `"request": "parent"` ([WORKFLOW_SYSTEM.md](WORKFLOW_SYSTEM.md) *Sub-Workflows*), so *Create Website: several AI requests* shows one for its AI phases. Named by its workflow when the run has more than one, none for a run with no AI phase. It is the user's request, appended to the prompt of every phase that takes it after a `**User Request:**` marker. It is read when a phase that takes it starts, and locked while that phase runs and for good once the last one has started; before each phase that takes it, the review shows it again, editable for the phases still to run (`Your prompt — shared by this run's AI phases` when several take it)
- **Parameters** — workflow-declared input form; types include `text`, `textarea`, `select` (inline options or `optionsFrom` data-driven: a list, or a map of value → name), `tag-select` (scrollable checkbox list), `checkbox` (rendered inline `[☑] Label / help`), `number`, `selector` (read-only card showing the current iframe selection), `template` (a picker of site templates, *Start from a template* above), `hidden`. An `optionsFrom` that says `named: "language"` gives each option its language's name in the panel's language beside its own (`QSPanelWords.languageName()`): a `tag-select`'s row reads *Nederlands (Dutch)*, a searchable `select` shows the name as the item's line, and the field's search finds either. Validation surfaces per-param with red border + error text; Run is gated on no visible-param validation failing, and no plan is asked meanwhile: the list of steps says that it waits for the highlighted fields, and comes back with them. The server holds a run's parameters to the same checks, with the same sentences, before it plans anything (*How a run's parameters are checked* in [WORKFLOW_SYSTEM.md](WORKFLOW_SYSTEM.md)); a refusal of its own shows in the place of the list's count. A run's parameters travel as JSON in the body of its requests (a `tag-select`'s values a list), read once when the run starts; a prompt writes a list as its items (`fr, de`). Each field's label names its control, and a click on it reaches the control; a `tag-select`'s list is a group its label names
- **`"searchable": true`** on a `select` or a `tag-select` gives the field a search that matches an option's name and its value ([WORKFLOW_SYSTEM.md](WORKFLOW_SYSTEM.md)). A `select` becomes the panel's searchable dropdown (§9.9.2), opened by its label too; a `tag-select` gets a search field above its list, which hides the options that do not match but never one already ticked, so a search never hides or drops a choice, and says so when nothing matches. On any other type the property is ignored. The language fields of `setup-languages`, `create-website`, `create-website-steps` and `translate-site` are searchable
- **`filterFrom`** — a `select` filtered from another parameter (the **Default language** of the first three, from **Languages** while **Several languages** is ticked) is drawn again on each change of another parameter, and keeps its value only while its list offers it; otherwise the value moves to the first option, the one the field shows
- **`excludeFrom`** — the other way round: a `select` that leaves out another parameter's value (Translate Site's **Language to write**, never its **Translate from**), drawn again on the same changes and with the same move to the first option
- **Model: [dropdown]** (BYOK only) — inline above the action buttons; writes to the active connection's `defaultModel` via `QSConnectionsStore`
- **Effort: [dropdown]** (an Anthropic connection, a model that takes a level) — on its own row under **Model:**, in its look: first `Provider's default`, which sends no level (the model's own default applies), then the levels the chosen model takes, as the provider's model list said when the connection was tested. A model the list does not describe (typed by hand, or from the built-in list) or one that takes none gets no menu, and the row is hidden. A choice is saved as the connection's `effort`, as Model: saves `defaultModel`, and the AI connections page edits the same value (§9.21). A model that does not take the saved level shows `Provider's default` and sends none; the saved level stays for the models that take it. Both menus stay usable during a run, and each call reads them when it is sent, so one phase can hold calls at two levels
- **Primary action button** — it starts a run. Its label: `Run` for a run with no AI phase. With no key: `Run` when its AI phase comes after others (they run first, and its prompt is then shown to copy), `Generate prompt` when the run starts with its AI phase. With a key, for any run with an AI phase: `Run with AI` (Run without stopping on) or `Send to AI` (off). During the run it reads `Running…`, or `Sending to {model}…` while a prompt is sent
- **Secondary `Generate for copy` button** (an AI phase + BYOK) — a run whose AI phases show and copy their prompt instead of sending it: the phases before them run first, as with the primary button; the prompt is then shown, the General prompt section expanded, scrolled to and focused, and the prompt copied to the clipboard with a toast

#### Runner — AI EXCHANGE zone (dashed border, a run with an AI phase only)

- **General prompt** — read-only textarea showing the assembled final prompt (rendered template + user prompt). Copy button. Filled when the run reaches an AI phase: its prompt is built then, from the project as the earlier phases left it. With several AI phases the zone serves each in turn, its header naming it (`AI exchange — {name}`). With a box marked `attachStarred` ticked (Create Website's *Include my starred files in the prompt*), the workflow's own prompt has the project's starred pictures under it, each with its thumbnail, its name and **Download**, to attach to the AI chat with the prompt; a prompt sent through a connection attaches none, and the line under it says so
- **AI response** — textarea that doubles as paste target (no BYOK) or live stream sink (BYOK). It takes an answer only when a phase can: before the run when its first phase is the AI one, else once the run reaches that phase (until then: `Run first: the parts before it prepare the project, then its prompt is built.`). Status line below the textarea cycles through `Sending to {model}… (X.Xs)` → `Receiving from {model}… (N chars, X.Xs)` → `N commands ready` (green) or `Invalid JSON: …` / `No commands found in response.` (red). Once the server has read an answer, N is what will run: a command the workflow does not name, a style rule outside what it may style, or a rule setting what it may not change is left out, each named under the status line, and `Nothing in this answer can run.` (red) takes the place of N when none is left. An answer that cannot run says why, in red, and none of it runs:
  - `The answer was cut at the connection's output limit (N tokens), so none of it runs. Raise the limit in AI connections, or ask for less.` when the provider cut it at the limit;
  - `The AI stopped its answer early (reason), so none of it runs.` when the provider stopped it for another reason (a safety filter, say);
  - `The answer broke off after N characters: …` when the connection broke while it arrived;
  - `Send failed: …` when the send was refused before any answer.

  What arrived stays in the box, and the run waits: edit the answer whole or paste another one (it then runs as any answer does), recover it from the bar (*A cut answer* under *A run, phase by phase*), or Stop. When no BYOK is configured, contextual hints appear under the textareas (`Copy this to your AI assistant, then paste the reply below.` / `Paste the JSON reply here.`)
- **This phase's cost** — under AI response's status line, once the AI phase the zone serves has made a call, updated after each one:
  - with the connection's key, `Tokens — sent: N · received: N · calls: N` as the provider reports them (`… (N without counts)` when some calls sent none, `Tokens — calls: N; the provider sent no counts` when none did: never a guessed number), and `Characters — sent: N · received: N`, the characters of the messages sent and of the answers received. A call that failed — a send refused (a quota, say), an answer broken off — is said to have failed, never to have answered without counts: `calls: 4 (1 without counts, 1 failed)`, and `Tokens — calls: 1; failed, no counts` when every call of the phase failed;
  - pasted, `Characters — copied: N · pasted: N · prompts: N`: characters only, never turned into tokens. A prompt counts when it is shown to copy (copying it again adds nothing), an answer when it is taken — Execute, Continue (the cut part), or a continuation's reply joined (the reply, not the joined answer); an answer pasted before the run counts with no prompt;
  - then where the calls came from (`anthropic · {model}`; for Anthropic each model with the level its calls sent, `{model} (effort: high)`, or `{model} (no effort sent)`, a model called at two levels named twice: each call's record holds the level it sent, null when none was, never the provider's default written in), and `its last answer was cut at the output limit` or `its last answer was stopped by the AI` when it did not end as asked. A Continue or a Send again is one more call of the phase.

#### Runner — RUN zone (dashed border)

- **Run without stopping** (every workflow; off until switched on — Settings and AI connections show the same switch) — when on, an answer that parses runs after a 1.5 s grace (`Auto-executing in 1.5s — edit response to cancel`; any edit of the answer cancels it, and the edited answer, once classified, starts it again), and the run goes from one phase to the next without a review. What a phase deletes or changes is still confirmed (*A run, phase by phase*)
- **The run line** — for a run of more than one phase: its phases in order, each with its state (✅ done, ▶ the current one, ⏹ where it stopped), an AI phase marked `(AI)`
- **The review** — the pause before a phase, outside the collapsible Batch so it is always seen (*A run, phase by phase*)
- **This run's AI cost** — just above the Batch and its `Done` line, from the run's first AI call: the run's totals — those of the phases sent with the key and those pasted on lines of their own, never added together — then, when the run has several AI phases, each one on its own lines, named as the run line names it. It stays after the run (a parameter change, ← Back and the workflow opened again) until that workflow runs again, and a reload clears it: it is held in the page, and **nothing is written** — no file, no request, no browser storage
- **Batch (collapsible)** — the run's phases, each a group whose header names it, where it runs (`before` / `after` the workflow), its number of steps and whether they delete or change content, its rows below; a run of one phase is its rows alone. It shows the plan before Run (drawn again a moment after each parameter change), and an AI phase's commands once its answer parses (`Its commands appear when the AI answers.` until then). A row shows the command name, a `Deletes` (red) or `Changes` (amber) mark when the step does either, and a truncated `key: "value" • …` params summary; clicking the row toggles the full params JSON inline. State header cycles `Idle` → `N commands ready` → `Running 2/N · {phase}` → `Done (N succeeded)` or `Done (X/N succeeded, Y failed)`. A run that ends with no step to run also says so in a green toast: `No changes were needed here.`
- **Execute button** — the AI answer's, while an answer that parses is ready for a phase that can take it and Run without stopping is off, or the answer was put together from several (it then waits for Execute whatever the switch). Its label says what the answer does: `Delete and run` (red) when a command deletes, `Change and run` when one changes content, `Confirm and run` when its only stopping command deletes nothing (a backup put back, say), `Execute commands` otherwise; it waits for the server's reading of the answer

After each phase that succeeded in at least one command, the iframe reloads via `window.PreviewManager.reload()`, so a review shows what the last phase did, unless the reading below already moved the editor to another address, which loads the frame itself. The Edit list and the toolbar's Language list are read again first (`refreshEditList()`), so a phase that turns the project's languages on or off, or adds or deletes one, leaves the frame on an address the project has, with the page, the tool and the run as they were.

#### A run, phase by phase

A run goes through the workflow's **phases**: each pre-workflow, the workflow itself, then each post-workflow ([WORKFLOW_SYSTEM.md](WORKFLOW_SYSTEM.md) *Sub-Workflows*). The server answers them (`workflow-generate-steps`): the plan when the run starts, every phase resolved against the project as it is then, and each phase again when the run reaches it — so a phase reads what the earlier ones changed (`setup-languages` sets the languages a `fresh-start` before it removed; a language switch lists the languages added before it).

**A run that cannot read what it needs has no plan.** When the server refuses a reading of a phase (a file of the project that is broken, a command beyond your role), the panel says so under the run's buttons, *“Fresh Start” cannot run: a reading it needs was refused*, with the reading, what it asked and the command's reason; the **Batch** stays empty and nothing runs. The run's button asks again. A field whose own list could not be read says it under the field. Met when the run reaches a later phase, the refusal stops it there: the phases that ran keep their mark and their results, and the rest is kept. **A workflow the run leaves out is named under the run's line,** with why: it would start itself again, none of that name can be read, or it is nested too deep; the New Project dialog adds it to the message that says the project is made ([WORKFLOW_SYSTEM.md](WORKFLOW_SYSTEM.md) *Sub-Workflows*).

- **The review** (Run without stopping off) — before each phase but the first (a phase of steps that has none passes without one: there is nothing in it to stop before), and before a first phase that deletes or changes content: `Next — 2 of 4: {name}`, its number of steps (an AI phase: `Its prompt is built from the project as it now is.`, with its Your prompt field), the last phase's result (`{name}: 21 of 23 succeeded, 2 failed`), what it deletes and changes, and **Continue** / **Stop**. When the phase deletes, Continue reads **Delete and continue** and is red; when it only changes, **Change and continue**. The Batch opens on its steps.
- **What is warned** — the server reads each step (`WorkflowManager::stepEffect()`): a read (a command the write rate never counts, or a `GET`) and a command that adds something (a name beginning `add`, `create`, `upload`, `insert`, `duplicate`) are never warned; a step **deletes** when its name begins `delete`, `remove`, `clear`, `reset` or `purge` (the console's own convention), when its command's help marks it destructive, or when it deletes a node; any other write to the site's content **changes** it. A write outside the site's content is warned only when it deletes: not a build, while `restoreBackup`, whose help marks it destructive, stops the run as a deletion does. A flagged command that deletes nothing says what it does: in the warning its line (`Puts a backup back, over the project's current state`), on its step and on its phase its word (*Restores*), and the buttons and the dialog then say **Confirm**; one real deletion beside it brings **Delete** back. A warning names what each step touches: `Deletes — Pages: about, services`, `Changes — The stylesheet`, `Changes — Texts: en, default`. A keep option shows by its absence: kept media files are not in the list.
- **The danger dialog** (Run without stopping on) — once, before anything runs, the panel's danger dialog (`Delete content?`, `Change content?`, or `Run these commands?` when its only stopping command deletes nothing; the focus on Cancel) lists what every phase the plan knows deletes and changes, each phase named; an AI phase is announced (`{name} (AI): the commands its AI answers change the site; a deletion among them is asked when the answer arrives.`). It is not shown when nothing known deletes or changes anything. After it, only what it did not list asks again: a phase that, resolved when reached, deletes or changes more, and an AI answer that deletes.
- **An AI phase** — its prompt is built when the run reaches it, from the project as it now is, the phase's request appended; it is sent with the connection's key, or shown and copied. The run then **waits for its answer whatever Run without stopping says** — without a key that is where it stops until the answer is pasted (`3 of 3: {name} waits for its AI answer, in AI response below.`, with **Stop**). With the switch off the answer runs from its Execute button.
- **A cut answer** — while the run waits for an answer that cannot run, the bar offers a way on, by why it could not. Neither button is offered while a send is under way.
  - **Continue the answer** is offered when the answer still holds commands that arrived whole: it was cut at the output limit, broke off, or is not whole JSON. Those commands are kept, and the AI is asked only for the rest, from the command that was cut.
    - With the connection's key, the request is sent after the prompt and the cut answer, which is given as the model's own turn.
    - Without one, the request is copied and shown in General prompt, and its reply is pasted in AI response.
  - **The reply** is a JSON answer of its own, joined to the kept commands; its first commands are dropped when they repeat the kept ones word for word. AI response then shows the whole answer: `N commands ready, put together from 2 answers: they run only when you click Execute.`
    - An answer put together this way never runs on its own, even with Run without stopping on.
    - A reply that is cut again can be continued again.
  - **Send again** (with the connection's key) sends the same prompt once more, for a new answer; what was kept of the last one is dropped.
  - **An answer the provider stopped** for another reason (a safety filter) is not continued: use Send again, or change the request.
- **A step's options** — a failing step is counted and the run carries on, unless it sets `abortOnFail: true`: the run then stops at that step (`Stopped: {command} failed, and its step stops the run when it fails.`), its later phases not run. `retryOn` sends a step again on the statuses it lists, up to `maxRetries` times (default 3) `retryDelayMs` apart (default 1000), the row saying so (`Retrying (1 of 3) in 2 s — {error}`, then `Failed: {error} (after 3 retries)`).
- **Stop, and what is kept** — Stop at a review or while an answer is awaited, a step's `abortOnFail` and the write rate (below) end the run and keep the rest for later: the steps of the phase it stopped in that did not run (from the failed or refused step), and its later phases, kept by name and resolved when the kept run reaches them. **A key, a password or a token typed in a step is never kept, and is drawn as `••••••`:** the banner names each one to type again, in a field of its own, and **Run them** sends nothing until each is typed. **Leave it out** stands beside a field the server does without: in an API's or an endpoint's `auth`, one it does not keep. Pressed, the field is greyed, the button reads **Put it back**, and the step is sent without that field, all else in it as it was planned. It is offered nowhere else, since a header or an address left out would make another step; nor where another step repeats the value and needs it, nor for the last field of an `auth`, which says something else once empty. In a command that takes a secret ([COMMAND_API.md](COMMAND_API.md), *Secret parameters*) it is the parameter that carries it, and a step of such a command that holds anything QuickSite does not know there keeps its name alone and cannot be taken up again; the banner says why. In any other command it is what stands under a name the command log hides as well (`password`, `apiKey`, `token`, `auth` and their like), at any depth, and it alone: one header of the twelfth endpoint, one field of an API's `auth`, one part of a test's query. The banner names it by its place (`editApi, endpoints.11.headers.X-Api-Key`, a list counted from 0), and the rest of the step is kept and drawn as it was. An address with a key in its query, or with a name and a password before its server, is hidden whole, and typed again whole. Where another step repeats what was hidden (a picture's link, in the step that brings it in and in the one that shows it), dots stand there too, and the one field fills both. Left as they are: an empty value, a yes or a no, a mark to fill (`{token}`); what of an API's `auth` says where a key is found and never what it is (`type`, `tokenSource` and the other fields the server reads, each of the shape it takes, and those a description adds to say how one signs in, such as `in`, `scheme` or `description`, each holding what belongs there); and content, whose names are the author's own and which goes on a page anybody reads: the words of the site, a structure, a stylesheet, a component's data, a page's state and events, an endpoint's schemas. Nor is an ordinary word that only holds the letters of one (`passengers`, `max_tokens`, `designTokens`). **So two keys are kept and drawn:** one typed in content alone, and one under a name that says nothing of a key (`code`, `ref`), which nothing tells from another value. A step whose command is none you may run in the project (one an AI made up, for instance) keeps its name alone too: the run passes over it, and the others go on. A request typed for an AI that repeats such a value is not kept; one written before any answer came is kept as it is, so a key has no place in a request. The banner at the top of the panel says which run stopped and before what (`{label}: stopped before {name}`, or `{n} steps kept from a stopped run`), lists the later phases (`Then: …`), warns that the page may have changed, and offers **Run them** — which reopens that workflow with the run's parameters and requests, resumes there, and brings the block **Run** into view once the run has started — and **Discard**. A run that stops does not move the panel: a button, **See the kept steps**, stands where it stopped, under the step it stopped on or, when no step was under way, where **Continue** and **Stop** stood. It brings the banner into view, with the focus on the first field to type, or on **Run them** when there is none, and it goes with what is kept. The rest stays kept until the resumed run starts: a resume the write rate refuses, or that the person declines at **Run without stopping**'s question, keeps it, and so does a resume whose plan cannot be asked for; one whose plan no longer has a phase where it stopped keeps nothing. A failed request for the next phase also keeps that phase and the rest. A new run waits until the kept rest is run or discarded.
- **Pictures by link, and from outside** — once a step downloads a picture by its link (`uploadMedia` with `url`), the steps still to run show and send the path it was stored at in that link's place, kept steps included ([WORKFLOW_SYSTEM.md](WORKFLOW_SYSTEM.md) *A picture brought in by its link*). When the run ends, finished or stopped, a box under the run's line lists **Pictures from outside the site**: every picture address its steps placed outside the site (a failed download, a use before the upload, an address with no upload), with `Pictures that are not in your Media may disappear: replace them.` A link with a key in it is listed without it. A run with none shows no box.
- **The run's plan changed** — the runner asks for each phase by its place and by its key, the entries that lead to it ([WORKFLOW_SYSTEM.md](WORKFLOW_SYSTEM.md) *Sub-Workflows*). A sub-workflow's condition or `forEach` that reads the project's data can plan another phase in that place once an earlier phase has changed the project; the server then refuses the phase, and the run stops there with `The run's plan changed: start the run again.` (the batch header and a warning). What ran stays done and nothing is kept. A kept rest resumes only where its phase still is, else it is refused with the same words and nothing runs; the kept rest is then gone.
- **During a run** — its parameters and ← Back are locked; leaving Workflows and coming back returns to the run, its review or its wait still on screen.

#### The write rate

A run sends its commands back to back, and every command but a read counts against the account's write rate (COMMAND_API.md *Per-user resource limits*). The runner works with it rather than running into it halfway:

- **Before it starts**, the runner counts the write steps the plan knows — by the server's own list of reads, handed with the page, never a copy of its own; an AI phase's commands are not known yet — against what is left of each window. A run that would have to wait longer than the runner's wait limit (`write_rate.wait_seconds` in `quota.php`) does not start: the batch header and a toast say how many changes it needs, how many are left, and when enough is back. **Each phase is counted again when it runs**, with its real steps: the allowance can fall below what was planned (another tab, the console, an AI answer longer than expected).
- **A phase larger than a whole window** that is longer than the wait limit can never run in one go. The runner says so and offers to run it in parts: the first steps that fit now, the rest kept for later.
- **During the run**, a refusal whose wait fits the limit is waited out — the batch header counts it down — and the same step is sent again. A longer one stops the run, and the rest is kept (*Stop, and what is kept* above); **Run them** is usable only once the allowance covers the kept steps — before that it looks unavailable and a click says when enough is back. Kept steps are never run on their own.

#### Footer

Single line: the word *Touches*, then the workflow's `relatedCommands` as small chips in mono font, a command under a condition included; a workflow that names none has no footer line.

#### Element selection

Workflows mode forwards as `select` to the iframe overlay, so hover-highlight + click-to-select work just like in Select mode. The footer/menu structure-mismatch confirm prompts are suppressed — selection in Workflows is informational, not edit-context-switching. The current selection is available through `window.PreviewManager.getSelectedNode()` as `{ struct, node, component, tag, classes }`. Workflows declaring a `selector` parameter receive `{ tag, classes, struct, node }` from it as the param value (nothing while no element is selected) and refresh live as the user picks different elements; see [WORKFLOW_SYSTEM.md](WORKFLOW_SYSTEM.md) for the parameter-type contract.

#### BYOK calls

The AI call is browser-direct via `QSAiCall.call(...)` (see `public/admin/assets/js/pages/ai/lib/ai-call.js`). When the active connection has streaming enabled (default), the response fills the AI response textarea token-by-token through the `onChunk` callback; status line ticks chars + elapsed seconds every 300ms. No PHP proxy hop — the API key never touches the server. The request asks for the connection's output limit: 16384 tokens unless the connection sets its own on *AI connections* (a model refuses a limit above its own). It sends no sampling value, so each provider's own default applies. It sends an effort level to Anthropic alone, and only the one **Effort** holds for a model that takes it; with none, the model's own default applies. A higher level thinks longer, and its thinking counts within the output limit, so an answer is cut sooner. The answer says why it ended, and one the provider cut or stopped never runs (*AI response* above). Its token counts, as the provider reports them, go to the run's cost (*This phase's cost* above).

#### Files

| Concern | File |
|---|---|
| Panel logic | `public/admin/assets/js/pages/preview/preview-ai-tools.js` |
| The run on one project: its phases, its steps, the write rate, the kept rest | `public/admin/assets/js/core/workflow-runner.js` |
| The templates' cards, their large preview, a field's checks | `public/admin/assets/js/core/template-picker.js` |
| DOM scaffold | `secure/admin/templates/pages/preview/contextual-ai-tools.php` |
| Styles | `public/admin/assets/css/preview-ai-tools.css` |
| Workflow detail endpoint | `public/admin/api/index.php` (`ai-spec-raw`) |
| A run's phases (the plan, a phase when reached, an AI phase's prompt, an AI answer classified) | `public/admin/api/index.php` (`workflow-generate-steps`) |
| Per-command execution | `QuickSiteAdmin.apiRequest()` — the panel's API client carries the project marker and keeps the write allowance current |
| AI dispatch | `public/admin/assets/js/pages/ai/lib/ai-call.js` (+ `provider-catalog.js`, `connections-store.js`, `stream-parsers.js`) |
| Workflow framework | `secure/src/classes/WorkflowManager.php` |
| Site templates, their pictures and their built previews | `secure/admin/workflows/templates/`, `public/admin/assets/images/templates/`, `public/admin/assets/template-previews/` (written by `secure/tools/template-previews.php`) |

---

## 9. Other pages — what they do

| Page | What it does |
|---|---|
| **Dashboard** (`dashboard.js`) | Stats cards (routes, pages, components, languages), the site map, and a memberships card. Calls `getRoutes`, `listPages`, `listComponents`, `getLangList`, `getSiteMap`, `validateTranslations`, `listProjects` (and the project and Manage Space commands named below). The page opens on the **edited project's line**: its ☆ where stars are kept (§8.0), "Name #id" with a button copying the id, *Editing* and your role on it in its colour, the whole name where a phone's header shows its first letters; for somebody in no project the line says so instead, in the words of §8.0, and **Clone**, **Rename**, **Backup**, **Restore** and **Export** are off. A list of projects that could not be read is not an empty one: the line says *Your projects could not be read.* and **Try again** reads it again. Under it are the project's buttons: **New Project** and **Import** make another project, and **Clone**, **Rename** (a pencil, whose tooltip says *Change the name of this project*), **Backup**, **Restore** and **Export** act on the edited project. Each is shown only to somebody who may run its command (**New Project** `createProject`, **Import** `importProject`; **Clone** takes `createProject` as well as `cloneProject`, its copy being a new project; **Rename** is, as shipped, the owner's). The backups label and the storage rows name every project the same way, reading names from `listProjects` and `/admin/api/space-usage`. ***My total space*** lists **five** of the projects charged to you, as shipped those you own: the ones you starred first, their ★ before their name, then the others, each group largest first; **Show all (N)** lists them all in that order (then reads **Show only 5**), and the search above the rows, shown when there are more than five, finds any of them by name or id (a leading `#` allowed) — the total, the bar and the legend always count every one. The total and its limit are the installation's user interface's own figures ([ARCHITECTURE.md](ARCHITECTURE.md) §3): what other apps hold of the same total, when it names any, is a segment of the bar and a line of the legend each, under its label; as shipped there are none. A project one folder of which the server cannot read, and personal snippets it cannot read, say *not measured* in place of a size, and a line under the rows says why. **Another project's name in a row switches to it**, after one question, the same write as the header's project list, which stays the way to a project you work on and do not own. **A row's bin deletes that project**, and it is the only place the panel does: a row has it where you may run `deleteProject` in that project, which as shipped its owner may, so every row does, and so does a project you made on this page since it was opened. One question names the project, says what goes with it and that it cannot be undone, and says so when it is the one you edit; then the page reloads, as a project gone leaves the header's list and the Members counts too. A project in use, one of its files held open, is not deleted at all: the message names it, says that nothing of it was deleted, and says to close what uses it (its preview, a download, a file open in another program), then to try again. **Manage Space**, at the foot of *My total space*, lists the edited project's build and backups, and its saved exports when it holds any, it is charged to you and your role may run `clearExports` (their count and size are *My total space*'s own figures for that project): the panel's **Export** sends `POST`, streams its archive and keeps nothing on the server, so only `exportProject` with `save` leaves one to clear. The build and each backup there have their bin, and the exports a red **Clear All**: each asks first, naming what goes (*Delete the backup “…”?*); the build also has its download, and neither it nor its bin is offered when a finished build carries a kind of real key your role may not set, or does not say what it carries and your role may not set every kind (§9.16). An account no project is charged to, or anybody where the user interface keeps no storage, sees the card with Manage Space alone when it can read the build or the backups. A backup made or deleted, a build deleted or the exports cleared from this page re-measures the card. **New Project** makes a project left blank or started from one of the site templates, in a dialog of its own (§9.23). **Clone** opens prefilled with the source's name; **Import** reads the chosen archive's own name in the browser (its `config/project.json`, from the ZIP's directory, inflated with the browser's `DecompressionStream` — no library) and opens prefilled with it, or with the file name when the archive carries none. Each copy always gets a new id. **Export** opens a dialog first: its box *Include the build keys*, in the warning style, unticked each time the dialog opens and shown to whoever may set the project's OAuth keys or its API keys, decides whether the archive carries the project's build keys, its sign-in's and its APIs', the secrets included; unticked, the archive carries no key at all, and the preview keys never travel. Whoever may set one kind alone is refused while the project holds build keys of the other. A clone never carries the source's keys, its sign-in's or its APIs', nor its build or its saved exports: when the source had keys, a warning that stays until it is closed — after the reload too, when the clone is switched to — names the providers whose keys must be created on the clone's OAuth providers page, for the clone's own addresses, and the APIs whose key must be entered again on its APIs page. An export and a clone also leave out any other file of the project's `data/` named for a kind of key, such as a copy somebody kept beside it (`api-keys.old.json`); a backup keeps it. **Rename** (`renameProject`) opens prefilled with the current name; it is enabled once `listProjects` has answered with the edited project. **Restore** lists the project's backups, the × at the list's top right closing it; each backup has its own **Restore** and its bin, each asking first, naming the backup. The restore's question holds the warning and two boxes (back up the current project first; delete this backup once it is restored), and the restore runs with it open: a refusal, such as the storage quota, stays in it in the server's words. **Clone** and **Import** each offer to switch to the new project, ticked by default, as **New Project** does. Deleting a project asks first, naming it. When an action reloads the page, its success message is shown after the reload. Each of these dialogs but **New Project**'s, which has pages, is the panel's one modal (§5.1) drawn the same way: it opens with the focus on its name field (Export's on its box, or on its **Export** button where the box is not shown; Restore's on its list, which the keyboard scrolls), its ×, its **Cancel**, Escape or a click beside it closes it, and the focus goes back to the button that opened it. On the site map card a language's line is a button, which a click or the keyboard opens and folds, and a route's ↗ shows when its link holds the keyboard's focus, as on hover; the card draws its routes, flags and coverage badges with the Sitemap page's own code (`core/sitemap-tree.js`). |
| **Command** (`command.js`) | Permission-filtered command index. An installation can decline to offer the console at all — see §9.17. |
| **Command form** (`command-form.js`) | Renders a dynamic form for any command you may run from `help` metadata, then executes it; a parameter `help` marks `secret` is a password field and never travels in an address (§9.17). The escape hatch into raw API. Withheld with the rest of the console when the installation turns it off (§9.17). |
| **History** (`history.js`) | Its own page at `/admin/history` — see §9.18. Browses `getCommandHistory` for the **currently edited project**, exports what is on screen as CSV, and clears the stored trail. The command history is per-project, so switching projects switches the trail. Actions that belong to no project (creating or importing one, and what you do about your own memberships) are recorded server-side but are not shown here; see *Command history storage* in `COMMAND_API.md`. Signing out is recorded in the security log. As shipped, for an admin and the owner only. |
| **Settings** (`settings.js`) | System information (QuickSite's version, from the `VERSION` file as the footer's is, and how many commands `help` documents), the caller's permissions in the project they edit, drawn with the page (§1: their role, a sentence on what it does, or *Custom role* for one the panel has no sentence for, and the commands they may run), admin preferences (keyboard shortcuts, toast duration), and the number and default name of the browser’s saved AI connections. |
| **AI connections** (`pages/ai/ai-connections.js`) | The browser's AI connections, cloud (a key of your own) and local, that the Workflows tool calls — see §9.21. No command: the connections live in this browser (§6). |
| **My account** (`account.js`) | The caller's own account — its sessions, change password, sign out everywhere, delete the account. See §9.13. No command: each is an operation of the account door. |
| **Agent access** (`agent-access.js`) | The AI assistants a person lets work in their name: connect one, compare its number, see what each does, end it. See §9.24. No command: each is an operation of the account door. |
| **My memberships** (`memberships.js`) | Your own memberships: the projects, the invitations, your join requests and proposals, the notices — see §9.12. |
| **Project members** (`members.js`) | The edited project's roster, queue, invitations and join policy — see §9.12. |
| **APIs** (`apis.js`) | External API registry, and the keys its APIs ask for — see §9.1. Commands: `listApiEndpoints`, `addApi`, `editApi`, `deleteApi`, `setApiKey`, `testApiEndpoint`; `listStorageItems` for the storage-key picker. |
| **OAuth providers** (`oauth-providers.js`) | The sign-in providers the installation offers and this project's keys for them — see §9.22. Commands: `listOAuthProviders`, `setOAuthCredentials`. |
| **Media** (`assets.js`) | Media browser + uploader — see §9.15. Commands: `listMedia`, `uploadMedia`, `editMedia`, `deleteMedia`, `editFavicon`; for a picture's alt text, the one list of the site's words (§9.20), `setTranslationKeys`, `deleteTranslationKeys`. |
| **Sitemap** (`sitemap.js`) | Route tree (add and delete a route, its layout, its resolvers), reachability, and the sitemap file — see §9.8. |
| **Social previews** (`social-previews.js`) | The card a shared link of the site gets on each platform, drawn for a computer or a phone, and the site's and each page's values it is drawn from — see §9.19. Commands: `getSocialPreview`, `setSocialPreview`. In the Advanced menu's **Site** group. |
| **Translations** (`translations.js`) | A site's words in every language side by side, and its languages — see §9.20. Reads through the one list of the site's words (`QSSiteWords`); commands `setTranslationKeys`, `deleteTranslationKeys`, `addLang`, `deleteLang`, `setDefaultLang`, `getLanguageList` for the languages to add; for the language switch's offer, `findComponentUsages`, the update-lang-switch workflow through the admin helper, and `deleteNode`; `checkStructureMulti` read for the question before a removal down to one language. In the **Site** group, simple and advanced. |
| **Storage** (`storage.js`) | The site's browser-storage registry and its cookie consent — see §9.10. |
| **Privacy** (`privacy.js`) | What the site sends to APIs and sign-in providers, the outside servers it loads from or links to, and its privacy policy — see §9.11. |
| **Builds** (`builds.js`) | The project's single build — create, download, delete, and how much room is left for the next one. See §9.16. Commands: `getBuild`, `build`, `downloadBuild`, `deleteBuild`. The storage figure comes from `/admin/api/space-usage`, not from a command. |
| **Embed security** (`embed-security.js`) | Read-only view of the install-wide iframe embed policy via `getIframeSandbox`. The policy is set at deployment (`<secure>/management/config/embed-policy.json`), not from the panel. An installation can hide the page (setup item 11, `embed-security.php`, `qs_embed_security_shown()`; absent, it is shown): it leaves the menu and says it was turned off, while the policy stays in force and `getIframeSandbox` keeps answering every role that holds it. |
| **Optimize** (`optimize.js`) | UI for the CSS Refiner library; runs analyzers, presents diffs, applies edits via `editStyles` / `setRootVariables`. **Auto-Refine Safe** asks first, in the panel's one modal (§5.1), listing what the safe analyzers would change: the focus on its apply button, and back on Auto-Refine Safe once it closes; its ×, **Cancel**, Escape or a click beside it leaves the stylesheet as it is. |

### 9.1 API Registry (/admin/apis)

Per-project registry of external HTTP APIs. The user declares APIs
once in this admin page; runtime `QS.fetch(...)` on the public site
resolves them by ID and substitutes parameters at call time.

**Storage**: `secure/projects/<project>/data/api-endpoints.json`,
managed by `secure/src/classes/ApiEndpointManager.php`.

**Runtime config** (auto-regenerated on every CRUD): the manager
writes the project's own `public/scripts/qs-api-config.js` which exposes
`window.QS_API_ENDPOINTS = { "<apiId>": { baseUrl, auth, endpoints } }`.
Pages include this script whenever the project has the file (see
`qs_runtime_handoff()`, which `PageManagement::render()` calls).

**The token source** of an API with a bearer, API-key or basic auth type says where the token comes from, as `<location>:<name>`.
The location list offers each auth type what reads it, and the server refuses any other pair:

| Auth type | Locations | Who reads it |
|---|---|---|
| `bearer`, `basic` | `localStorage`, `sessionStorage` | `QS.fetch` in the browser. The server's own call does not read a location: it sends the session's token, and a served page passes none. |
| `apiKey` | `header` | The server, which sends the project's saved key (*An API's key*, below) in the named request header (`header:X-API-Key`). The browser sends no API key. |
| `cookie`, `none` | none | Nothing to read: the browser owns a cookie. What a server call forwards is in §9.5. |

For **localStorage** and **sessionStorage** the name is a storage key, taken from the storage-key picker (§9.10) with the location
as its scope; the refresh token's source is always one of these two. For **header** the name is typed. Switching the location away
and back finds what it held, and nothing is carried over to another location, except a storage key between the two that name one.
An API saved untouched keeps its source as it was. A saved source its auth type does not read opens on the first location with no
name, and an API with no name is not saved, and a toast says why.

**What the form does not show, it keeps.** Save sends the whole `auth`, and `editApi` replaces it, so what no field shows goes back as
it was: a cookie API's `csrf` (§9.5), for one. The server keeps only the keys a runtime reads, and drops any other when the API is saved. A new type takes none of it, because it was written for the old type, and the page says
what went.

**An API's id is fixed once it is saved.** Endpoints, pages and interactions refer to an API by its id, so the form shows it read-only on
an edit. Another id is a new API.

**A card opens and folds** on a click on its header, or with the chevron at its start, a button of its own for the keyboard.

**An API's key** is typed on the API's card, by somebody who may set the project's API keys (`setApiKey`: as shipped, an admin and the
owner). The card of an API whose calls carry one, because its own auth is an API key or one of its endpoints' is, opens on **API key**: two
forms side by side, one under the other where the room runs out.

| Form | Where its key goes |
|---|---|
| **Preview key** | Sent by the server for this project's pages on this installation, and for a test of an endpoint |
| **Build key** | Carried by a build to the deployed site, when the build is asked to include the real secrets (§9.16) |

A key is saved for one server, the scheme, the name and the port of the API's address, and is sent there and nowhere else, in the header
the token source names. It goes as it was typed: when the API wants a word before the key (`Bearer`, `Token`), the word is typed too. Once
saved it is never shown again, by the page or by any answer: **Save** puts another in its place, and the bin deletes it, asked first. Each
form says where its key stands:

| The card says | It means |
|---|---|
| *Not saved: pages that call this API answer an error.* (the preview key), *Not saved.* (the build key) | There is none |
| *Saved for* and a server | The calls to that server carry it |
| *Saved for* one server, *so it is not sent to* another. *Save it again for this address.*, a warning | The API's address is on another server than the key's. The key is kept, and is sent again if the address comes back |
| *Saved for* a server, *and not sent to this address.*, a warning | The API's address takes no key (below) |
| *Saved, but no call to this API sends a key.* | The API's auth asks for none. The key stays there to be deleted |
| *Not known: the project's keys cannot be read.* | The project's file of keys is closed to PHP, or is no valid JSON. A warning above the cards says which, and no key can be entered until it is mended |

**An address takes a key** when it is `https`, so that nobody on the way reads the key (plain `http` on a development installation), and when
it names one server plainly, with no user name before the host for one. Where the address takes none, the card says why and has no field.

**Moving an API to another server** moves no key. Once its address is saved, in the form or by an import, a warning names the API and the
keys to save again: it stays until it is closed, or until no saved key is held back. A key typed while somebody else changes the address is
not saved, and the card, read again, says so. The page's **Export** says nothing of the keys, and an import brings none.

**The Auth Token row** on a card holds what a test of a `bearer` or a `basic` API sends in the place of a visitor's own credential, kept in
this browser (§6). A `cookie` call carries no token and an API key is the project's, so an API of another type shows the row only for an
endpoint of its own that takes a token, and the row names that token.

**A test of an endpoint that asks for an API key** goes with the saved preview key, to the server it was saved for and to no other, as a
page's call does: whoever may test an API uses a key they cannot read. **Type a key for this test**, in the dialog, takes another in its
place, sent with that test alone and kept nowhere. It is for the server the page shows for the API: where the test goes to another one,
because somebody changed the address meanwhile or because a path moves the call, or where the address takes no key (above), nothing is
sent. The answer says which of the two keys went. With neither to send nothing goes out either: the dialog says *Not sent*, and why. A
credential the API repeats in its answer, in a header or in the body, as it is or as JSON, HTML or an address spells it, is shown `***`
(from eight characters).

**What a rank sees.** The page opens for whoever may read the registry (`listApiEndpoints`, editor and up). **Add API**, **Import**, a
card's add, pencil and bin, an endpoint's test, pencil and bin, and the token row show only to a rank that can run them (`addApi`,
`editApi`, `deleteApi`, `testApiEndpoint`, admin and up), and with no action on a row there is no Actions column. Somebody who may not set
the keys reads where the preview key stands and nothing of the build's: *Only someone who may set the project's API keys can enter one.*
This is what the page shows: the commands' own refusals stay the authority.

**A bin asks first.** The question names the API or the endpoint (*Delete the API “Shop”?*, saying how many endpoints go with an
API, and that its saved keys do and cannot be read back), and its red **Delete** deletes with the question open: a refusal stays in it, in
the server's words.

**The page's dialogs** (an API, an endpoint, a test, the import) are the panel's one modal (§5.1), and the page behind does not scroll
while one is open. Each opens with the focus on the first field a person fills: an API's id, or its name on an edit, the id being
fixed; an endpoint's id, or its **Response Schema** when a test's draft opens the form; a test's first request field, else **Run**;
the import's JSON, and each screen's first control when **Next** or **Back** changes the screen. Its ×, its **Cancel**, Escape or a
click beside it closes it, and the focus goes back to what opened it; an open list (a token source's picker) takes Escape first. A
test has its × alone.

**A token only ever comes from the project's own namespace.** `QS.fetch` reads a token's key under `qsp_<projectId>_`, whatever the
source names, so a key written with no prefix or another project's slot named whole is never read, and a page that does not know its
project sends no token and stores none.

**Endpoint schema** (fields the modal exposes):

| Field | Purpose |
|---|---|
| `id` | Identifier: starts with a letter or digit, then letters, digits, hyphens or underscores, in either case. Ids are compared exactly, so `Get-Post` and `get-post` are two endpoints. The form can change an id, and every reference follows. |
| `name` | Human label shown in the picker. |
| `method` | `GET / POST / PUT / PATCH / DELETE`. The server makes a call with no other: another one, written by an import or by hand, is a wrong setting (§9.7). |
| `path` | Relative to API `baseUrl`. May contain `:placeholders` (see below). |
| `parameters` | Optional array of `{ name, type, required }` in the form; the server also accepts a `description` (an import writes one), which the form does not show and a save keeps: each row starts from the parameter it was opened with, its name, type and **Required** put over it. Type ∈ `string / number / integer / boolean`. |
| `auth` | What a call to this endpoint carries (below): `none / inherit / required`, or an auth object. Inherits from API-level auth by default. |
| `callableFrom` | `client` / `server` / `both`, or absent for auto-derive. Server-only endpoints are **filtered out of `qs-api-config.js`** each time it is written (clients literally can't call them). Auto-derive rule: `apiKey → server`; everything else → `both`. Set explicitly in the form via the "Callable from" select; "Auto" shows a live preview of the derived value. |
| `requestSchema` | Optional JSON Schema for POST/PUT/PATCH bodies. Drives the test modal's dynamic form. |
| `responseSchema` | Optional JSON Schema. Drives the response-bindings picker (componentList / count / etc.). A test can draft one (below). It is public: it travels in the client's config. |

**What a call carries.** An endpoint's `auth` means one thing to the server's call, to `QS.fetch` and to the Test panel:

| `auth` | A call carries | The endpoint's row shows |
|---|---|---|
| absent, `inherit` | The API's auth | The API's auth type |
| `required` | The API's auth (nothing, on an API with none) | The API's auth type, or `required` on an API with none |
| `none` | Nothing | Nothing |
| an auth object (`{type, tokenSource}`) | Itself | Its type |

Anything else is refused when saved; the server's call and a test under it do not go out, and the browser's goes out with no credential. The form offers the three words and shows an auth object as
an option of its own, which Save keeps; an object is set through `editApi`. An endpoint's own `auth` reaches the browser in
`qs-api-config.js` when it differs from its API's. `none` under an API-key API stays server-only unless `callableFrom` says otherwise.

**Path templating** — `:name` placeholders in the `path` are
substituted at fetch time, in a registered endpoint's path and in a direct
URL alike. A name that stands twice is filled at both places, and is not sent
again with the other options. Example:

```
path:       /users/:id/posts/:postId
parameters: [{ name: "id", required: true }, { name: "postId", required: true }]
call:       QS.fetch('@my-api/get-post', 'id=42', 'postId=7')
result:     GET <baseUrl>/users/42/posts/7
```

Validation rules (`ApiEndpointManager::validateEndpoint`):
- The endpoint ID cannot be `0`.
- Every `:name` in `path` must appear in `parameters`.
- Parameter names start with a letter, then letters, digits or underscores; no duplicates.
- Unknown types or shapes are rejected with a clear message.
- `auth` is one of the values above.
- `headers`, a map set through `editApi` that the form does not show, sent by the server on a call and on a test: each name is an
  RFC 7230 token, each value text with no CR, LF or NUL, and no name may be `Host`, `Content-Length`, `Transfer-Encoding`,
  `Connection`, `Authorization`, `Cookie` or the header that carries the API's key; nor `Range` on an endpoint called with a key, as a
  part of an answer can hold a part of the key. The same check runs before any request is built, because a registry can arrive by import
  or by hand, and a request that fails it is not sent.

**A test response becomes a draft response schema.** Response Mapping needs a schema, so a test that answered 2xx with a JSON body
offers **Draft a response schema from this** under the response. A failed call, an error's body and a non-JSON body offer nothing:
an error's shape is not the response's. A JSON answer with no field to draft from (a single value, null, empty) says so instead.

The offer closes the test and opens the endpoint's form with the draft in its **Response Schema** field, not saved; **Save** is the
form's own, with its own checks, and **Cancel** leaves everything as it was. Where a schema is already saved the panel asks first,
and on a no the test stays as it is. The draft is what one response can show, and the words beside the field name what it cannot:

- Nothing is marked `required`, and a field absent from this response looks as if it does not exist.
- An empty list or object has no item shape, and the two read the same here: the test's answer comes through PHP.
- A null has no type: written as `null`, for the author to change. Beside another type a null stays out of `type`, and is named.
- A field in some of a list's elements, and a field whose type differs between them, are kept and named. A list's item shape is the
  union of the elements read.
- A saved schema is public, so the draft holds types and names and **never a value**: no `example`, `default`, `enum` or `format`.
- A name can be data too. An object keyed by what look like ids, addresses, dates or tokens, or with more than 100 names, is written
  with `additionalProperties` describing its values and none of those names. Every other name stays, so the words ask the author to
  read them before saving.
- A name that is part of a JavaScript object (`__proto__`, `constructor`, `prototype`) cannot be read back by the page: it is left out
  and named.
- A body read past 16 levels or 100 list elements stops there, and says where. A deeper body than PHP can decode (512 levels) arrives
  as text, and offers nothing.

A list, or an object keyed by data, at the top of a response is a valid schema, but Response Mapping binds a named field, so it has
nothing to offer such an endpoint, and says so.

**What an omitted parameter leaves behind**

A missing **required** parameter rejects at runtime, and the console names it; the visitor sees no toast.
The test panel is the exception on purpose: it leaves `:name` in the URL it
reports, because seeing it there is how the omission surfaces in a panel whose
job is to show you the request.

A missing **optional** parameter is *removed*, so the request stays valid:

| Path | Omitted | Request |
|---|---|---|
| `/listFile.php/nameContains/:nameContains` | `nameContains` | `/listFile.php` |
| `/users/:id` | `id` | `/users` |
| `/users/:id/posts` | `id` | `/users/posts` |
| `/files/file-:id.json` | `id` | unchanged — see below |

The rule: the placeholder's segment is dropped, and the segment before it goes
too when it is a literal equal to the parameter's name. That second half is the
key/value path-pair convention (`/endpoint.php/key1/value1/key2/value2`) —
dropping only the value would leave a dangling `/nameContains/`, which most APIs
read as "this filter, empty" rather than "no filter". It fires only on a name
match, so an unrelated literal like `users` is never removed. A placeholder that
is only *part* of a segment is left alone, because removing half a segment has no
defensible meaning.

One rule, two implementations that must agree: `qs_api_substitute_path()` in
`secure/src/functions/apiRegistry.php` (used by the test panel and the
server-side resolver) and `substitutePath()` in `secure/src/runtime/qs.js` (the
browser).

Direct-URL mode is deliberately excluded: `QS.fetch('GET', 'https://…')` has no
`parameters` list to say what is optional, and the author typed that URL by hand,
so a colon in it is far more likely to be theirs.

Non-placeholder `opts` keys (anything not in
`{body, onSuccess, onError, silent, _auth, _endpoint, _baseUrl, toastSuccessKey, toastErrorKey, noBindings}`) get appended
as query-string parameters. Example:
`QS.fetch('@my-api/users', 'page=2', 'sort=name')` →
`GET <baseUrl>/users?page=2&sort=name`.

**`baseUrl` cleanup**: trailing `/` or `\` is stripped before
storage / validation, so a Windows-paste like `"http://test.api\\"`
round-trips cleanly.

**Import**: two-screen modal (paste → preview → confirm). The paste
screen accepts JSON in three shapes; the detector inspects the
top-level keys and picks the appropriate converter:

| Detected when | Format | Notes |
|---|---|---|
| Top-level `apis: {...}` | Native | Pasted as-is. The shape exported by the page's Export button. |
| Top-level `openapi: "3.x"` | OpenAPI 3.x | Converted by the OpenAPI converter (below). |
| Top-level `swagger: "2.0"` | Swagger 2.0 | Detected and explicitly unsupported — the paste screen says so and points the user at `converter.swagger.io` to convert to 3.x first. |
| Top-level `endpoints.{public, secured, ...}` | File-manager | Each group becomes its own API, its id always `test-api-<group>` and its display name `<api_name> (<group>)` from the document's own `api_name` (defaulting to `Test API`); bearer/basic/apiKey auth derived from the group's `authentication.type`; `:placeholders` rebuilt from each endpoint's declared parameters + `route_format` (a `"path segments"` hint turns a `name` parameter into `/name/:name`), and an endpoint that already carries a `:placeholder` keeps it. |

**OpenAPI 3.x converter** (`openapi-converter.js`). Maps an OpenAPI
document to one QuickSite API + one endpoint per `paths.<path>.<method>`:

| OpenAPI field | QuickSite field | Notes |
|---|---|---|
| `info.title` | API `name` | Slugified into the `apiId`. |
| `servers[0].url` | API `baseUrl` | Relative URLs surface a dedicated input in the preview (must be made absolute before Import). |
| `components.securitySchemes` | API `auth` | Most-used scheme wins; first-mappable becomes the API auth. apiKey-in-header → `apiKey` + `tokenSource: 'header:<name>'`. http-bearer / oauth2 / openIdConnect → `bearer`. http-basic → `basic`. apiKey-in-cookie → `cookie` (with a "verify Pattern X" warning). apiKey-in-query maps to nothing: QuickSite does not send a key in a URL, where it lands in every log on the way. The API imports without that auth, and a note says what the author can do. |
| `paths.<p>.<method>.operationId` | Endpoint `id` | Slugified to dash-case. Falls back to `<method>-<slugified-path>` if absent. Collisions append `-2`, `-3`, ... and are noted in the preview. |
| `paths.<p>.<method>.summary` | Endpoint `name` | Falls back to `operationId`, then to `<METHOD> <path>`. |
| `paths.<p>.<method>.description` | Endpoint `description` | |
| `paths.<p>.<method>.parameters[in=path \| query]` | Endpoint `parameters[]` | `in: header` is dropped (QuickSite carries headers at the API level via `auth.tokenSource`); the count is surfaced in a note. `$ref` parameters are resolved against `components.parameters`. |
| `paths.<p>.<method>.requestBody.content.<media>.schema` | Endpoint `requestSchema` | First declared content-type wins (`application/json` preferred). `$ref` is inlined; `allOf` is merged into a flat object schema; `oneOf` / `anyOf` are skipped with a note. |
| `paths.<p>.<method>.responses.2xx.content.<media>.schema` | Endpoint `responseSchema` | Status preference: `200` → `201` → `202` → `204` → `default` → any other 2xx. |
| `paths.<p>.<method>.security` (vs spec-level `security`) | Endpoint `auth` | `inherit` when the operation references the picked API scheme. `none` when effective security is empty (op explicitly `[]` or no security anywhere). `required` when the operation references a different scheme — the preview notes which alternates were seen. |
| `example:`, `examples:`, `x-example:` in a schema | Copied | Left out where it may hold a credential: when the property, or one above it, bears a name a secret stands under, and when the example itself holds one (a whole object's, with its `password`, or the same written as JSON in a text). It goes whole, never half. The names are the command log's own list ([COMMAND_API.md](COMMAND_API.md), *What is recorded, and what is stripped*): `password`, `X-Api-Key`, `id_token`, and `token_type` or `session` as well, since the name is judged and not what stands under it. The example alone goes: the type, `required`, `enum` and a default stay, so a password written as a `default` is copied. Kept-vs-stripped counts appear in the preview. |
| `$ref: "#/components/..."` | Inlined | Local refs only; external URL refs are skipped with a note. Cycles are broken by emitting an empty-object placeholder so a circular schema doesn't infinite-loop. |
| `xml` metadata on schemas | Dropped | OpenAPI-specific; meaningless to QuickSite. |

**Preview screen** (after the converter runs):

1. **Summary line** — detected format, API count, endpoint count, and notes (alternate auth schemes, dropped header params, schema-example counts, slug collisions, a token source whose key is not declared, etc.).
2. **Base URL fixer** — appears when any API has a relative `baseUrl`. One labeled input per affected API; edits mirror live into the JSON dump; Import is blocked until every baseUrl matches `http(s)://`.
3. **Tree view** — one section per API. The header has a select-all checkbox, the API name + ID, and a count badge that reads `19 endpoints` when all are selected and `15 / 19 endpoints` when partial. Each endpoint row shows: a checkbox (default checked), method badge, endpoint ID, path, auth indicator (`public` / `🔐 inherit (bearer)` / `🔐 required`), and `req` / `resp` chips when the endpoint has schemas attached. Unchecked endpoints are dropped at Import.
4. **Advanced: raw JSON** — collapsed by default. The full converted JSON, editable. Edits here take effect on Import alongside the tree-selection state.

**After import** — the converter is intentionally lossy in a few places
that need authoring on top:

- **Response bindings** (which fields feed which DOM selectors / state stores) are project-specific and authored in the visual editor — the imported schemas drive the binding picker, but no bindings are emitted.
- **OAuth handler config** — when a security scheme is `oauth2` or `openIdConnect`, the converter sets the API auth to `bearer` (oauth2 yields a bearer token at runtime). Set the token source, and the refresh endpoint if the API has one, in the API edit form.
- **Auth token storage** — the converter sets sensible `tokenSource` defaults (`localStorage:token` for bearer, `localStorage:basicAuth` for basic, `header:<name>` for apiKey). The token a test of a bearer or basic API sends is entered in the registry card's Auth Token field, and kept in the browser under the panel's own key, one per project (§6), where no page of any project reaches it; an API key is entered on the card once the API is there (*An API's key*, above). A storage key an import names is not declared by it: declaring one needs a category only the author can choose, so the preview's notes name each API whose source is an undeclared key, in every format, and say what to do, and the storage-key picker says so when the API is opened.
- **Alternate security schemes** — endpoints flagged `auth: 'required'` (different scheme from the API default) carry the API's credential until refined, and nothing while the API has no auth. The preview's notes name which schemes were seen.
- **What the server refuses** — a refused endpoint stays out of its API, and a toast names the API, the endpoint and why. An API that already exists is replaced in one `editApi` call, which the server takes whole or not at all: a refused import leaves the API as it was, and only what referred to an endpoint it leaves out goes with it.

### 9.2 Component list binding

A response-binding render mode that fills a container with one cloned
component instance per item of an array response field. The component
template acts as the per-item shape; a `fieldMap` says which API field
feeds which template variable, with optional enum resolution.

**Where it lives in the UI**

The picker is part of the editor's **Interactions** tool, in its Add
Interaction form (per-element event handler authoring). Component-list mode appears when:
- The interaction is in **Action Type: API Call** (not Function).
- The selected endpoint has a `responseSchema`.
- The selected field is an `array`.

Then a **render-mode radio** appears below the field picker:
`( ) data-bind template   ( ) Component per item   ( ) Count`.
Picking "Component per item" reveals: component selector + fieldMap
table + data-bind coverage warning + empty-text input.

**Picker mechanics**

| UI | Behaviour |
|---|---|
| Field dropdown | Dot-paths are supported. Recurses into `type: object` properties (`data.commandsList` etc.). Arrays terminate recursion — their item shape drives the fieldMap. |
| Component dropdown | Populated from `listComponents`. |
| FieldMap table | One row per target var. Target vars = union of `{{placeholder}}` keys + `__enums__` short keys in the component template. "From" column auto-defaults to name-match against the array's `items.properties`; user can override. "Enum" column shows a checkbox for vars declared in `__enums__`, pre-checked with the fully-qualified `<componentName>.<shortKey>` name. |
| Warning banner | Yellow banner when one or more fieldMap target vars are missing a `data-bind="<var>"` attribute on the component template. The `{{<var>}}` placeholders are server-resolved once at hidden-template render time; the runtime needs `data-bind` to know which DOM nodes to update on each cloned item. |
| Empty-text input | Optional. Rendered as a `<p class="qs-list-empty">` in the container when the API returns an empty array. |

**When the picker cannot offer a binding, it says so**

Three conditions would otherwise produce nothing at all — no rows, no radios, no
message — which reads as a broken panel rather than a missing prerequisite. In
the first two the picker explains instead; in the third the page's console does:

| Condition | What you see |
|---|---|
| The endpoint declares no `responseSchema` | The Response Mapping section still appears, carrying the reason and where to fix it (the API Endpoints page → the endpoint → Response schema). The Add Mapping button is hidden — every field the picker offers comes from the schema, so there is nothing to choose. |
| The selected field is not declared `array` | A note under the row naming the type it *is* declared as. List and Component per item need an `array`. A Count on a number or integer keeps its format controls. |
| The fetch runs in direct-URL mode | `QS.fetch('GET', 'https://…')` carries no endpoint, so bindings never run. When the URL matches a registered endpoint that has bindings, the console says which one and how to call it (`QS.fetch('@api/endpoint')`). An unrelated direct URL stays quiet. |

The field list is exactly what the saved schema declares: a test of the
endpoint on `/admin/apis` offers a draft schema to review (§9.1), and nothing
is offered here until a schema is saved.

**Persisted shape**

The picker writes its complete rows (a field and a selector) to the endpoint's
`responseBindings` array via `editApi`, when at least one row is complete, so the Response Mapping section is offered only to a role that may
run `editApi`: for another role it does not show, and Save writes the
interaction alone. A binding that sets an attribute (its **Attribute** field) names
one an author could write on the page: an event handler (`onclick` and the
like), `srcdoc`, any `data-consent-*` name (what a click on the consent
banner records) or a malformed name is refused, and the save stops with
*Error saving bindings* naming the binding. The browser holds every binding
to the same rule, and writes no `meta`'s `content` or `http-equiv` and no
`iframe`'s `src` or `sandbox` either (a binding names no tag here), as described for `data-bind-attr` in §9.6. Component-list
bindings have this shape:

```json
{
  "field":      "data.commandsList",
  "renderMode": "componentList",
  "container":  "#commands-list",
  "component":  "component-command-card",
  "fieldMap": {
    "name":         { "from": "name" },
    "desc":         { "from": "description" },
    "method_text":  { "from": "method", "enum": "component-command-card.method_text" },
    "method_class": { "from": "method", "enum": "component-command-card.method_class" }
  },
  "emptyText": "No commands found"
}
```

**Page-side setup**

The page needs three things:

1. A **container** with a stable id matching `binding.container`
   (e.g. `<div id="commands-list">`).
2. **Inside it**, a **hidden component instance** marked as the
   template via call-site `params`:
   ```json
   {
     "component": "component-command-card",
     "data": { "name": "—", "method": "get", ... },
     "params": { "data-list-template": "true", "style": "display:none" }
   }
   ```
   A served page and a build merge these call-site params into the
   component's root the same way, through one function
   (`qs_component_call_params()`) — class concatenates, style
   concatenates, everything else overrides. This is what makes the
   first child of `#commands-list` discoverable by `qs.js`'s
   `[data-list-template]` lookup AND invisible until cloned.
3. The component template must declare `data-bind="<varName>"` on the
   elements the runtime should update. The picker warns when a
   fieldMap target lacks a matching `data-bind` — the binding will
   save fine, but the runtime won't be able to find the slot.

**Authoring `data-bind` on a component**

The picker stops at writing the binding. A `data-bind` attribute is added
to a component template in the component's JSON, or with the visual
editor's attribute controls while the component is open for editing. When both
text content AND an attribute need to be bound on the same conceptual
element, use a nested element pair (outer = attribute via
`data-bind` + `data-bind-attr`, inner = text via `data-bind`):
`{"tag": "a", "params": {"data-bind": "url", "data-bind-attr": "href"}, "children": [{"tag": "span", "params": {"data-bind": "name"}}]}`.

**Runtime flow**

```
QS.fetch resolves the endpoint                  (secure/src/runtime/qs.js)
   ↓
applyBindings(data, responseBindings)
   ↓  binding.renderMode === 'componentList'
renderComponentList(container, items, fieldMap, emptyText)
   ↓  per item: walk fieldMap → build mapped object
           if spec.enum: mapped[var] = QS.enum(spec.enum, raw, raw)
           else:         mapped[var] = raw
   ↓
clone the cached [data-list-template] node, drop the marker + display:none
   ↓
populateTemplate(clone, mapped) — existing data-bind walker
   ↓
container.appendChild(clone)
```

The hidden template is cloned once (cached per container) and
populated per item. The clone has the `data-list-template` attribute
removed and inline `display:none` stripped before insertion.

**Enum resolution**

`spec.enum` names a fully-qualified entry in `window.QS_ENUMS`
(populated by `qs-enums.js`). `QS.enum(name, value, fallback)`
returns the mapped value if found, else the fallback, else the raw
value (with a `console.warn` when the named table is missing). The
runtime is forgiving — a stale binding doesn't break the page.

**Generation of `qs-enums.js`** is documented in `docs/ARCHITECTURE.md`
under "Enum sync".

### 9.3 Count binding

A response-binding render mode that writes the count of a fetched
value into a target element, optionally as a translated sentence with
zero/one/many branching and `{n}` substitution.

**Where it lives in the UI**

Same picker as component list — when the binding's field is an
array, the render-mode radio shows three options: `data-bind template`,
`Component per item`, **`Count`**. A Count saved on a field that is a number
(a total the API gives) shows Count alone, with its settings. A new row on such
a field is an ordinary binding. Picking Count reveals:

- **Target** — the `selector` field is the element whose
  `textContent` gets the count. Reuses the same searchable picker
  as other binding modes.
- **Format** sub-radio:
  - `Just the number` — writes the count number verbatim.
  - `Translated sentence` — picks one of three translation keys
    based on the count and substitutes `{n}` with the number.
- **Sentence pickers** (when Format is Translated sentence): three
  textKey pickers labelled Zero / One / Many. Uses the same shared
  `QSComplexWizard.createTextKeyPicker` primitive — searchable, with
  inline "Create" form. They start **empty**: the keys are the author's own,
  and a pre-filled key that resolves in no project renders
  `{translation missing: …}` on the visitor's page.
- **Save-time check** — `editApi` answers with `countKeyWarnings`, one entry
  per sentence key that does not resolve, naming the key, where it is used,
  and which languages lack it. The picker raises it as a toast, grouped by
  language. It is a warning and never a refusal: authoring the binding before
  the key is a normal order to work in, and a key present in `en` but
  forgotten in `fr` is the miss worth catching.

  ⚠ Expect it on a freshly created key. The create form writes the value you
  type into the language you are editing and **nothing** into the others, and a
  key a language does not hold (or holds empty) is untranslated everywhere in the
  engine — so a new key is genuinely unresolved in every other language, and
  `/fr/` really would render `{translation missing: …}`. The warning names what
  is left to type rather than reporting a fault.
- **Fallback** — number used when the field is `null`, `""` or `false`, or a
  number that is `NaN` or infinite. Defaults to 0. A real `0` is a count and is
  written as 0; a field the response does not carry leaves the target as it is.

**Count semantics**

| Value type | Count |
|---|---|
| Array | `value.length` |
| Finite number | the number itself, **`0` included** |
| null | fallback |
| undefined (the response does not carry the field) | not bound: the target keeps what it shows |
| `""` / `false` | fallback |
| `NaN` / `Infinity` | fallback |
| any other truthy (object, non-empty string, `true`) | 1 |

A number is already a count, so binding an endpoint's `total: 97` writes
**97**. `fallback` means the value is missing or is not a count at all — a
genuine `0` reaches the zero branch and renders "No products".

**Persisted shape** (in `secure/projects/<p>/data/api-endpoints.json`)

Just-the-number form:

```json
{
  "field":      "data.commandsList",
  "renderMode": "count",
  "selector":   "#cmd-counter",
  "fallback":   0
}
```

Translated-sentence form — stores **keys**, not the resolved strings:

```json
{
  "field":      "data.commandsList",
  "renderMode": "count",
  "selector":   "#cmd-counter",
  "fallback":   0,
  "format":     "sentence",
  "zeroKey":    "home.commandsZero",
  "oneKey":     "home.commandsOne",
  "manyKey":    "home.commandsMany"
}
```

**Where the sentences come from**

The binding is split between the two artifacts along one line: whatever is
language-**independent** travels in the compiled config, whatever is
language-**dependent** rides the page.

`qs-api-config.js` carries the keys, verbatim — it is written once per
project, so any string resolved into it would be served to visitors of every
language.

```js
{
  field:      "data.commandsList",
  renderMode: "count",
  selector:   "#cmd-counter",
  fallback:   0,
  format:     "sentence",
  zeroKey:    "home.commandsZero",
  oneKey:     "home.commandsOne",
  manyKey:    "home.commandsMany"
}
```

The page carries the sentences, resolved for its own language and emitted by
the runtime handoff as one more `window.QS_*` block:

```html
<script>window.QS_COUNT_STRINGS={"home.commandsZero":"No commands",
  "home.commandsOne":"1 command","home.commandsMany":"{n} commands"};</script>
```

`qs_api_count_strings()` (`secure/src/functions/apiRegistry.php`) gathers
every sentence key the project's bindings name and resolves each through
`Translator::translate(...)`, so PHP remains the only translation engine. The
table is project-wide rather than per-page — which endpoints a page may call
is not statically known, and the whole set is a few short strings.

A key that resolves nowhere is still emitted, carrying Translator's
`{translation missing: …}` marker, so the author sees which key is missing
rather than a bare number.

The same split applies to a built site: `/en/` and `/fr/` of one build serve
one `qs-api-config.js` and two different `QS_COUNT_STRINGS` blocks.

**Runtime flow**

```
QS.fetch resolves                                (secure/src/runtime/qs.js)
   ↓
applyBindings(data, responseBindings)
   ↓  binding.renderMode === 'count'
renderCount(value, binding)
   ↓  n = computeCount(value, binding.fallback)
   ↓  if binding.format === 'sentence':
   ↓      key      = n === 0 ? zeroKey : n === 1 ? oneKey : manyKey
   ↓      template = window.QS_COUNT_STRINGS[key]
   ↓      output   = template.replace('{n}', String(n))
   ↓  else:
   ↓      output = String(n)
   ↓
elements.forEach(el => el.textContent = output)
```

Sentence-mode is forgiving: if the matching string is missing, the runtime
falls back to the raw number and emits a `console.warn` naming the key. A
binding that carries `zeroStr` / `oneStr` / `manyStr` is read as a last
resort, when the page's table does not hold the key, and renders that sentence
rather than a bare number.

### 9.4 Fetch picker (Action Type: API Call)

The structured authoring UI for fetch interactions in the JS panel.
Lives in `contextual-js.php` (template) and
`preview-js-interactions.js` (behaviour). Reached via Add Interaction
→ Action Type **API Call**.

**Top-level layout**

```
Event       [ onsubmit                                    ▼ ]
Action Type [ API Call                                    ▼ ]

── API ────────────────────────────────────────────────────────
Mode        ( ) From registry   ( ) Direct URL
[ registry mode shown ]                | [ direct mode shown ]
  API       [ test-api-public      ▼ ] |   Method  [ POST  ▼ ]
  Endpoint  [ list-files (GET)     ▼ ] |   URL     [ ...      ]
  Target    @test-api-public/list-files
[ Path params (only if path has :placeholders) ]
  :nameContains  [ value or #selector.value          ]
Body source       [ #form (hidden on GET / DELETE)   ]

▼ Advanced (collapsed by default)
  On success   [ form.contact.success    ▼ textKey ]  ☐ silent
  On error     [ form.contact.error      ▼ textKey ]  ☐ silent
  Post-fetch actions
    [ + Add action ]
      [ verb ▼ ] [ args... ] [×]
      [ verb ▼ ] [ args... ] [×]

Preview      {{call:fetch:@test-api-public/list-files,toastSuccessKey=form.contact.success}};{{call:hide:#form}}
```

**Mode toggle**

- **From registry** (default): pick from the project's API + endpoint
  catalogue. Picker writes `@apiId/endpointId` as the first arg.
- **Direct URL**: pick a method + type a URL (supports `{{lang}}` and
  `:placeholders`). Picker writes `METHOD,URL` as the first two args.

Both modes produce the same runtime call shape; QS.fetch handles them
via its `target.startsWith('@')` branch.

**Path params** (registry mode + direct mode)

When the selected endpoint's path (or the typed URL) contains
`:placeholders`, the picker auto-renders one row per placeholder. Each
row is a free-text input holding the value to put in the address (like
`42`): `qs.js` writes it there as typed, URL-encoded. Values are emitted
as keyword args, `name=value`.

The placeholder substitution happens client-side in `qs.js` (see
`docs/ADMIN_PANEL.md §9.1` "Path templating"). The picker just
surfaces the placeholders as configurable inputs.

**Body source**

Hidden when the effective method is GET or DELETE. qs.js puts a GET's
(or a HEAD's) fields in the query string, so a GET whose body source
holds a password field is not sent at all: the console says why.
Otherwise free-text — typically `#form-id`.
In a form and for grouped fields, fields with no answers are omitted. Outside a form, a standalone checkbox supplies a boolean and a standalone disabled field still supplies its value. JSON uses a list for repeated answers and
for any answered name ending in `[]`, with the brackets removed from the key.
If both forms of the name occur, their answers share that list. A single answer
without brackets stays a single value. GET and HEAD repeat the original field
name in the query string for each nonempty answer.
In options such as `next=/shop?size=m`, the first equals sign separates the key
from its value.

**Toast messages** (Advanced fold)

Two textKey pickers (success / error) + per-side silent checkbox.
A key becomes its words on the server, in the page's language: when the page is
rendered, or, in a one-language build, once when it is built. The
`TRANSLATABLE_KEYWORD_ARGS` table in `CallTransformer` names the keyword args that
hold a key (see `docs/ARCHITECTURE.md` for the metadata pattern). The handler a
visitor's page carries holds the translated **string**, not the key; the saved
interaction keeps the key, and so does a multilingual build's compiled page.
Multi-language works for free — the live render runs `CallTransformer::transform`
in the request's language, and a multilingual build's page looks each key up
(`qs_translated_call_argument()`) each time it is served.

`silent` opts out of BOTH success and error toasts (matches the
existing `silent=true` semantics in qs.js). The default toasts' words are
QuickSite's own, in the page's language (`visitor.toast.*` in
`<secure>/src/translations/<lang>.json`: *Success*, *HTTP 500* for a call
answered with an error status, *Request failed* for one that fails with none
(a network failure: never the browser's own message) — *Succès*, *Erreur
HTTP 500*, *La requête a échoué*; a language with no file takes English),
handed with each page
(`window.QS_VISITOR_WORDS`); a page that carries none shows no default
toast. `toastSuccessKey` and `toastErrorKey` show the author's own words. Per-side silent in the
picker UI is a UX convenience that collapses to the runtime's
single-flag model — if either side is silent, `silent=true` is
emitted.

**Post-fetch action list** (Advanced fold)

Authors chain steps that fire AFTER the fetch resolves. The list is
NOT stored alongside the main interaction — each row is persisted as
a **sibling interaction** on the same event. The shared
`CallTransformer::transform` then compiles the chain in storage order with
`await` between awaitable steps (see
`docs/ARCHITECTURE.md §9.0.1`).

On **Save** the fetch is saved first, then the list: the actions shown are
added in order at the end of the event, and only once every one of them is in
do the old ones go, the last first. So a refusal on the way loses none. When an
addition is refused, those this save had added are taken back; when a deletion
is refused, the save stops there. Either way the server's sentence is shown and
the form stays open with what you typed: **Save** again edits the same fetch and
finishes, whatever the refusal left. **Cancel** leaves the file as it is then,
and the list above the form shows it. An answer that is lost on its way (the
network drops) may leave an action written: it shows in that list too.

An argument left empty before another one keeps its place; the empty ones at
the end are left out. Choosing another element closes the form of an edit, and
nothing more is written.

Adding a row picks a verb from the available functions (excluding
`fetch` — chained fetches are unusual and easier to author as a
top-level sibling). Verb-specific arg inputs render via the same
`_createArgRow` helper used in Function-mode authoring.

**Edit semantics**

Saved interactions don't carry an explicit "authored in API mode"
marker. The picker detects the mode on edit:
- First param starts with `@` → registry mode.
- First param matches a known HTTP method → direct mode.

Kwargs are parsed back from the param tail: `body=...`, `silent=...` and
each path placeholder's `name=...` go to their form fields, and
`toastSuccessKey=...` and `toastErrorKey=...` to the two toast pickers.

**Toast keys on edit**: the saved interaction holds each toast's key as
written, and `listInteractions` answers it, so each picker opens on its
key. Saving writes what the pickers hold: a key left as it was is sent
again, and one cleared is dropped.

**Translatable-argument pattern (reusable)**

The metadata table for `fetch` is the first consumer:

```php
private const TRANSLATABLE_KEYWORD_ARGS = [
    'fetch' => ['toastSuccessKey', 'toastErrorKey'],
];
```

A verb whose keyword args hold a translation key adds one line to the
table. `CallTransformer::buildCallSegments` walks each call's args and,
whenever the keyword is in the list, leaves the value as a key to look up
in the page's language (`resolveSegments()`, or a multilingual build's
`qs_translated_call_argument()`; a one-language build resolves it when it is built).

Parallel path for translatable **positional** args (catalog-driven):
args declaring `inputType: 'translationKey'` in `qsVerbCatalog.php` are
resolved automatically at render time — no per-verb code change
required. See §9.9.7 + ARCHITECTURE §9.0.2 for the resolution mechanics.

### 9.5 Auth flows — Tier 1 (token persistence), cookie pattern, Tier 2 (refresh on 401), Tier 3 (magic-link), Tier 4 (OAuth)

Token-flow primitives across four tiers (persistence + refresh + magic-link + OAuth) plus the cookie auth type. Auth routes are author-owned, with `addRoute`'s conflict-detection acting as the safety rail.

#### `QS.saveToken(storage, key, path)` / `QS.clearToken(storage, key)`

Runtime verbs (qs.js) that move a value from the last fetch's
response into browser storage — and back out on logout.

| Verb | Args | What it does |
|---|---|---|
| `saveToken` | `storage` (`localStorage`/`sessionStorage`), `key` (storage key name), `path` (dot-notation into `QS._lastFetchResult`) | Reads the value, writes it to the project-namespaced slot for `key`, fires `qs:auth:saved` on `document`. |
| `clearToken` | `storage`, `key` | Removes that slot, fires `qs:auth:cleared`. |

`key` is always the **declared key name**, never the physical slot: `qs.js`
prefixes it with the project id (`qsp_<projectId>_<key>`) so projects sharing a
host cannot read each other's storage. `QS.storageKey(name)` returns the physical
slot if you need it for debugging. See §6 and §9.10.

Events carry `detail: { storage, key, tokenKey, value?, storageKey }` — `key` and
`tokenKey` are the declared name a listener matches on, `storageKey` the physical
slot. UI components that change with login state can listen on `qs:auth:saved` /
`qs:auth:cleared` and re-render.

Forgiving by design: invalid storage type, missing fetch result,
empty path resolution, or storage write failure → `console.warn` +
no-op. Doesn't throw. A failing saveToken in a chain doesn't abort
the subsequent steps.

**Typical login chain** (authored via the picker):

```
onsubmit:
  {{call:validate:event,#login-form}};
  {{call:fetch:@auth-api/login,body=#login-form}};
  {{call:saveToken:localStorage,authToken,token}};
  {{call:redirect:/dashboard}}
```

#### Picker auth-helper hint

The fetch picker auto-detects token-shaped fields in the selected
endpoint's `responseSchema` (`token`, `accessToken`, `refreshToken`,
`jwt`) and surfaces a one-click banner above the body source:

> Token field detected: `token`  &nbsp; **[+ saveToken("token")]**

Clicking pushes a pre-filled `saveToken` row into the post-fetch
actions list (`localStorage` / `<leaf-name>` / `<path>`). The user
can then edit the storage / key / path or remove the row.

The hint only shows in **Registry mode** (Direct URL has no
schema). Nested paths are supported — e.g. a response with
`data.accessToken` surfaces the button as `[+ saveToken("accessToken")]`
and the action's `path` arg is `data.accessToken`.

#### Cookie auth type (Pattern X)

The API form's auth type offers **`cookie`** —
**Cookie (browser-managed)**. Use when the API and the web app
share an origin and the API sets a session cookie on login
(legacy PHP/Rails/Django apps, internal admin tools). The web app's origin
is the one its pages answer on: the deployed site's, and in a preview the
installation's, or the project's own host's where it has one (ARCHITECTURE.md §7).

What it does: `QS.fetch` adds `credentials: 'include'` to the
underlying browser `fetch()` call. The browser owns the cookie;
no `tokenSource` plumbing, no `saveToken` call, no `Authorization`
header. The server's `Set-Cookie` header on login is
self-contained.

`credentials: 'include'` also works cross-origin if the server sets
the right CORS headers (`Access-Control-Allow-Credentials: true`
plus a concrete `Access-Control-Allow-Origin` — not `*`). A server that lists
the origins it accepts lists that same one, for the site and for its preview.

**A server call — what a route's resolver forwards**

A resolver's call under `cookie` carries the visitor's cookies as the request
brought them, within four limits. The Test panel's call carries none.

- **The engine's own cookies never leave**, on any surface and whatever the
  registry says: every name starting `qs_` or `qsp_` — the panel's language
  (`qs_admin_lang`), the shipped user interface's session (`qs_session`), the
  OAuth state store's session (`qs_oauth_session`), a preview's pass on a
  project's own host (`qs_preview`, `qs_preview_e`), what answers for a browser on
  its way to one (`qs_preview_ask_…`), an agent's pass to a project's pages, there
  and on an installation of one address too (`qs_preview_a`), and each project's own
  (`qsp_<projectId>_…`). Outside a build a name starting `__Host-` or
  `__Secure-` never leaves either (the shipped session's `__Host-qs_session`
  among them); in a build those are the site's own and the registry decides. A
  name is compared without case. No API has a use for one of these: the engine
  alone reads them. A deployer's own implementation of the user interface names
  its cookie with one of those prefixes to keep it home.
- **They go only to the API's own server.** The address that counts is the finished
  one, once the path and the values are in it; the same is asked for the session's
  token, on the server and in the browser. An endpoint whose path does not begin
  with a slash is a wrong setting, and is not called.
- **From a page served over `https` none goes over plain `http`**, on any
  surface: a browser would hold a `Secure` cookie back from that call, and a
  server cannot tell which ones are. A proxy's `X-Forwarded-Proto` counts where the
  deployment declares `QS_HTTPS_ONLY` (ARCHITECTURE.md §7). The
  call goes with no `Cookie` header.
- **On `/p/<projectId>/` the cookies go only to the host of the page being
  served.** On an installation of one address they belong to the installation and
  not to the project: the panel, every project and whatever else lives on that host
  share them. The rule is the same on a project's own host. The port
  does not count, as it does not for a cookie. An API on another host is called
  with no `Cookie` header, as a visitor with no cookies would be. In a build they
  are the site's own, so they go to the API's host wherever it is.

So an API on `api.example.com` whose cookie is set on `.example.com` gets it from
a site built for `www.example.com`, and not from a preview on another host of
that domain. `QS.fetch` in that preview still sends it: the browser decides that.

What cannot be read as one `name=value` pair does not go out: no `=`, an empty
name, a name holding white space, a control character or a comma, and a line
break or a NUL anywhere; nor does a pair whose value holds a comma followed by
one of the engine's names. A pair that goes out goes as it came, a repeated name
included. With nothing left the call has no `Cookie` header.

**CSRF — the double-submit token**

Most session-cookie APIs will not accept a state-changing request without a
CSRF token: the server sets a readable (non-`httponly`) cookie, and every
request must echo its value back in a header. A cross-site page can cause the
cookie to be *sent* but cannot *read* it, so it cannot produce the header.

Declare the pair on the API's `auth` block, alongside `type: "cookie"`:

```json
"auth": {
  "type": "cookie",
  "csrf": { "from": "cookie:XSRF-TOKEN", "to": "header:X-XSRF-TOKEN" }
}
```

`QS.fetch` reads the named cookie, URL-decodes it, and sets the named header.
The `prefix:name` form matches `tokenSource` elsewhere in the auth config;
only `cookie:` reads and only `header:` writes. It reads the cookie by the name
the author's server set it under; a name starting `qs_` or `qsp_`, in any letter
case and behind a leading `__Host-` or `__Secure-` too, is one of QuickSite's own,
and is refused when saved and ignored at a call. The block is optional and
accepted on `type: "cookie"` only — every other auth shape puts its credential
in a header the caller already controls, which is not forgeable cross-site in
the first place. The API form has no field for it: a save keeps the pair while
the type stays `cookie`, and a change of type drops it (§9.1).

Nothing is invented when the cookie is not there: no header is sent, and the
console says which cookie was missing and that the server marking it
`httponly` makes the pattern impossible. That message is what turns the API's
403 into something actionable.

⚠ **This is the AUTHOR'S API's CSRF, not QuickSite's.** QuickSite's own
management surface authenticates with a session cookie *and* a per-session
bearer token, and shares no plumbing with this.

#### Tier 2 — Refresh on 401

When an endpoint whose auth declares `refreshEndpoint` returns **401**, `QS.fetch`
transparently obtains a fresh access token and retries the original
request once — no toast, no chain change. Configured per-API in the
**Refresh (optional)** section of the API admin auth form (shown only
when auth type is `bearer`). The `auth` config takes five optional
fields — the first four move together (all-or-nothing), the last is
truly optional:

| Field | Meaning |
|---|---|
| `refreshEndpoint` | `@apiId/endpointId` of the endpoint that issues new tokens |
| `refreshTokenSource` | `localStorage:key` / `sessionStorage:key` where the refresh token lives |
| `refreshTokenBodyField` | body field name carrying the refresh token in the refresh request |
| `responseTokenPath` | dot-path in the refresh response to the new access token |
| `responseRefreshTokenPath` | (optional) dot-path to a rotated refresh token to store back |

Runtime flow (`qs.js`) on a 401 from an endpoint whose auth declares
`refreshEndpoint`:

1. Read the refresh token from `refreshTokenSource`. If absent, skip
   refresh — the 401 flows to the normal error path.
2. Call `refreshEndpoint` by its registered method, POST when it declares none
   (resolved from the registry, running with **its own** configured auth),
   with a body of the refresh token under `refreshTokenBodyField`; a GET or
   HEAD endpoint is sent no body, so no refresh token. The refresh call uses plain `fetch`, so it
   can never recurse into another refresh.
3. On success: write the new access token (`responseTokenPath`) to
   `tokenSource`; if `responseRefreshTokenPath` is set and present in
   the response, rotate the stored refresh token. Then retry the
   original request once with the new bearer.
4. On failure (refresh token rejected, or no token in the response):
   clear **both** stored tokens — firing `qs:auth:cleared` so a
   listener can redirect to login — then let the original 401 surface.

Notes:
- **401 only.** Refresh triggers on 401 (the convention for an
  expired/invalid access token), not 403 (forbidden). APIs should
  return 401 for expired tokens.
- **Retry once.** A second 401 after the refresh flows to the error
  path — no refresh loop.
- **Concurrency.** Concurrent 401s sharing a `refreshTokenSource`
  collapse to a single in-flight refresh request (`QS._refreshInFlight`).
- The token write reuses the same `setStoredToken` helper as
  `QS.saveToken`, so a refresh also fires `qs:auth:saved`.
- Validation (`ApiEndpointManager::validateAuth`) enforces bearer-only,
  the all-or-nothing rule for the first four fields, and restricts the
  refresh-token store to `localStorage` / `sessionStorage`.

#### Auth-state UI primitives

With tokens persisting (Tier 1) and refreshing (Tier 2), the runtime
offers declarative, *authorable* ways to react to login / storage state —
enough to build login / logout / status UIs without hand-written JS. All
bindings re-apply on page load and on `qs:auth:saved` / `qs:auth:cleared`
(`saveToken` / `clearToken` / `refresh` emit those), on `qs:storage:changed`
(a `QS.store` write), on `qs:consent:changed`, and on the two magic-link
exchange events.

**Verbs**

| Verb | Use |
|---|---|
| `QS.isAuthed("localStorage:key")` | boolean — is a non-empty value stored at that source |
| `QS.refresh("@apiId")` | manually run the Tier 2 refresh for an API (button-friendly). Resolves the API's auth config and reuses the auto-refresh flow. A raw fetch can't replace it — only this injects the stored refresh token. |
| `QS.applyAuthState()` | re-scan the bindings below after injecting DOM dynamically |

`QS.isAuthed()` is a function of the runtime for hand-written script; it is not a `{{call:…}}` verb. Of these three, `refresh` (the verb catalogue) and `applyAuthState` (allowed in a chain) can be written in an interaction.

`refresh` is in the interaction picker (`listJsFunctions`); `applyAuthState`
is allowlisted for hand-authoring but not surfaced (niche).

**Declarative bindings** — plain `data-*` (NOT `data-qs-*`, which the editor
reserves for its own markers: its forms leave them out and `editNode` refuses
one in a node's params):

| Attribute | Effect |
|---|---|
| `data-auth-show="in"` / `"out"` | show only when logged in / out. Token source from `data-auth-source` on the element or any ancestor (set once on a wrapper). |
| `data-auth-show="connecting"` / `"failed"` | (Tier 3) show during / after a magic-link exchange. Drives the "Signing you in…" + "invalid or expired link" messages in the `magic-link-handler` component. Driven by `qs:auth:exchange-started` / `qs:auth:exchange-failed` events from `QS.exchangeMagicLink`; cleared on `qs:auth:saved` (success path) or `qs:auth:cleared` (logout). |
| `data-storage-show="has:localStorage:key"` / `"missing:localStorage:key"` | generic presence show/hide for any storage key |
| `data-storage-value="localStorage:key"` | sets the element's text to the stored value |

`data-auth-show` is auth sugar over "is the token present"; the
`data-storage-*` pair is the general form (any key, auth or not).
The `key` half of every source above is the **declared key name**, resolved
against the project's own namespace exactly as the verbs resolve it (§6) — the
attributes and the verbs therefore always address the same slot.
**Gotcha**: the show/hide elements must be **siblings**, not nested — a
hidden parent hides its children regardless of their own state.

#### Tier 3 — Magic-link

Magic-link sign-in: the user types their email, the auth API mails a
single-use code, the user clicks the link, lands on the author's route that
carries it (`/auth/magic/<code>`, any route with a `:param`), and the page's
`onload` chain, which the author adds, exchanges the code for a real session
token. No password.

**Why a code, not the token directly.** Putting the actual session token
in the URL leaks via email forwarding, browser history, corporate HTTPS
proxy logs, and mail-client link prefetchers (many prefetch links for
preview thumbnails, "consuming" the token before the user clicks). The
URL value is a single-use code; the page exchanges it for the real token
immediately on page load.

**The flow** — three phases, four actors:

```
Phase 1 — User requests the link:
  User           Browser            QuickSite site    Auth API
   │ email          │                    │              │
   ├───────────────>│ POST /issue-magic  │              │
   │                │ {email}            │              │
   │                ├──────────────────────────────────>│
   │                │                    │              │ generates "abc123",
   │                │                    │              │ stores, emails user
   │                │<──────────────────────────────────│ 200 OK
   │ "Check your email"                  │              │

Phase 2 — User clicks the email link (out of band):
  User's inbox                                      User's browser
   │ click magic-link URL                                  │
   ├──────────────────────────────────────────────────────>│ navigates

Phase 3 — Page loads, exchange runs:
  Browser              QuickSite site         Auth API
   │ GET /auth/magic/abc123 │                    │
   ├───────────────────────>│ the param route /auth/magic/:key matches
   │<───────────────────────│ renders page (with magic-link-handler component)
   │ onload chain fires:    │                    │
   │ POST /exchange-magic   │                    │
   │ {key:"abc123"}         │                    │
   ├──────────────────────────────────────────────>│ looks up code,
   │                        │                    │ marks USED, issues tokens
   │<──────────────────────────────────────────────│
   │ saveToken token        │                    │
   │ saveToken refreshToken │                    │
   │ ✓ logged in            │                    │
   │ (optional redirect)    │                    │
```

**The verb family** (qs.js):

| Verb | Purpose | Typical chain |
|---|---|---|
| `QS.exchangeMagicLink(endpoint, paramName, returnTo?)` | Landing-page exchange. Reads `QS.routeParams[paramName]` (the route the server resolved for the page — see [ARCHITECTURE §6.3](ARCHITECTURE.md)), POSTs `{key:<code>}`, stores response in `QS._lastFetchResult`. On success it goes to `returnTo`, else to a `?return=` path on this site, composed as every site address is: the base the page is served under and, on a multilingual site, the page's language. Dispatches `qs:auth:exchange-started` before fetch + `qs:auth:exchange-failed` in catch so the `magic-link-handler` component's `data-auth-show="connecting"` / `"failed"` UI morphs. | `exchangeMagicLink` → `saveToken` × 2 → `redirect` |
| `QS.requestMagicLink(endpoint, email, returnTo?)` | Forward path. POSTs `{email}` to the issue endpoint. `email` accepts a literal address OR a `#selector` / `.selector` to read from an `<input>` (same convention as `setState`'s value arg). | `validate` → `requestMagicLink` → optional `redirect` to "check your email" page |
| `QS.logoutServer(endpoint)` | Server-side logout — calls the endpoint by its registered method (register it as POST) so the auth API can invalidate the session / revoke the refresh token. Thin wrapper over `QS.fetch` so registry bearer auth is applied. Errors are intentionally swallowed (the user wants out either way). | `logoutServer` BEFORE `clearToken` × 2 → `redirect` |

All three are in `CHAIN_AWAITABLE`, so chains that include them are wrapped in `(async()=>{await ...})()` — subsequent saveToken / clearToken / redirect see resolved state.

##### The `magic-link-handler` component

A 3-paragraph template, given here (no file of it ships). Create it in your project at
`secure/projects/<your-project>/templates/model/json/components/magic-link-handler.json`:

```json
{
    "tag": "div",
    "params": {
        "class": "magic-link-handler",
        "data-auth-source": "localStorage:authToken"
    },
    "children": [
        {"tag": "p", "params": {"data-auth-show": "connecting"}, "children": [{"textKey": "auth.connecting"}]},
        {"tag": "p", "params": {"data-auth-show": "in"},         "children": [{"textKey": "auth.welcome"}]},
        {"tag": "p", "params": {"data-auth-show": "failed"},     "children": [{"textKey": "auth.failed"}]}
    ]
}
```

Then add it to your `/auth/magic/:key` page via the visual editor (Add → Component → magic-link-handler).

**Adjust `data-auth-source`** so the storage location matches the key your `saveToken` chain writes to. The canonical template uses `localStorage:authToken`; if your chain writes to `localStorage:token` instead, change the wrapper attribute accordingly.

##### Translation strings

Add the three keys to your project's `translate/<lang>.json` files:

**EN** (`translate/en.json`):
```json
"auth": {
    "connecting": "Signing you in…",
    "welcome": "Welcome back!",
    "failed": "This link is invalid or expired."
}
```

**FR** (`translate/fr.json`):
```json
"auth": {
    "connecting": "Connexion en cours…",
    "welcome": "Bon retour !",
    "failed": "Ce lien est invalide ou a expiré."
}
```

Any additional languages your project ships need the same shape.

##### What you need to wire up — checklist

1. **Auth API endpoints** — your auth backend serves an `issue-magic` endpoint (POSTs `{email}`, mails the link, always returns 200), an `exchange-magic` endpoint (POSTs `{key}`, returns `{token, refreshToken}` on success or 401), and optionally a `logout` endpoint (POST with bearer, returns 200).
2. **Register the endpoints in `/admin/apis`** — typically as `@auth-api/issue-magic`, `@auth-api/exchange-magic`, `@auth-api/logout`. Set `auth: 'none'` on the issue + exchange endpoints (no token to send pre-login; the two magic-link verbs send no credential whatever the registry says, so `none` records the intent and matters for any other caller of those endpoints). Set the API-level `tokenSource` to the same key your `saveToken` chain will write to.
3. **Author the route** in `/admin/sitemap` — e.g. `/auth/magic/:key` (the `:key` is the path-param segment that captures the code).
4. **Drop the component JSON** into your project's `components/` dir (canonical above), then add it to the route's page via the visual editor.
5. **Add the onload page-event chain** — via the JS-mode page-events panel on that route. Example:
   ```
   {{call:exchangeMagicLink:@auth-api/exchange-magic,key}};
   {{call:saveToken:localStorage,authToken,token}};
   {{call:saveToken:localStorage,refreshToken,refreshToken}};
   {{call:redirect:/dashboard}}
   ```
6. **Add the 3 translation keys** to every active language's `translate/<lang>.json`.
7. **(Optional)** For the forward path, build a small email-entry form on a public page using `QS.requestMagicLink`:
   ```html
   <form id="email-form">
     <input id="email-input" type="email" required>
     <button type="submit"
             onclick="{{call:validate:event,#email-form}};{{call:requestMagicLink:@auth-api/issue-magic,#email-input,/check-email}}">
       Email me a sign-in link
     </button>
   </form>
   ```

##### Limitations / gotchas

- **No built-in `/auth/*` reservation** — you author the routes yourself. The conflict-detection in `addRoute` is the safety rail; conflicting param routes warn at create time.
- **Auto-redirect interplay** — `exchangeMagicLink`'s `returnTo` arg queues navigation IMMEDIATELY on success. Chained `saveToken` calls still run before the browser processes the navigation (they're sync, in the same microtask), but chained verbs that are themselves async would race. Keep auth-side state changes in synchronous `saveToken` calls; don't chain another async verb between exchange and redirect.
- **Email enumeration oracle** — your `requestMagicLink` server-side endpoint should ALWAYS return 200, even for unknown emails. Don't let attackers probe your user list. Auth-API responsibility, not the verb's.

| Concern | Where |
|---|---|
| Runtime verbs | `secure/src/runtime/qs.js` (search for `QS.exchangeMagicLink`, `QS.requestMagicLink`, `QS.logoutServer`) |
| Catalog metadata | `secure/src/functions/qsVerbCatalog.php` |
| Async-chain wrapping | `secure/src/classes/CallTransformer.php` `CHAIN_AWAITABLE` |
| Lifecycle events | `qs:auth:exchange-started` / `qs:auth:exchange-failed` on `document`; cleared by `qs:auth:saved` / `qs:auth:cleared` |

#### Tier 4 — OAuth

OAuth 2.0 Authorization Code + PKCE flow with provider-side identity
(Google / GitHub / Amazon / Meta shipped; the installation's operator adds
others). Server-side token custody — provider tokens never reach the browser.

**When to use OAuth vs Tier 3 magic-link**:

- **OAuth** when you want "Sign in with Google / GitHub / Meta / Amazon"
  branded buttons backed by the provider's identity. Lets users sign in
  with accounts they already have. A sign-in ends with the browser, as its two cookies do, or after 14 days in a browser left open (a fixed length, no setting). The record is kept on the server, in a PHP session. While a site is previewed on the installation its visitors' session files are kept in a folder of their own, `<secure>/tmp/visitor-sessions/`, each removed after 30 days unused (by PHP's collector, or by the installation's `session-sweep` tool); a built site keeps them where its PHP keeps sessions, and PHP may collect an idle file sooner (`session.gc_maxlifetime`).
- **Magic-link (Tier 3)** when you own the identity store (your own
  user database, your own email sender). Browser-side token, you
  control everything end-to-end.

The two coexist — same site can offer both.

**Token custody — BFF (Backend-For-Frontend)**: the OAuth flow's
provider tokens (`access_token`, `refresh_token`) are kept server-side
after the code exchange. The browser receives a first-party
`HttpOnly; SameSite=Lax` session cookie, `Secure` when the page is served over https
(`qsp_<projectId>_qs_oauth_user`)
mapping to a server-side session record. Provider tokens never reach
JavaScript — closes the XSS exfil surface that
browser-localStorage-stored OAuth tokens create. By design (see
DESIGN_DECISIONS.md "OAuth token custody"); the IETF "OAuth 2.0 for
Browser-Based Apps" BCP and every major provider recommend this
pattern for confidential web-server clients.

**Session records are bound to their project.** Two built sites deployed to one
origin share PHP's session store, so a record is stamped with the project that
wrote it and that stamp is checked on every read. A neighbouring site cannot read
the record, consume its single-use sign-in state, or clear it. Cookie names are
namespaced per project as well, but the namespacing is the lookup key rather than
a check; the stamp is the check.

**Who owns what.** The PROVIDERS belong to the installation: one file its
operator edits, `<secure>/management/config/oauth-providers.json`, lists the
providers every project may sign in with and where each one's endpoints are.
While that file is absent, the shipped `oauth-providers.json.example` beside it
is the list — Google, GitHub, Amazon and Meta. No command writes either file, so
no project can define a provider or change the endpoints another project's
sign-in talks to. The KEYS belong to the project: each project registers its own
app with each provider and enters the client id and secret on the OAuth
providers page. There are no installation-wide keys.

**The provider list.** An entry names its `authorize_url`, `token_url` and
`userinfo_url` (and optionally `revoke_url`), the `scope` it asks for, the
dot-paths to the user's id and email in the user-information answer
(`userinfo_sub_path`, `userinfo_email_path`, optionally `userinfo_name_path`),
and optionally a display `name`, the `console_url` where an owner registers an
app, a `privacy_url` — the provider's privacy policy, which the sign-in section of
a generated cookie or privacy policy links (§9.10), and which may end in a
`#fragment` — `extra_authorize_params` and `refresh_token_supported`. The
`.example`'s `_fields` entry documents each, and the four shipped providers carry
their `privacy_url`. Every address must be an absolute https address; plain http
is accepted only when the installation runs in development, and never for
`privacy_url`: a visitor's browser opens that one, the server never calls it. An entry
that is malformed — a missing address, an unknown field, an extra parameter that
would replace one the engine writes — is left out of the list, and the reason is
written to the PHP error log. A file that is not JSON offers no provider at all;
the shipped list never stands in for it. To change the list, copy the `.example`
to `oauth-providers.json` and edit the copy: from then on the copy is the whole
list, so a provider a later update adds to the `.example` is copied across by
hand.

**Two key sets per provider.** A project keeps, in its own
`data/oauth-secrets.json`:

- **preview keys** — what the sign-in uses on this installation, while the
  site is tested in the preview. Their app must know the preview's callback
  address, `<origin>/p/<projectId>/auth/oauth/<provider>/callback`, where the
  origin is the installation's, or the project's own host's where it has one
  (ARCHITECTURE.md §7). An installation that comes to declare its hosts changes
  that address: it is registered again.
- **build keys** — what a build carries to the deployed site. Their app must
  know the deployed site's callback, `https://<your-site>/auth/oauth/<provider>/callback`.
  Often a second app: GitHub, for one, holds a single callback address per app.

A build carries the build keys only, and of them each client id as it is and
each secret only when the Builds page's **Include the real secrets** box was
ticked (§9.16); otherwise the secret is a placeholder the deployed site reads as
not set. The preview keys never leave the installation. On the deployed server,
`QS_OAUTH_<PROVIDER>_CLIENT_ID` and `QS_OAUTH_<PROVIDER>_CLIENT_SECRET` come first
(the provider id upper-cased, every other character folded to `_`), and
`_CLIENT_SECRET` alone fills a secret the build left out, so a deployer can keep
the secret out of the build folder. The installation itself never reads those
variables. An export carries the build keys only when its dialog's box is ticked
(the Dashboard row in §9); a backup always keeps both sets, which a restore puts
back; a clone never copies them — its addresses differ, so its sign-in needs keys
registered for them.

**Setting up a provider — 3 steps**:

1. **The provider is offered** — the shipped four are; any other is added to
   the list by the installation's operator.
2. **The keys** — on the **OAuth providers** page (Authentication in the
   Advanced menu, or `/admin/oauth-providers` in either mode), open the provider's *How to get the keys*: it links the
   provider's console, gives the callback address to register for each set,
   and notes the provider's own rules. Enter the client id and secret in
   **Preview keys** (and, before building, in **Build keys**). Only the
   project's owner and admin enter keys; an editor sees whether the preview
   keys are set. The secret is never shown again — only whether one is stored.
3. **Button + routes** — open the visual editor on a page, click
   "Add Element" → **Sign in with OAuth**, pick a provider in the
   wizard. The wizard creates the start + callback routes
   (`/auth/oauth/<provider>/start` + `/callback`), attaches the
   `oauth-start` + `oauth-callback` resolvers, and emits the button
   in one pass. Its label key (`form.signin.<provider>` unless you
   pick another) gets a starting text in each of the site's languages
   where it has none — the provider's name as the provider list gives
   it, in built-in words (*Sign in with GitHub*; see *Starting texts*
   in §8.7) — so the button never shows the missing-translation marker.
   Re-running the wizard for the same provider on
   another page reuses the existing routes (with an explicit
   warning) and just adds the button.

**The flow** (no author interaction past step 3):

1. User clicks the button, a link to
   `http://your-site/auth/oauth/<provider>/start`
2. `OAuthHandler::handleStart` generates state + PKCE verifier,
   stores them server-side, redirects to the provider's authorize URL
3. User logs in at the provider, approves the scope grant
4. Provider redirects to
   `http://your-site/auth/oauth/<provider>/callback?code=…&state=…`
5. `OAuthHandler::handleCallback` validates state, POSTs the code to
   the provider's token endpoint (client_secret_basic auth +
   code_verifier), fetches userinfo with the access_token, generates
   a session id, stores `{provider, sub, email, name, tokens}`
   server-side, returns a 302 to the site's home (or to the page the
   `?return=/path` query param names) + sets the `qs_oauth_user`
   cookie, which ends with the browser

Where nothing of a sign-in could be kept (PHP can open no session on the
server), the visitor does not leave: they get the site's 500 page, and the
server's error log says why.

Authors customise the post-login landing by setting the wizard's
"Redirect after login" field — appends `?return=/path` to the button's
href. **`?return=` stays on the site.** Every redirect the sign-in
routes make from it — after the callback, on the callback's errors, after
sign-out and on the sign-out's early exits — follows it only when it is a
path on this site: one `/`, then neither a second `/` nor a backslash, and
no control character, naming one of the site's routes. The path is
composed against the site's base, so `/dashboard` lands on
`/p/<projectId>/dashboard` in the preview and on `/dashboard` at a
deployed site's root. Anything else lands on the site's home.

**Template helpers** (always available — loaded by init.php):

| Helper | Returns |
|---|---|
| `isOAuthLoggedIn(): bool` | true if the current request has a valid OAuth session |
| `getOAuthUser(): ?array` | `{provider, sub, email, name}` or null. **Identity-only** — access_token / refresh_token / scope are NEVER exposed to templates (BFF custody). |

Anonymous visitors (no `qs_oauth_user` cookie) trigger neither
session creation nor lookup cost — both helpers early-return.

```php
<?php if (isOAuthLoggedIn()): ?>
    <p>Welcome, <?= htmlspecialchars(getOAuthUser()['email']) ?></p>
<?php else: ?>
    <p>Please <a href="/auth/oauth/google/start">sign in</a></p>
<?php endif; ?>
```

**Logout**: drop an `oauth-logout` resolver onto any route (e.g.
`/auth/oauth/logout`, `/sign-out`). The dispatcher reads the
`qs_oauth_user` cookie → finds the session → POSTs the access_token
to the provider's `revoke_url` (when its entry declares one — Google and
Amazon do; GitHub + Meta use non-RFC-7009 revoke flows so local-only
logout there) → clears the server session → expires the cookie →
redirects to the page `?return=/path` names, or the site's home. Idempotent
(no-session → just expire the cookie, no errors). Provider field on
`oauth-logout` is optional — declared value acts as a sanity check
against the cookie's session.

**Failure-mode UX**: callback redirects to `returnTo` (or the site's home) with
`?oauth_error=<code>` appended on:
`invalid_state` / `missing_code` / `token_exchange_failed` /
`userinfo_failed` / `userinfo_missing_sub`, plus the provider's own
`error` query param when the user denied consent (`access_denied`,
etc.); `invalid_state` always lands on the site's home, since the page to return to
is read from the state record it could not find. The author owns the UX layer on the landing page — read the
`oauth_error` query param and surface a sensible message.

**Third-party cookies** (Safari ITP / Firefox ETP): the cookies set
in the standard flow are FIRST-PARTY (user navigates directly to your
site for start + callback). The edge case where this breaks: your
site is EMBEDDED in a cross-origin iframe on another domain (partner
portal, embedded preview, the visual editor's frame where the previews are on
another domain, §8.5). Browsers may treat the cookies as
third-party and block them — user appears to log in but the callback
drops their session. Workarounds when embedding:

- Open the sign-in flow in a new tab / popup
  (`target="_blank"` on the button) so cookies are set first-party
- Use the [Storage Access API](https://developer.mozilla.org/docs/Web/API/Storage_Access_API)
  to request cookie access from the embedding context

The oauth-button wizard surfaces a collapsed "Third-party cookies
note" with this guidance so authors who embed don't get caught off-
guard.

**Touchpoints**:

| Aspect | File |
|---|---|
| Server-side handler | `secure/src/classes/OAuthHandler.php` |
| State + session storage | `secure/src/functions/oauthStateStore.php` (PHP-session-backed; swappable abstraction) |
| Resolver kind registration + validation | `secure/src/functions/resolverHelpers.php` (`oauth-start` / `oauth-callback` / `oauth-logout` in `RESOLVER_ALLOWED_KINDS`) |
| Dispatcher | `qs_run_oauth_route()` in `secure/src/functions/oauthRuntime.php` (substitutes `{:routeParam}` placeholders, dispatches to handleStart / handleCallback / handleLogout); `public/p/index.php` and a built site both call it |
| The provider list | `<secure>/management/config/oauth-providers.json` (the operator's), else the shipped `oauth-providers.json.example`; read and checked by `secure/src/functions/oauthProviderHelpers.php` |
| The project's keys | `data/oauth-secrets.json` (a preview set and a build set per provider), written by `secure/management/command/setOAuthCredentials.php` |
| Provider listing | `secure/management/command/listOAuthProviders.php` (the offered providers, the project's key status, the callback addresses, per-provider setup status) |
| The page | `secure/admin/templates/pages/oauth-providers.php` + `public/admin/assets/js/pages/oauth-providers.js` |
| The `?return=` rule | `qs_site_path()` in `secure/src/functions/requestRuntime.php`; `OAuthHandler::returnTarget()` |
| Visual element | `secure/src/classes/complexElements/OAuthButton.php` (builder) + `public/admin/.../contextual-complex/complex-oauth-button.js` (wizard) |
| Template helpers | `secure/src/functions/oauthStateStore.php` (`isOAuthLoggedIn`, `getOAuthUser`) — loaded globally by `public/init.php` |
| Design decisions | [docs/DESIGN_DECISIONS.md](DESIGN_DECISIONS.md) — OAuth section |

---

### 9.6 State stores

State stores give page interactions memory — named, page-scoped client state
bound to one API endpoint. The runtime and definition shape live in
[ARCHITECTURE.md §9.3](ARCHITECTURE.md); this section covers the editor UX.

**Where.** Visual editor → **JS mode** → the **"State stores"** area, a collapsible
section directly under **Page Events** (both are page-level, independent of the
selected element). It lists the current page's stores and opens the wizard.

**Store card.** Each store is a row: the store id, its `@apiId/endpointId` + field
count (plus an "onload" marker when `fetchOnLoad` is set), with its pencil and its
bin. The bin asks first, naming the store, and deletes with the question open, a
refusal staying in it. Delete is read-modify-write — it re-saves the route's
remaining stores (clearing the route entirely when the last store goes).

**Wizard (new / edit).**
- **Store id** — starts with a letter, then letters / digits / `_` / `-`.
- **Endpoint** — an API `<select>` + endpoint `<select>` from the registry.
- **Fetch on page load** — fire the store once on load.
- **Fields** — one card per field: name, **direction** (`→ request` / `← response`
  / `⇄ both`), then conditional rows that toggle with direction — **init** +
  **default** for request/both, **from** + **append** for response/both. **`init`
  is the initial value** (leave it blank to use the default); the field *name* is
  the request parameter key, not `init`.
- **`init` source kind** — a `<select>` (literal · URL query · URL path param ·
  localStorage · sessionStorage). The typed kinds pair it with a key input whose
  placeholder swaps to match the kind ("value" for literal, "URL param name" for
  query, "param name" for URL path param). The storage kinds take the storage-key
  picker (§9.10) on a line of its own, with the kind as its scope. Switching the
  kind away and back finds what it held, and nothing is carried over to another
  kind, except a storage key between the two storage kinds. On save
  the wizard composes the canonical storage string (`literal "Hello"` →
  `init: "Hello"`; `localStorage "authToken"` → `init: "localStorage:authToken"`;
  `URL path param "slug"` → `init: "param:slug"`; etc.). On edit it parses the
  stored string back into the pair, so existing `state-stores.json` files
  round-trip unchanged. The **URL path param** kind reads from `QS.routeParams`
  (the route the server resolved for the page, handed to qs.js — see ARCHITECTURE §6.3),
  closing the URL → live data loop: a field with `init: 'param:slug'` on a
  `/products/:slug` page starts with the captured slug. Missing on a static
  route → silent fallback to `default`, matching `query:` semantics.
- **Auto-seed** — picking an endpoint that declares request/response schemas
  pre-fills the fields (request properties → `request`, response leaves →
  `response`, a name in both → `both`). It seeds only when no field has been entered
  yet (never clobbers) and is a no-op when the endpoint has no schema — a
  non-binding, fully editable starting point.

**Import from another page.** Next to **New store** there's an **Import**
button that clones an existing store from a different route into the current
page. Click → inline picker lists every other-route store as `<route> ▸
<storeId>`. Pick → if the storeId already exists on this page, an inline
rename input appears (seeded with `<id>_copy`); otherwise Import is enabled
immediately. The import is an **independent duplicate** (deep-clone of the
def via JSON round-trip); later edits to the source don't propagate. There is
no store shared live between pages: each page holds its own copy.

**Triggering.** `setState` and `fetchState` appear in the interaction picker's
**Function** dropdown under the events they declare: in the page-event form (onload / onscroll / onresize)
`fetchState` shows under `onload`, and `setState` only with **Show all functions** ticked. Their `storeId`
argument is a dropdown of the page's stores; `setState` adds `field` and `value` (a
literal, or a `#id` / `.class` selector read live). They compile to
`{{call:setState:store,field,value}}` / `{{call:fetchState:store}}` — chain them for
"go to page N", search-as-you-type, or scroll-to-load-more.

**Rendering.** The store updates elements carrying these bindings on every
init / `setState` / `fetchState`:

- `data-state-value="store.field"` — scalar; sets `textContent` to the field
  value.
- `data-state-list="store.field"` — array container. The container's first child,
  or the element inside it carrying `data-list-template` when one does,
  is the **item template** that gets cloned per array item. Several containers may
  name the same field: each is filled, from its own first child.
  - Template descendants with `data-bind="fieldName"` get `textContent` set to
    the matching field on each item; `data-bind-attr="attr"` sets an attribute
    instead. *This is the same `data-bind` mechanism used by componentList
    bindings — see §9.2 for the full template-population reference.*
  - A binding sets only what an author could write on the page. It never sets
    an event handler, `srcdoc`, an iframe's `src` or `sandbox`, any
    `data-consent-*` name, or a `meta`'s `content` or `http-equiv`: saving one
    is refused with a message naming the node, and the browser writes nothing
    and says so once on the console. A URL attribute (`href`, `src` and the
    like) whose value names a scheme other than `http`, `https`, `mailto` and
    `tel` is written as `#`, so an image or a link from an API keeps to the
    addresses a page may hold.
  - A bound address starting with one `/` lands where the same written address
    lands: in `href`, `src` and the other attributes a written address is
    composed in, it gets the site's base (`/p/<id>/` in the preview, a URL
    space in a build under one) and, on a multilingual site, the page's
    language, outside `/assets/` and `/style/`. Any other value is written as
    it comes: a relative one is read against the page's own address.
  - An optional `data-state-empty="some text"` on the container provides the
    text shown when the array is empty (replaces the empty container content
    with that string).
- `data-state-show="store.field"` — toggles the standard `hidden` attribute
  on truthiness (falsy = `null` / `undefined` / `''` / `0` / `false` / `[]`).
  Handy for hiding Next at the last page, "Load more" when `hasMore` is
  false, etc.
- `data-state-pagenav="storeId"` (+ optional `-page-field` / `-totalpages-field`
  / `-window` / `-prev-next` companion attributes, with their defaults, in §10.3)
  — runtime-rendered numbered-page navigator. Emitted by the `paged-navigator`
  complex element wizard; hand-author the bindings if you want a custom shape.

These bindings are authored in the page structure: the State-stores wizard
defines the *data*, not the render target.

| Concern | Where |
|---|---|
| Panel + wizard markup | `secure/admin/templates/pages/preview/contextual-js.php` |
| Panel + wizard logic | `public/admin/assets/js/pages/preview/preview-js-interactions.js` (State Stores section) |
| Verbs in the picker | `listJsFunctions` (`setState` / `fetchState`, `store` inputType) |
| Read / write | `getStateStores` / `setStateStores` → `StateStoreManager` |

#### Pagination patterns (state-store configs, no extra runtime)

Pagination is **configuration of a State store**, not a separate engine. The
common patterns:

**Offset (replace, with prev / next / numbered buttons)** — endpoint returns
`page` / `limit` (request echoes), `total` / `totalPages`, and `prevPage` /
`nextPage` (integers, null at the ends). Store fields:

| name | dir | init | default | from | append |
|---|---|---|---|---|---|
| `page` | request | `query:page` | `1` | — | — |
| `limit` | request | — | `10` | — | — |
| `q` | request | — | — | — | — |
| `total` / `totalPages` | response | — | — | echo | — |
| `nextPage` / `prevPage` | response | — | — | echo | — |
| `items` | response | — | — | `items` | ☐ off (replace) |

The Next/Prev buttons read the rendered cursor via a hidden span — no client-
side increment needed (`setState` can't add 1, but reading `#np`'s textContent
works):

```html
<span hidden id="np" data-state-value="people.nextPage"></span>
<span hidden id="pp" data-state-value="people.prevPage"></span>
<button data-state-show="people.prevPage"
        onclick="{{call:setState:people,page,#pp}} {{call:fetchState:people}}">Prev</button>
<button data-state-show="people.nextPage"
        onclick="{{call:setState:people,page,#np}} {{call:fetchState:people}}">Next</button>
```

`data-state-show` on Prev/Next gates them on the cursors so the buttons disappear
at the ends.

For a **numbered navigator** (1 2 3 … N from `totalPages`) — add a
**paged-navigator** complex element via the Add → Complex tab. Pick the store
above, leave `page` / `totalPages` as the field names, set window size + Prev/Next
toggle. The navigator hides itself until the first fetch settles, then renders +
re-renders on every store update with smart-ellipsis layout.

**Cursor / infinite (append, on scroll or load-more)** — endpoint returns a
forward cursor (`nextId` / `nextCursor`). Store fields:

| name | dir | init | default | from | append |
|---|---|---|---|---|---|
| `startId` (or cursor) | both | `query:startId` | `0` | `nextId` | — |
| `count` | request | — | `20` | — | — |
| `items` | response | — | — | `items` | ☑ ON (grow) |

Trigger via a page event in JS mode → Page Events → **Add Page Event** →
`onload` → `onScrollFetchState:list,200,100`. That registers (once) a debounced
window-scroll listener that fires `fetchState(list)` only when the viewport is
within 200px of the page bottom (debounced 100ms), and **stops** firing once
the store is exhausted (HTTP error, a response saying `hasMore: false`,
response items empty, or a `both` cursor that didn't advance). A subsequent `setState` (e.g. new search query) clears
the exhausted flag and re-arms the trigger.

> Don't wire a raw `onscroll` → `fetchState` page event for infinite scroll:
> the runtime fires the handler on every scroll tick (many per second) and the
> store has no built-in stopping condition there — it will thrash the API and
> loop past end-of-list. `onScrollFetchState` is the safe equivalent.

Both patterns are built from the attributes above alone.

### 9.7 Server-side data resolvers

A **data resolver** (a resolver's `kind`, `data` when omitted; the other kinds,
`oauth-start`, `oauth-callback` and `oauth-logout`, replace the render with a
redirect and take none of the fields below, §9.5) is a per-route declaration
that fires a server-side fetch **before** the page renders, and exposes the response as template
variables. The initial HTML carries the API content already populated —
search engines and AI crawlers see real text on the first byte, not an
empty shell waiting for JS. State stores (§9.6) still handle the
*client-side, post-load* path (search, paginate, refresh); the resolver
is the *server-side, first-paint* path. Same JSON-style declaration,
two executors.

A route may have **one** resolver (the common case) or **multiple**
resolvers firing in parallel (for pages that need data from several
endpoints — comparison pages, multi-source mashups, content + metadata
splits).

| Concern | Where |
|---|---|
| Storage (per project, keyed by route) | `secure/projects/<project>/data/route-resolvers.json` |
| Server-side execution | `secure/src/classes/DataResolver.php` → `resolveMany()` |
| Server-side fetch (parallel) | `secure/src/functions/serverFetch.php` → `serverFetchMulti()` |
| An API's key | `secure/src/functions/apiKeys.php` — the preview key saved on the API's card (§9.1), sent only when the call goes to the server it was saved for. A built site reads its own (§9.16). |
| Outbound SSRF guard | `secure/src/classes/OutboundUrlPolicy.php` — a resolver endpoint must be a public `http`/`https` URL. In `production` a target resolving to a loopback / private / cloud-metadata address is refused (a wrong setting, see *Failure modes*); set the environment to `development` (`secure/management/config/environment.php`) to reach `localhost` / a LAN API while building. |
| Storage + validation helpers | `secure/src/functions/resolverHelpers.php` |
| Cache layer | `secure/src/functions/resolverCache.php` + `cleanResolverCache` command; a folder a project, `secure/cache/resolver/<projectId>/` |
| Read / write commands | `setRouteResolver` (set / clear / patch / append / remove single slot) |
| Page emit — flat namespace | `secure/src/functions/runtimePlaceholders.php` (`qs_resolved_value()`) performs the `{{resolved:NAME}}` / `{{resolved:NAME.dot.path}}` substitution for both the renderer (`JsonToHtmlRenderer.php`) and a compiled page (`JsonToPhpCompiler.php`); the values reach it through `secure/src/functions/resolverRegistry.php` (`qs_set_resolved_vars` / `qs_get_resolved_vars`) |
| Page emit — `r0`/`r1` namespaced | Same substitution, with `secure/src/functions/runtimeHandoff.php` building the JS-side mirror |
| Hydration handoff to client | `secure/src/functions/runtimeHandoff.php` → `window.QS_RESOLVED` + `window.QS_RESOLVED_BY_INDEX`. One writer, so a built site emits the same blocks the live view does. |
| Admin UI — list view + per-config modal | `/admin/sitemap` → a row's actions menu ⋮ → "Configure resolver" — partials `sitemap-resolver-list.php` + `sitemap-resolver.php`; logic in `public/admin/assets/js/pages/sitemap.js` |

#### Sidecar shape

`route-resolvers.json` is a route-keyed object. Each value is either a
**single config** (object) or an **array of configs**:

```json
{
    "products/:slug": {
        "endpoint": "@products-api/get-product",
        "inputs":   { "id": "param:slug" },
        "expose":   { "product": "data.product" },
        "cacheTTL": 300
    },
    "compare/:a/vs/:b": [
        {
            "endpoint": "@products-api/get-product",
            "inputs":   { "id": "param:a" },
            "expose":   { "productA": "data.product" },
            "cacheTTL": 300
        },
        {
            "endpoint": "@products-api/get-product",
            "inputs":   { "id": "param:b" },
            "expose":   { "productB": "data.product" },
            "cacheTTL": 300
        }
    ]
}
```

Single-resolver routes stay scalar; the runtime accepts both shapes via
`getResolversForRoute()`, which always returns a normalised array.
Write path picks the shape per length — scalar when one config, array
when two or more.

#### Config field reference

| Field | Required | Type | Notes |
|---|---|---|---|
| `endpoint` | yes | string | `@apiId/endpointId` reference (matches the API registry from §9.1). Must be `callableFrom: server` or `both` — `client`-only endpoints are rejected at save time + at runtime. |
| `inputs` | no | `{name: spec}` | Map of endpoint parameter name → source spec (see below). Omit when the endpoint takes no inputs. |
| `expose` | no | `{varName: dotPath}` | Map of template variable name → response dot-path. Omit when the resolver's only purpose is a side-effect (rare). |
| `delivery` | no | string | `server` keeps exposed values on the server. `browser` or omission also shares them with the browser. Applies to data resolvers only. |
| `cacheTTL` | no | integer (seconds) | 0 or omitted = no cache. Positive = cache window. **Cache is force-disabled by the server for `bearer` / `cookie` / `basic` auth regardless of TTL** — see auth-cacheable rule below. |
| `onMiss` | no | string | `render-empty`, the one value, to fall back to null-valued exposes on failure (page still renders). Omitted = fail-loud (page short-circuits to 404 / 500). |

#### Inputs — source specs

The same prefix convention as state-store `init` (§9.6) — one
authoring vocabulary, two consumers:

```
"id"     => "param:slug"       // URL path param (TrimParameters routeParams)
"lang"   => "query:locale"     // URL query string
"userId" => "session:userId"   // accepted; always reads as nothing, as a resolver is given no session
"tag"    => "featured"         // bare literal (no recognised prefix)
```

The resolver form offers `param:`, `query:` and a literal. A row saved with `session:` opens as it is, says it reads nothing, and saves as it was until its author changes it.

Missing sources resolve to `null` and get dropped from the request
entirely (the upstream's default applies), instead of being sent as an
empty placeholder. A required path placeholder that doesn't resolve is
left as the literal `:name` in the URL so the upstream 404 surfaces the
misconfig visibly; an optional one the endpoint declares is removed from the path.

#### Expose — response dot-paths

Each entry maps a template variable name to a dot-path through the
response JSON. Whole numbers outside PHP's integer range are kept as text so their digits remain exact.
`data.product.name` walks `$response['data']['product']
['name']`. An **empty string path** is shorthand for "expose the whole
response":

```json
"expose": {
    "product":   "data.product",
    "fullPayload": ""
}
```

Templates substitute via `{{resolved:NAME}}` for flat names and
`{{resolved:NAME.path.through.value}}` for further dot-path traversal
into the exposed shape. PHP code can also read the values directly
through `qs_get_resolved_vars()` from `secure/src/functions/resolverRegistry.php`
(`getResolvedVars()` in `resolverHelpers.php` is the same read, in the installation only:
a build carries the first file, not the second).

When the **endpoint declares a `responseSchema`**, the expose editor's
dot-path field is a `<select>` of the enumerated paths (with an orphan
warning option if the saved path isn't in the schema). When the
endpoint has no schema, the field is a plain `<input>` with a
free-text fallback and a warning hint suggesting the author add a
schema in `/admin/apis` for autocomplete-driven authoring.

#### Cache — TTL + auth gating

Each project keeps its own answers, in a folder of its own: no page shows
another project's, and no clear reaches them. Within a project the cache is
**route-agnostic**. Two routes hitting the same endpoint + inputs
share the cached response. A route's `resolver` declaration is a
*trigger* (fires the resolver when this route is requested), not a
*cache scope*. An answer is kept under all it depends on: the endpoint and its
inputs, the API's address, the endpoint's path, method, parameters and headers,
and its authentication. So an API or an endpoint changed by any way, a restored
backup included, is asked again at once. It is never kept under the API's key:
saving or removing the preview key drops the API's answers.

The **auth-cacheable rule**:

| Auth type | Cacheable? | Reason |
|---|---|---|
| `none` | yes | No per-user identity in the request — shared response is safe. |
| `apiKey` | yes | The project's own key, which the server sends the same for every visitor. |
| `bearer` | **no** | Per-user token. Sharing the cache would leak one user's data to others. Server forces no-cache regardless of TTL. |
| `cookie` | **no** | Same: per-user session. |
| `basic` | **no** | Same: per-user credentials. |

The Configure-resolver modal surfaces this rule live: a **green
"cacheable"** badge next to the TTL field when the endpoint's effective
auth is `none` / `apiKey`, a **warning "disabled for &lt;auth-type&gt;"** badge
otherwise. When disabled, the TTL input is also greyed out — the typed
value would be silently ignored by the server, so the form makes the
constraint visible.

Cache writes happen on **2xx** responses. If a cacheable source goes down, the last good copy can serve the page while QuickSite waits 60 seconds before trying that source again. The cache header reads `stale` in this case. A source is down when its host name does not resolve, when nothing answers, when it answers 429 or a 5xx, when its answer is cut short or passes the size a page with a repeat accepts, and when it stops answering JSON while the kept copy is JSON (a maintenance page sent with a 200). A 4xx is an answer, and an address the outbound guard refuses is a wrong setting: neither serves a copy. The `cleanResolverCache` housekeeping pass and `cache-prune` keep an expired response for 30 days. Clearing an endpoint, an API or everything the project keeps removes those entries immediately. Passing a timestamp removes every entry stored before that time, even while the response is fresh.

**The name service is not waited for at each visit.** An answer that is still good,
and came from a public address, is shown without looking the API's name up: the
address was judged when the answer came. Any other one waits for the look-up. An
answer that came from inside the server's own network, which only a development
installation asks, is not shown in production. When the name leads nowhere the last
good copy is shown, and the next look-up waits a minute. An API whose name moves
inside the network goes on showing its last public answer until its TTL is over; in
production it is then refused.

**How many answers.** A page whose resolver takes a value from the address (`param:`,
`query:`) keeps one for each value visitors send. A project keeps 2,000 at most: the
operator can change the number (`max_kept_answers` in `quota.php`), and a built site has
the default. At the limit nothing is refused: a new answer is shown as ever, and room is
made for it among the answers whose time is over, the one over for the longest first;
with none over, it is not kept. An answer removed so cannot stand in for its source when
that is down.

**Cache observability** — every response of a page whose resolvers fired carries an
`X-QS-Resolver-Cache` header with one of `hit` / `miss` / `skip` /
`disabled` / `stale` per resolver, comma-separated for multi-resolver routes
(`hit,miss,disabled`). DevTools Network tab shows the resolver's
cache state without needing to tail logs.

#### Repeating an element

A repeat shows one element once for each entry of a list that an API gives: a card for each product. The list comes from a resolver of the page, set in **Sitemap** (*Admin authoring*, below). In the advanced view of the **Visual Editor**, choose **Select** and click an element you added to the page. Under its buttons, in **A list from your data**, press **Repeat from server data**.

1. **Choose a list.** Each one says its API and its endpoint. Choosing one reads it. A saved list named by source number, such as `resolved:r0/items`, opens as the same list as `resolved:items` from that source. A page with a single list opens on it at once, and inside a repeat the lists of the entry around the element come first. **Add a source in Sitemap** leads to where a list is added.
2. **Look at its first entry**, each field with what it holds now. When the data chosen holds its lists further in, **Which list** offers them.
3. **Check what each part shows.** Beside each text, a picture's image and words, a link's address and each input of a component, choose a field, the entry's **Key** or **Position**, or **Leave as it is**.
4. **Save.** One save stores it all.

**A field is chosen for you where the names match.** A part whose own words are a field's name takes that field: the text *Price* takes `price`. Otherwise a heading takes a field with a usual name, such as `name` or `title`, a text `description` or `summary`, a picture `image` or `photo`, a link `url` or `link`, in English or in French. A picture's words take what the heading took. A name that only looks alike is never taken, and nothing is stored before **Save**.

**What Save stores** is the repeat and the place of each value, never the data. A value takes the place of the whole text or address. When that text comes from a translation, the translation stays in **Translations**, where another place of the site may use it. Fixed IDs are listed before they are removed. A state list and a generated policy block stay outside a repeat. If the element changed meanwhile, select it again.

**The page then comes back with live data on**, so with the first real entry. The block says where the list comes from, and its **Turn it off** or **Show the first real entry** switches live data, as **Use Live Data** does. Live data is turned off by itself, with a message, when the source gave no entry, or when the page with its data does not show the element, as when another source of the page fails. A save made before the source answers leaves live data as it was.

**When the API does not answer**, the form says whether it cannot be read, refused, or is stopped by a setting. An earlier answer that was kept is shown in its place, and the form says so. Otherwise press **Try again**, or save now: the element is repeated with its own words, and you choose its fields later. Data that is no list cannot be saved as one: choose another. The names in the endpoint's response description can be chosen without their values. The API is asked as by a visitor who is not signed in, with the values **Variable Emulation** holds for the page's address.

Each time the panel asks for an entry, it counts as one of the changes you may make on this server, though nothing is changed. When that limit is reached, the form shows the limit's own message, and you go on by names.

**More options** holds the name of an entry, made from the list's (*products* gives `product`), **Show one entry only** with that entry's exact key, for a repeat inside no other, and a field that is not listed, typed one name for each step.

**Change repeat** opens the same form, filled in. A part the entry fills offers **Fixed words** or **Fixed address**; a blank removes what stood there. **Remove repeat** lists the places that use the entry: type fixed words or an address for each one to keep. A list inside that needs the entry loses its repeat too. **Save as Component** and **Save as Snippet** take an element that is inside no repeat and holds none.

#### Previewing a repeat

A repeated element shows once, with the **Repeated** mark. Each value shows its name, the last of its path, or, with live data, what the first entry holds, and the mark counts the entries. The mark warns when the repeat is near a limit.

On a repeated element or one inside it, **What the entry fills** lists every place that takes a value: each **Text**, **New text** after what the element holds, attributes, a component's inputs. The editor offers `alt` on `img` and `area` alone. An existing `alt` binding on another element is shown too, so you can remove it. **Insert value** fills one: choose **Entry**, **Key** or **Position** under the entry's name, the closest entry first, then a field, shown with what the first entry holds. A place already filled shows its value's name. Click it to change it.

The panel reads these values with `getRepeatEntry`, each cut at 200 characters. An address among them is written, never opened.

Place a component inside the element with **Add Element**, then **Component**, and select it to see its inputs. **Edit Params** opens them in a dialog, which stays open from one value to the next.

Use **Text** for ordinary words, and **Select** for words that come from an entry. A move that would take a value away from its entry is refused, and the page is shown as it was. A repeat is duplicated as a unit. [Repeating a part of a page](COMMAND_API.md#repeating-a-part-of-a-page)

#### `onMiss` — failure-mode fallback

Per-resolver; the values:

| Value | Behaviour |
|---|---|
| (absent, "fail-loud") | A failure short-circuits the page — see failure-mode table. |
| `render-empty` | Failure exposes the resolver's expose keys as **null**; page renders with null vars; a state store on the route bound to the same endpoint is seeded with them, and `data-state-show-empty="store.field"` (§10) then shows the "no data" UI. |

#### Multi-resolver — parallel execution + namespaced access

When a route has more than one resolver, `DataResolver::resolveMany()`
fires them all concurrently via `curl_multi_*` — total latency =
max(individuals), not sum. Each resolver gets its **own** cache lookup
(two resolvers within a route hitting the same endpoint + inputs
share the cache entry — same key-derivation rule applies).

**Exposed vars merge into the flat namespace** (`{{resolved:NAME}}`).
That merge is **collision-free**: `setRouteResolver` rejects at save
time any save where two resolvers expose the same key name to the
flat namespace.

```json
// REJECTED with reason: collision
[
    { "endpoint": "@books-api/get-book",    "expose": { "title": "data.title" } },
    { "endpoint": "@books-api/get-chapter", "expose": { "title": "data.title" } }
]
```

Authors disambiguate by **renaming** (`{ "bookTitle": "data.title" }`
on one, `{ "chapterTitle": "data.title" }` on the other). The
**namespaced-by-index** form addresses each resolver's own exposed keys
(`r0.bookTitle`, `r1.chapterTitle`); it does not lift the rule:

| Layer | Flat access | Namespaced access |
|---|---|---|
| PHP — template substitution | `{{resolved:bookTitle}}` | `{{resolved:r0.title}}` |
| PHP — array | `$vars['bookTitle']` | `$vars['r0']['title']` |
| JS — `window.QS_RESOLVED` | (store-keyed, not flat) | — |
| JS — `window.QS_RESOLVED_BY_INDEX` | — | `.r0.title` |

`r0` / `r1` / ... follow the resolver's position in the array. The
namespaced form is also emitted for single-resolver routes (`r0` with
the same data the template sees as flat), so authors who switch a
route between single and multi don't have to rewrite anything.

**Reorder is cache-safe.** An answer is kept under what its call is
made of (*Cache*, above), never under a position. Drag-handle reorder
in the list view changes the `r0` / `r1` addressing (and the
render-time execution order) but never invalidates cache entries.

#### Hydration handoff — `window.QS_RESOLVED` + `window.QS_RESOLVED_BY_INDEX`

Two globals get embedded in the rendered page when applicable:

```html
<script>
window.QS_RESOLVED = {
    "authProbe": { "sessionToken": "tok_...", "userEmail": "..." }
};
window.QS_RESOLVED_BY_INDEX = {
    "r0": { "sessionToken": "tok_...", "userEmail": "...", "wholeResponse": {…} },
    "r1": { "items": [...], "total": 97, "hasMore": true }
};
</script>
```

- `QS_RESOLVED` is **store-keyed**: it gives each state store (§9.6) of the
  route the values that the resolvers of its own endpoint expose under the
  names of its `response` and `both` fields, and never another endpoint's.
  The store shows them at once.
  - When it has them all, it skips its first fetch (`fetchOnLoad`): the
    data is already on the page.
  - When one is missing, it shows those it has and fetches as the page loads.
    That request asks for the first page again (each `both` field goes with its
    initial value, not with the cursor the server gave), and its answer replaces
    what was shown, a list marked `append` included. If it fails, what the
    server gave stays.
  - Every later fetch (search, paginate, load more) works as usual, and adds to
    a list marked `append`.
- `QS_RESOLVED_BY_INDEX` is **resolver-index-keyed**, mirroring the
  PHP-side `r0` / `r1` namespace (`{{resolved:r0.title}}`) for client-side code that wants
  explicit per-resolver addressing.

A resolver with server delivery contributes to neither block. An unrecognised
value in the file also keeps the data on the server. Shared resolvers
keep their original indexes. When a route has a server-only resolver, a store
receives values only when every response or both-direction field has one matching exposed value. A null value
counts as present. A store without a seed uses its own fetch settings. A block
with no data is omitted. Titles, text, attributes and PHP templates can still
read all exposed values. Anything the page prints is public.

Both blocks — like every inline `window.QS_*` block the runtime handoff
writes — carry `<` and `>` as `\u003C` and `\u003E`, so the page source shows
the escapes. JavaScript reads the values unchanged — a field holding
markup reads back as the same string — and no value can end the
`<script>` element it travels in.

Editor mode skips both — emulation drives the preview's resolved
values, not the production resolver.

#### Failure modes — what makes the page 200 / 404 / 500

`onMiss` operates per-resolver. With multi-resolver routes, **the
strictest unrecovered failure wins**: any single resolver that fails
without `render-empty` short-circuits the whole page.

| Single-resolver outcome | Multi-resolver outcome | Page result |
|---|---|---|
| Resolver succeeds | All resolvers succeed | **200** — template renders with vars populated |
| The source is down (*Cache* above) and a good copy is kept | Each resolver whose source is down has one | **200** — template renders with the last good copy; `X-QS-Resolver-Cache` reads `stale` |
| The source is down, no copy is kept, no `onMiss`, **on a page with a `repeat`** | Every other resolver succeeds, or fails this way too | **200** — the page keeps its own words, and one sentence in the page's language says that the information cannot be read, where the source's first repeat would stand |
| Resolver fails (any failure: upstream 4xx/5xx, a curl error, a wrong setting) + `onMiss: render-empty` | At least one resolver fails this way; all other failures are also `render-empty` | **200** — template renders with null vars for the failed resolver(s); a state store's `data-state-show-empty` (§10) drives the "no data" UI |
| Resolver fails + no `onMiss` + upstream **4xx** | Any resolver fails this way | **404** — render the project's `templates/pages/404/404.php` (or a flat `templates/pages/404.php`; a plain page when it has neither) (the slug doesn't exist; matches the `/products/red-vase` not-found pattern) |
| Resolver fails + no `onMiss` + upstream **5xx or curl error** | Any resolver fails this way | **500** — the project's own 500 page, drawn from its structure whatever page was asked, else from its `templates/pages/500/500.php` (or a flat `templates/pages/500.php`); a plain sentence when it has none. A built site draws the compiled `500.php` alone, which its build writes when a page of the site reads data (the upstream is down; the page can't render meaningfully) |
| The call cannot be made because of a **wrong setting** + no `onMiss`, or with it on a page with a `repeat` (endpoint missing from registry, an API key that is not saved or is for another address, a refused `method`, `auth`, `headers` or token source, `callableFrom: client` server-side call, an address the outbound guard refuses, etc.) | Any resolver fails this way | **500** — the same page: a visitor reads nothing of why (below). |

**Where the reason of a wrong setting is read.** Always in the PHP error log, one
line for each call that could not be made, with its route and resolver index, when
`render-empty` lets the page be drawn too. In the place of the page, in two cases: in the
Visual Editor with **Use Live Data**, for somebody who may read the project's APIs
(`listApiEndpoints`), and for anybody on a development installation or a built site
run in development (`QS_ENVIRONMENT=development`). A viewer who opens the page reads the
site's own error page, as a visitor does: the reason names an API and its server.

`$GLOBALS['__qs_resolver_failure']` is populated for `404` / `500`
template branches with `{ route, status, error, resolverIndex }` so the
template can log the first unrecovered failure.

#### Editor emulation panel

`?_editor=1` activates emulation: the production resolver is **not
fired**, and routeParams + resolved vars come from a base64-encoded
`_emulate` JSON payload in the URL. The visual editor's emulation
panel provides:

- **Inputs panel** — every route `:name` segment + every expose key of a
  single-resolver route, editable as text inputs. Schema-driven defaults
  pre-fill the expose inputs (text, number and boolean values) from the
  endpoint's `responseSchema` when one is declared, the first time, before
  anything is saved for the page.
- **Live-data toggle** (`?_live=1`, **Use Live Data**) — runs the REAL resolver instead
  of the emulation. Useful for validating the page against real API
  responses while still using the editor's emulated routeParams. A call
  that cannot be made says why there (*Failure modes*, above). A repeated
  element has the same switch in its own block (*Repeating an element*, above).

The panel stands in the place of Select's buttons. Pressing **Select** closes it
and gives them back.

#### Admin authoring — list view + per-config modal

Sitemap → a row's actions menu ⋮ → "Configure resolver" opens the **list
view** modal (`sitemap-resolver-list.php`). Single-resolver routes
show with one entry; multi-resolver routes show all entries; routes
without a resolver show an empty state with "+ Add resolver". It is the
panel's one modal (§5.1), its focus on "+ Add resolver": its × at the top
right, Escape or the backdrop closes it, and the focus goes back to the
route's ⋮. A remove or a reorder draws the rows again, the focus staying
on the control that held it.

| Action | Effect |
|---|---|
| A row's pencil | Opens the per-config modal (`sitemap-resolver.php`) scoped to that index. Save patches that slot via `setRouteResolver { route, resolver, index: N }`. Why a save was refused stands above its buttons, in view whatever part of the form is. Its focus starts on the endpoint picker; Cancel, the × at its top right, Escape or the backdrop return to the list view. |
| A row's bin | Asks first, naming the resolver and the route (*Remove the resolver r0 of /blog?*), and says so when it is the route's only one: the route then renders without server-side data. Its red **Remove** POSTs `setRouteResolver { route, index: N }` (no `resolver` body = remove-at-index). |
| Drag handle ⋮⋮ | Drag-and-drop reorder. Applies immediately via `setRouteResolver { route, resolver: [reorderedArray] }` — no separate "Save order" button. |
| + Add resolver | Opens the per-config modal in append mode (`editIndex = current length`). Save inserts at end. |

The per-config modal's sections (endpoint picker, inputs editor,
expose editor, cacheTTL, onMiss) carry live UX scaffolds —
endpoint picker filters out `client`-only endpoints + surfaces
orphans; inputs name picker uses the endpoint's declared `parameters`
when present (free-text fallback otherwise); expose path picker uses
the `responseSchema` when present (free-text fallback otherwise);
cacheTTL input disables when auth isn't cacheable.

**Send the data to the visitor's browser too** sits below the exposed values.
New resolvers start unchecked. A saved resolver without a delivery setting
opens checked and keeps the setting omitted if saved that way. An unrecognised
setting opens unchecked and is marked **Server only**. Saving an
unchanged form leaves the sidecar alone. The form names state stores on the
selected endpoint and the resolver list marks entries with **Server only**.

Save validation
runs client-side (per row) and server-side
(per-config + cross-resolver collision detection in `validateResolverConfigs`).

The sitemap badge on resolver-bound routes shows `resolver` (single)
or `resolver × N` (multi). Tooltip lists each endpoint comma-
separated.

---

### 9.8 Sitemap (/admin/sitemap)

Visual route tree, reachability analyzer, layout toggles, and `sitemap.txt`
generator — all backed by `getSiteMap` + `addRoute` / `deleteRoute` +
`setRouteLayout` + `analyzeReachability` + `setSiteMapConfig`. The runtime +
matching algorithm live in [ARCHITECTURE §6.3](ARCHITECTURE.md); this section
covers the editor UX.

**Tree**. One row per route, hierarchical. Each row carries:

- **Name** (left) — the leaf segment, monospaced.
- **Path** (right) — the full path, muted by default. Param routes render
  their `:name` segments in the project's accent color, with a small
  `[N param(s)]` chip appended. Static routes show no chip.
- **Layout toggles** — two icons that flip the route's visibility in the
  global **menu** / **footer** (calls `setRouteLayout`). Optimistic UI;
  the reachability section re-renders after each toggle since visibility
  affects which routes count as reachable.
- **Actions** (always in view) — `+` to add a child (a route at the deepest level, the fifth, has none), `⋮` to open the
  context menu (Add child / View in editor / Open page / Edit title /
  Configure resolver / Delete route, with Delete disabled for the home route).
  The menu opens with the focus on its first item; the arrow keys move through its items, and Escape or Tab closes it,
  the focus back on its `⋮` (Tab then moves on from there).
  Delete route asks first, naming the route (*Delete route /blog?*), and a route
  with children says how many go with it; its red button says *Delete route*.
  View in editor opens the editor on that page: the **Edit:** list set to it
  and the preview showing it.
  Home is the site's root, so its children are the top-level routes: on home,
  `+` and Add child open the form `+ Add root route` opens.

The tree-toggle chevron expands / collapses parent nodes. Expanded state is
remembered locally so re-renders (after add / delete / layout toggle) keep
their shape.

**Inline Add Route form**. The `+ Add root route` button (or the per-row
add-child action) opens a one-line form right where it'll land in the tree.
Each segment of the name is validated client-side against the same rules
the server enforces in `addRoute.php`:

- **Literal segment** — lowercase letters / digits / hyphens (no leading or
  trailing hyphen).
- **Param segment** — a `:` prefix followed by a lowercase identifier
  (starts with a letter or underscore, then letters / digits / underscores).

Separators are `/` for nested paths. An invalid segment surfaces inline
("Invalid segment `:UPPER`…") without hitting the API. The Sitemap form reports
an existing route as an error. In the command console, enabling `skipExisting`
reports that the route was skipped and leaves the existing page intact.

The new page gets a title at once, in each of the site's languages, and so does
each parent page made on the way: the last part of its address in words
(`join/our-terms`: *Our terms*). A title that is already there is kept. A page
whose address ends with a parameter gets none, since it shows the address's own
value. **Edit title** changes it.

**Conflict warnings**. When the server accepts the route but flags it as
ambiguous (param at a level with exact siblings, or two params at the same
depth), the success toast is followed by one warning toast per entry in the
response's `warnings` array. The matching rule still picks a winner at
runtime (more literal segments wins; declaration order breaks ties — see
ARCHITECTURE §6.3), so the toast is a "did you mean this?" surface rather
than a block.

**Edit title**. The context menu's `Edit title` opens a modal with one
input per active language pre-filled from `page.titles.<route>` (read
through the panel's one list of the site's words, `getLangList` +
`getTranslations`, again at each open). Save dispatches `setTranslationKeys` once per changed
language and re-fetches on the next open. It is the panel's one modal
(§5.1) and opens at once: while the words load the focus waits on
Cancel, and the first field takes it once drawn. Its ×, Cancel, Escape
or the backdrop closes it, and the focus goes back to the route's ⋮ (the
same route's, when a save drew the tree again), as from the resolver
dialogs (§9.7).

**Reachability**. Below the tree, the reachability section runs
`analyzeReachability`: total / reachable / orphan counts, an orphans list
with a hint, the global menu + footer links, and a per-route link graph
table. The banner takes the warning colour when any orphan is detected, and the success colour when every route is reachable.

**Sitemap File**. At the bottom, under a base-URL input, filled in with the
installation's address, or with the project's own, `/p/<projectId>` included,
where it has a host of its own: **Select your links**, one row per route showing its first URL (and ×N langs when
multilingual), listed when the page opens by `getSiteMap` with that base. A
click strikes a route out of the sitemap and a second brings it back; the
header counts the pages kept. Another base URL (on Enter, or on leaving the
field) redraws the links, and so does adding or deleting a route on the
page; both keep the routes struck out and the custom URLs typed, and only
opening the page reads the saved ones. A custom-URLs textarea takes one URL
per line (for pages outside the route system). **Generate sitemap.txt**
calls `setSiteMapConfig`, which owns **both** writes — the excluded-routes /
custom-URLs sidecar and the published `sitemap.txt` — and a warning names
any custom URL it left out (not a full address). The page then reads the
file back through `getSiteMap/text`, which applies the same saved
configuration to the same routes, and shows it read-only under the button
with its URL count and a Copy button; the box appears once Generate has
run. Reading and writing are separate commands on purpose: `getSiteMap` is
a pure read (`content.read`), while what the published sitemap contains is a
write (`route.write`).

| Concern | Where |
|---|---|
| Tree + reachability + add form + Sitemap File logic | `public/admin/assets/js/pages/sitemap.js` |
| The route tree, the flags and the coverage badges, shared with the Dashboard's site map card | `public/admin/assets/js/core/sitemap-tree.js` (`QSSitemapTree`) |
| Page shell | `secure/admin/templates/pages/sitemap.php` + `sitemap-edit-title.php` partial |
| Server commands | `addRoute`, `deleteRoute`, `getSiteMap`, `setSiteMapConfig`, `setRouteLayout`, `analyzeReachability`, plus `validateTranslations` (the summary), `setRouteResolver` (§9.7) and, for Edit title, `getLangList` / `getTranslations` / `setTranslationKeys` |
| Route schema | A project's `secure/projects/<project>/routes.php` (writable via the commands; `varExportNested()` preserves nested string keys) |
| Param syntax helpers | `secure/src/functions/routeHelpers.php` — single source for the `:name` ↔ `__name` filesystem sanitisation (NTFS reserves `:`) |

### 9.9 Verb picker (interactions, page events)

The structured authoring UI for every `{{call:verb:args}}` interaction in
the admin. Lives in `preview-js-interactions.js`. This section documents
the surface — the catalog metadata + the picker UI contract. See
[docs/DESIGN_DECISIONS.md](DESIGN_DECISIONS.md) "Picker overhaul" for the
design rationale + alternatives weighed.

**Where the picker appears**

- **Interactions panel** (element-level) — Add Interaction form, both the
  verb dropdown and per-arg inputs.
- **Page events panel** (page-level) — a parallel form (`peForm*`
  references in the JS). Its `selector`, `class` and `matchTarget`
  arguments are plain text fields and its `eventArg` argument a visible
  text field: those four pickers are drawn in the element form only.
- **Post-fetch actions** — each action row of an API-call interaction (a
  verb dropdown and that verb's arguments) is built by the same
  `_createArgRow` helper. The complex element wizards do not use it.

#### 9.9.1 Verb categorisation

Each entry in `secure/src/functions/qsVerbCatalog.php` declares an
optional `category` field. The picker groups verbs by category in a
fixed render order (most-authored first); a category the list does not
know comes after `general`, in alphabetical order, and before Uncategorized:

| Category | Display label | Verbs |
|---|---|---|
| `dom-toggle` | DOM toggles | show, hide, toggle, toggleHide, addClass, removeClass, setValue |
| `form` | Forms | validate |
| `fetch` | Fetch / network | fetch |
| `auth` | Auth | saveToken, clearToken, refresh, exchangeMagicLink, requestMagicLink, logoutServer |
| `nav` | Navigation | redirect, scrollTo, prevent |
| `state-store` | State stores | store, setState, fetchState, onScrollFetchState |
| `focus` | DOM focus | focus, blur |
| `display` | Rendering / display | filter, renderList |
| `general` | General | toast (intentionally cross-cutting) |
| *(missing)* | Uncategorized | *defensive bucket — verb forgot to declare* |

The `general` bucket is INTENTIONAL placement for cross-cutting
utilities. The `uncategorized` bucket is a DEFENSIVE fallback, rendered
LAST so authors notice that the verb forgot to declare a category.

#### 9.9.2 Search-as-you-type (QSSearchableSelect)

The picker's long lists (the verb, `api`, `apiEndpoint`, `route`, `routeParam`
and the storage key's list) are wrapped with `QSSearchableSelect` (`enum` and
`store` stay native selects, and `translationKey` is the translation-key
picker's own search field) — a
reusable combobox primitive at
`public/admin/assets/js/core/searchable-select.js`. So are the event of an
element's interaction (each event's explanation as its description),
the Complex tab's kind picker (§8.7), the header's project list (§8.0) and a workflow
parameter marked searchable (§8.12).
Behaviours:

- Wraps a native `<select>` (kept in DOM as data store, visually hidden).
  All existing code that reads `.value`, listens to `change`, or
  inspects `<option>` data-attributes keeps working.
- Trigger button shows the current value + chevron; clicking opens a
  dropdown with a search input at the top.
- **`currentOnTop`**: the chosen option's text is the dropdown's first
  line, whole, above the search, and the list under it holds the others.
  The header's project list sets it, as its badge may cut a long name.
- **`currentCopy`** (`{ title, done }`): that first line gains a button
  copying the chosen option's value: in the header's project list, the
  project's id.
- **`fitOptions`**: the dropdown is as wide as its longest row, at least
  its trigger and never wider than the window, where it would otherwise be
  its trigger's width. The visual editor's Edit list sets it, as its rows
  are short names and its trigger may be narrow.
- **`typed`** (`(text) => words`): a text can be the value too, and not
  only a way to the rows. While one is typed the first row says so, in the
  caller's words, and Enter takes it; leaving the list by a click
  elsewhere or by Tab takes it as well, with no `change` event, and Escape
  leaves the select as it was. `isTyped()` tells such a value from one
  that was picked. The History page's Command filter sets it (§9.18).
- **Named by its select.** The trigger takes the select's name — its
  `aria-labelledby`, else its `aria-label`, else the `<label for>` that
  points at it — with the value after it, as a native select reads
  ("Kind: Accordion"). A `<label for>` is pointed at the trigger, so a
  click on the label opens the list and a second click closes it;
  `destroy()` points it back. A label that wraps the select already has
  the trigger as its control. A select that nothing names gives a
  nameless trigger: the picker's own argument lists (`api`, `apiEndpoint`,
  `route`, `routeParam`) and a post-fetch action's verb list are in that
  case, their row's label not pointing at them.
- **Its words are the panel's**: `common.selectPlaceholder`,
  `common.search`, `common.noResults`, `common.noMatchesFor` and
  `common.createFromSearch`, which `layout.php` ships on every page
  (§7); a caller's own option wins.
- **`refresh()`** re-reads the select after code changed its options,
  its value or its `disabled` without a `change`: the trigger follows
  the select's `disabled`, which the constructor mirrors too.
- **Search matches**: case-insensitive substring against option
  `value`, `textContent`, AND `data-description` (either field counts).
  Empty query shows everything.
- An option's `data-description` shows as a line under its item (two
  lines at most) and, whole, as the item's `title`, which the panel's
  bubble shows on hover (§5.1, *Tooltips*).
- Optgroups become labeled categories; empty groups hidden when
  filtering; empty result shows `No matches for “<query>”`, the query as
  typed.
- Keyboard nav: ArrowUp/Down move focus, Enter selects, Escape closes
  + returns focus to trigger (in a dialog, the dialog stays open), Tab
  closes + moves on from the trigger, as from a native select.
- Dropdown uses `position: fixed` to escape `overflow:hidden` parents,
  on the page's body, or, for a trigger inside a dialog (§5.1,
  *Dialogs*), in the dialog's layer: above the dialog, its keys the
  dialog's.
  Width matches trigger exactly, or the caller's `minWidth` when the
  trigger is narrower (the header's compact menu), moved left as far as
  it must to stay in the window. Flips upward when trigger is low on
  the viewport. Re-anchors after every filter so a 1-item visible list
  hugs the trigger.

The widget is as wide as its container (`width: 100%`); no minimum width is set.

#### 9.9.3 Event filtering

Each verb in `qsVerbCatalog.php` declares an `events: [...]` array of
DOM events it's meant for (`onclick`, `onsubmit`, `onload`, …). The
picker filters the verb dropdown by the currently-edited event:

- `onScrollFetchState` declares `events: ['onload']` → only appears when
  authoring `onload`.
- `exchangeMagicLink` declares `events: ['onload']` → a page event, or the `onload` of an element that has one (`img`, `iframe`, `body`).
- `redirect` declares `events: ['onclick', 'ondblclick', 'oncontextmenu',
  'onkeydown', 'onkeyup']` → element-interaction events.
- `prevent` declares `events: ['onclick']` → a link. A form's submit
  needs none: the page keeps a form whose chain sends something, or that
  has no action of its own ([ARCHITECTURE.md §9.0.1](ARCHITECTURE.md)).

A **Show all** checkbox under the verb picker overrides the filter for
the unusual cases (e.g. authoring a custom event chain). The filter
runs in `_filterFunctionsByEvent` (`preview-js-interactions.js`).

#### 9.9.4 inputType taxonomy — canonical reference

Each verb's arg can declare an `inputType` hint in
`secure/src/functions/qsVerbCatalog.php`. The catalog metadata IS the
dispatch table — `_createArgRow` in the picker JS reads
`arg.inputType` and routes to the matching handler.

This table is the canonical inputType reference; the consumer columns
(picker UI + metadata fields + example) are everything an author or
maintainer needs to know about a given inputType. The server-side
validator (`interactionHelpers.php::validateInteractionArgs`) honours
these hints too — today checks required-arg presence and the
`routeParam` constraint that values must match the page's `:name`
segments.

| inputType | Picker UI | Metadata fields | Used by |
|---|---|---|---|
| *(default)* | Plain `<input type="text">` | — | Any arg without an inputType hint |
| `selector` | Searchable autocomplete from page's `#id` / `.class` / tag tokens | — | show.target, hide.target, focus.target, scrollTo.target, … |
| `class` | Searchable autocomplete from page's classes (no leading `.`) | — | show.hideClass, addClass.className, … |
| `eventArg` | Auto-injected hidden input (the `event` keyword arg) | — | prevent.event, filter.event |
| `matchTarget` | GitHub-style tokenfield — selectors OR attribute names | — | filter.matchAttr |
| `enum` | Native `<select>` from arg `options` | `options: [string,…]` (required), `default` (optional) | scrollTo.behavior, toast.type, saveToken.storage, clearToken.storage, store.storage |
| `store` | Native `<select>` of current page's state-store IDs | — | setState.storeId, fetchState.storeId, onScrollFetchState.storeId |
| `api` | QSSearchableSelect of `@apiId` (no endpoint segment) | — | refresh.apiRef |
| `apiEndpoint` | QSSearchableSelect of `@apiId/endpointId` | — | exchangeMagicLink.endpoint, requestMagicLink.endpoint, logoutServer.endpoint |
| `route` | QSSearchableSelect of project routes; with `allowExternal: true`, a `Custom URL…` sentinel swaps the row to free-text input | `allowExternal: bool` (default `false`) | redirect.url *(allowExternal)*, exchangeMagicLink.returnTo, requestMagicLink.returnTo |
| `routeParam` | QSSearchableSelect of `:name` segments extracted from the current page's route slug | — | exchangeMagicLink.paramName |
| `translationKey` | `QSComplexWizard.createTextKeyPicker` (a search field over the list of the site's keys, and a Create form when the key typed is not one of them, for a role that may run `setTranslationKeys`); with `allowFreeText: true`, a `Custom text…` sentinel swaps the row to free-text input. A positional arg the catalog marks `translationKey` is looked up in the page's language on the server (§9.9.7) | `allowFreeText: bool` (default `false`) | toast.message *(allowFreeText)* |

**A class or an id with a character of a selector's own.** The `selector` and `matchTarget` pickers offer `md:flex`,
`w-1/2`, `404` or `grid-cols-[1fr,2fr]` by its name, `.md:flex`, and save the selector that finds it, `.md\:flex`,
which the runtime hands whole to `querySelectorAll()`. A comma of the name's own stays inside its argument. The
`class` picker saves the name alone, as it is.

#### 9.9.5 Hybrid-picker pattern (`allowExternal` / `allowFreeText`)

Two inputType handlers carry a per-arg flag that opts in to a "Custom
…" sentinel — the first row of the route list, or a button under the
translation-key picker — that swaps the row from picker mode to a
free-text input + a `←` back button.

- `route` + `allowExternal: true` (`redirect.url`) — picker shows
  registered routes; the `Custom URL…` sentinel lets the author type
  any URL (external, anchor, scheme-prefixed). Picker mode is the
  default; back button returns to it.
- `translationKey` + `allowFreeText: true` (`toast.message`) —
  picker shows the project's translation keys; the `Custom text…`
  sentinel lets the author type a raw string for one-off / debug
  toasts. Back button returns to the picker.

The hybrid resolves the typo-vs-flexibility tension: typing the URL
or raw string is one click away, but the picker is the primary path.

Edit pre-fill auto-swaps to custom mode based on a heuristic:
- `allowExternal`: value doesn't start with single `/` → custom mode.
- `allowFreeText`: value doesn't match dotted-identifier pattern OR
  contains whitespace → custom mode.

The auto-swap means re-editing an interaction with a saved
`redirect.url = "https://other.com"` correctly shows the URL in custom
mode + pre-filled (vs. dumping it as a "(legacy)" picker option).

#### 9.9.6 Required-arg validation

Save is blocked when a required catalog arg (every arg not marked
`required: false`) has an empty value at its positional index. Two-layer check:

**Client side** — `_validateRequiredArgs` reads `availableFunctions`
(the same catalog the picker uses) before building the POST payload.
On failure:
- Red border on each offending input
  (`.preview-contextual-js-form-input--error`).
- Inline chip below each offending row
  (`⚠ <argName> is required`).
- Summary toast: `Missing required parameter: <name>`, or `Missing required parameters: <names>` for several.
- Form stays open; save did not fire.

Marks lift on first edit of the offending field (one-shot `input` /
`change` listener attached when the marks are painted); on a translation
key, a storage key or a response path, whose value sits in a hidden input,
they lift at the next save.

**Server side** — `validateInteractionArgs` in
`secure/src/functions/interactionHelpers.php` reads `qsVerbCatalog()`
and walks the same argspec. Wired into `addInteraction`,
`editInteraction`, `addPageEvent`, `editPageEvent`. Returns `400` with
field-level `withErrors([{field, index, reason, hint}, ...])` when a
required arg is empty, `422` when the verb itself is unknown to the
catalog. Defense in depth for direct API callers and batch imports.

#### 9.9.7 Translated arguments (catalog-driven)

When a verb arg declares `inputType: 'translationKey'`, the saved
value is stored as a translation key (e.g.
`{{call:toast:hello.world,info,4000}}`). When the page is rendered,
`CallTransformer` (`buildCallSegments()`, which asks
`getTranslatablePositionalIndices()`) reads the catalog, sees that the
`message` arg of `toast` carries the translationKey hint, and writes the
string of the page's language in its place: the live render looks the key
up as it renders, a multilingual build's page calls
`qs_translated_call_argument()` each time it is served, and a one-language
build writes its one translation when it is built:

```
en.json:  hello.world = "Hello world"
fr.json:  hello.world = "Bonjour le monde"
```

Rendered output (English request):
```html
<button onclick="QS.toast('Hello world', 'info', '4000')">…</button>
```

Rendered output (French request):
```html
<button onclick="QS.toast('Bonjour le monde', 'info', '4000')">…</button>
```

The source JSON is identical for both languages — multilingual works
natively. Custom text passes through unchanged: a raw string like
`"Hello world!"` has no translation, so `qs_translated_call_argument()`
(`runtimeHandoff.php`) writes the raw value. This is the server's rule
for every positional `translationKey` arg, whatever `allowFreeText` says.

The live render calls `CallTransformer::transform()`; a build takes the
same chain as segments (`transformSegments()`) and writes each translatable
argument as a `qs_translated_call_argument()` call (or, in a one-language
build, its one translation), so both write the same JavaScript. A verb's
positional arg is translated by declaring the inputType in the catalog,
with no change to a renderer.

#### 9.9.8 Files

| Concern | Where |
|---|---|
| Catalog (single source of truth) | `secure/src/functions/qsVerbCatalog.php` |
| Picker JS (verb + arg rendering, validation, save) | `public/admin/assets/js/pages/preview/preview-js-interactions.js` |
| Combobox primitive | `public/admin/assets/js/core/searchable-select.js` |
| TranslationKey picker primitive | `public/admin/assets/js/pages/preview/contextual-complex/text-key-picker.js` |
| Route datalist primitive (complex wizards) | `public/admin/assets/js/pages/preview/contextual-complex/route-input.js` |
| CSS (picker + hybrid layouts + validation styles) | `public/admin/assets/css/searchable-select.css` (the combobox, `.qs-searchable-select`); `public/admin/assets/admin.css` (the hybrid rows and the validation marks: `.qs-route-picker`, `.qs-translation-key-picker`, `.preview-contextual-js-form-input--error`) |
| Server validator | `secure/src/functions/interactionHelpers.php` (`validateInteractionArgs`, `routeParamsForPageSlug`) |
| Save commands wired | `secure/management/command/addInteraction.php`, `editInteraction.php`, `addPageEvent.php`, `editPageEvent.php` |
| Translated arguments | `secure/src/classes/CallTransformer.php` (`getTranslatablePositionalIndices`, `argumentSegment`, `resolveSegments`), `secure/src/functions/runtimeHandoff.php` (`qs_translated_call_argument()`, the lookup and the fall-back to the raw value) and `secure/src/classes/JsonToPhpCompiler.php` (a build's) |

#### 9.9.9 Authoring a new inputType

Adding a new inputType is a four-touchpoint change:

1. **Catalog** — declare it on the relevant arg in
   `secure/src/functions/qsVerbCatalog.php` (`'inputType' => 'newType'`
   + any metadata fields like `options`, `allowExternal`,
   `allowFreeText`).
2. **Picker JS** — add a branch in `_createArgRow`
   (preview-js-interactions.js) that calls a `_renderNewTypeArgRow()`
   helper. Helpers return the visible row element; the param
   collector reads from a `.preview-contextual-js-form-input`-classed
   descendant.
3. **Server validator** *(if inputType-specific constraints apply)* —
   extend `validateInteractionArgs` in
   `secure/src/functions/interactionHelpers.php` with a new `reason`
   (e.g. `invalid_<type>`) and the constraint check.
4. **Docs** — update the table in §9.9.4 above (this is the canonical
   reference; no parallel table exists in COMMAND_API.md). Append a
   `DESIGN_DECISIONS.md` entry under "Picker overhaul" capturing why
   this new type instead of overloading an existing one.

The minimum-viable new inputType is text-only — no metadata fields,
no validation; just a rendered picker.

---

### 9.10 Storage registry & cookie consent (/admin/storage)

The storage registry is the single declared list of every browser-storage key
the site uses (`localStorage` / `sessionStorage` / `cookie`), and the source for
the GDPR cookie-consent layer and the Cookies page generated from it. It is
**browser-storage only**; what the site sends out (to APIs and sign-in providers)
and every outside server it names (what its pages load from or link to) are the
**privacy helper** (§9.11). The two sit together under the **Compliance** menu
group.

The page, from the top: the **Cookies page** section (below); the toolbar (**Add
storage key**, **Scan / reconcile**, **Generate consent layer**, **Refresh**), with
the scope filter and, on a project of two or more languages, the language selector;
the scan's results, once a scan has run; then the registry's keys, a card each, and
under them the group **Kept by QuickSite itself**.

**Registry CRUD.** Each entry has `id` (the key name), `scope`, a GDPR `category`
(`essential` / `functional` / `analytics` / `marketing`), an optional `retention`
(enum + custom), and a `description` in each language. A preset retention (`session`,
`1d`, `7d`, `30d`, `90d`, `1y`, `persistent`, `signout`: *until you sign out*) is stored as that
value and shown as a word: in the panel's language in the dialog and on the key's card, in the
page's language on the Cookies page. **Custom…** is a duration, a whole number from 1 to
9999 and a unit (days, weeks, months, years), stored as the number and the unit's letters
(`13mo`, `2w`) and shown the same way, counted in the reader's language (*13 months*, *13
mois*). The dialog offers no free text: a key that already holds another text (written before,
or sent through `addStorageItem` / `editStorageItem`, which accept any) shows it as written, and
its dialog opens on that text, kept by a save. A key may have no retention: the list's first
choice, **— None**, is the dialog's choice for a key that has none, and a save of it stores none
(`editStorageItem` replaces the item whole); a new key starts on **Session**. Picking `cookie` scope reveals
`domain` / `path` / `secure` / `sameSite` and **Set by**. Choose **Unspecified**,
**This site**, or a server declared under **Outside servers** in Privacy. The card
shows the setter when supplied. If a server declaration is removed, its address
stays on the card and remains the selected option when editing that cookie.
`consentRequired` is derived —
`essential` never needs consent; everything else does. Commands:
`listStorageItems` / `addStorageItem` / `editStorageItem` / `deleteStorageItem`.
A card's pencil opens the item dialog, in the panel's one modal (§5.1): the × at its
top right, Escape or the backdrop close it, and the focus stays inside it and goes
back where it was. A card's bin asks first, naming the key: the key leaves the
registry, the code that reads or writes it is not touched (the scan flags a key still
in use that is no longer declared), and a refusal stays in the question in the
server's words.
Every control of the page that sends a command (add, edit, delete, declare, scan,
generate) is drawn only for a role that runs that command.

**Kept by QuickSite itself.** Under the registry's keys, a group of its own lists
what QuickSite itself keeps in a visitor's browser for this site
(`listStorageItems`' `builtIn`), each entry only while it is kept: the theme
switch's key, `qs-theme-<projectId>`, while the site lets its visitors switch its
theme (below); the consent record, `qsp_<projectId>_consent_prefs`, while the site
asks its visitors something (the consent layer on, and something to ask); and the
sign-in's two cookies, `qs_oauth_session` and `qsp_<projectId>_qs_oauth_user`, while
a sign-in provider is offered. Its hint: *QuickSite keeps these in a visitor's
browser for this site, each only while the setting that needs it is on. They are
not keys of the registry: nothing here edits or deletes them, and the Cookies page
lists them.* A row has no pencil and no bin, as no command writes it. It shows the
name, the scope, the category, *no consent*, how long it is kept and what it is for,
in the language the page shows, and why it is there: *Kept while the site lets its
visitors switch its theme.*, *Kept while the site asks its visitors (the consent
layer is on).*, *Kept while a sign-in provider is offered.* The group stands outside
the scope filter and its counts: no filter hides it, and the filter counts the
registry's keys alone. One list gives these rows, the Cookies page's table and the
privacy page's sentence on what the site keeps in the browser (§9.11), so the three
cannot disagree.

**The storage-key picker.** The fields of the panel that name a storage key take it
from one picker, never as typed text: the `data-storage-show`, `data-storage-value`
and `data-auth-source` attributes in the parameter editor (§10), the `key` argument of
`saveToken`, `clearToken` and `store` in the Interactions tool, a state store's
`localStorage` and `sessionStorage` start value (§9.6), and an API's token source and
refresh token source (§9.1).

- **The chip.** `qsp_<projectId>_` stands before the key as a grey fixed chip, as it
  does on this page's form. It is not part of the value.
- **The list** offers the declared `localStorage` and `sessionStorage` keys of the
  scope chosen beside it: the attribute's own scope, the `storage` argument of the
  verb (with no scope chosen there, both), the start value's kind, the token source's
  location. A `cookie` entry is never offered: these
  read and write browser storage, not cookies. The list has a search field. The
  registry is read each time a picker is drawn, into one list for all of them;
  opening a list shows that list again, and reads the registry again only after a
  read that failed. A key created in one picker is offered by the next without a reload.
- **Create new key…**, or a search that finds nothing, opens a form: the key's name,
  after the same chip, its scope (the one chosen beside it to start with), its category and an optional
  description, in the language a site's words are edited in (`editorLanguage`, §6). Creating declares the key with
  `addStorageItem`, picks it, and moves the scope beside it to the new key's. What the
  server refuses (a name already declared, whitespace, `__proto__`) is shown in the
  server's words, and nothing changes. Only a role that may run `addStorageItem` is
  offered any of this; every other role can still pick.
- **A key already saved is shown as it is and saved as it is**, whatever the registry
  says. What the row says of it, and what happens on the site:

| The saved key | The row | On the site |
|---|---|---|
| Declared for this scope | the key | read and written normally, under its category |
| Not in the registry | `(undeclared)` | with a consent layer on, never stored or read |
| Declared for the other scope | `(declared for <scope>)` | used in the scope the attribute or argument names, under the category it was declared with: it finds only what was stored there |
| Declared as a cookie | `(declared as a cookie)` | used in local or session storage, so it never sees the cookie |

When the registry cannot be read, the row shows the key and claims nothing about it,
nothing can be picked or created, and clicking the list tries again.

**The declared id is the name you use; `qsp_<projectId>_<id>` is the name the
browser holds.** Every project served on one host shares a single storage origin,
so `qs.js` prefixes each key with the project id on the way in and out — two
projects can both declare `cart` without touching each other's data. The prefix
applies on the live site and in a built site alike, so the two never disagree
about where a value lives. Everything you author names the **declared id**: the
registry, the `data-storage-show` / `data-storage-value` / `data-auth-source`
attributes, the verb arguments and the consent categories. The
translation happens once, inside `qs.js`, at the point of the read or write.

**Where you see the physical name.** Three places, so it is never a surprise:

- **While you type or pick.** The add/edit form shows `qsp_<projectId>_` as a fixed,
  non-editable chip immediately before the key box, so the whole browser name
  reads left to right as you fill in the part you own; the storage-key picker shows
  the same chip. On the form, the chip disappears when
  you switch the scope to `cookie`: QuickSite does not write a cookie you
  declare here — your own code does — so it is stored under exactly the name you
  type, held to what a cookie's name may be: no `;`, `,` or `=`, and never a name
  starting `qs_` or `qsp_` in any letter case, which QuickSite's own take (the
  form shows the server's refusal). (QuickSite writes three cookies for itself: the consent record and the
  signed-in visitor's session, both namespaced per project like storage keys are,
  and the sign-in's state store `qs_oauth_session`, one name on a host. None is a
  registry entry and none appears in this form: the page lists them, read-only,
  under *Kept by QuickSite itself*.)
- **On each card.** `localStorage` / `sessionStorage` entries carry a `stored as`
  line, so you know what to search for in the browser's developer tools;
  `cookie`-scope entries have none.
- **On the generated Cookies page.** Its first column is the physical name,
  composed at generation time from the project id, followed by one sentence
  explaining the prefix. The page is a disclosure document — a visitor who checks
  it against their own browser has to find the same names. The sentence appears
  only when the page actually lists a prefixed key.

Only the declared id is stored. The prefix is composed each time it is shown or
used and is never written into the registry: the declared id is what consent
categories are matched on, so an id baked into the stored key would stop matching
the moment the project was imported under a different name.

**Descriptions and languages.** A description is each language's own word, stored
as the translation key `storage.desc.<id>` (in the key, each character of the id that
is not a letter, a digit or `_` becomes `_`), not inline: each language keeps its own,
and each language's Cookies page shows its own, live, with no need to generate
the page again, but for a key's first description: the page shows it once it is
updated, and the dialog says so. On a project of two or more languages the page shows one language
at a time: **Descriptions shown in**, above the list, picks it, and the cards show
that language's descriptions, or say that the language has none yet. The language is
the panel's editing language (`editorLanguage`, §6): the page opens on the language
last edited anywhere in the panel, and a choice here carries to the visual editor and
the Translations page. Changing it reads and moves nothing.

In the item dialog the **Description** field has the project's languages in a picker
beside it (on a project of two or more languages, for a role that may save the item),
as Media's alt text has (§9.15): one language shows at a time, the picker and the page's
selector move together, and what was typed in a language is kept while another shows,
until **Save**. A save writes the languages edited and only them: an emptied language
loses its word, and every other language keeps its own. A rename keeps every
language's description. On a one-language project there is no picker and no selector:
the description is the one language's, as its pages show it.

A save whose description would not fit the shape of a
translation file (a word where that file holds a group of words, or a group where
it holds a word, in the language's own file or in `default.json`) is refused with
the server's words, the clash's own, as `setTranslationKeys` gives them, and
changes nothing: the item and its descriptions stay as they were. The dialog's error
shows in its body, above the buttons, where it covers no field.

**Scan / reconcile.** The toolbar's **Scan / reconcile** button runs
`scanStorageUsage`, which walks the project's structures (pages, menu, footer and
components: the `data-storage-value` / `data-storage-show` / `data-auth-source`
attributes and the `saveToken` / `store` / `clearToken` chains), the page events'
chains, the API endpoints' token sources and the state stores' start values, and reconciles against the
registry into four buckets:

| Bucket | Meaning | Action |
|---|---|---|
| **OK** | declared, and written or cleared somewhere | none (collapsible) |
| **Undeclared** | written or cleared but not in the registry — the GDPR gap | one-click **Declare** (the inferred scope + `functional`); when no scope can be inferred, the add dialog opens on the key |
| **Dangling read** | read (a binding, a token source, a start value) but never written, declared or not | review (likely a leftover) — not a GDPR item; the section shows only when it has a row |
| **Orphan** | declared but unreferenced | ignore (collapsible) — never nagged to delete |

**Generate the consent layer.** The **Generate consent layer** button (a dialog in
the panel's one modal, its × at the top right) runs `generateConsentLayer`, which
seeds two global structures — `consent-banner.json` + `consent-popup.json` — from
the registry (one popup
toggle row per category a visitor can choose, shown on a page exactly while that
category has a declared key, so a category declared later brings its row with no
generation again; Essential is always-on, locked)
and turns the consent rule on (below). They are on every page: the live render writes them
through `renderConsentLayer()`, and a build compiles both into the built site, whose pages
include them; unlike the menu and the footer, no route can leave them out. They are styleable
in the stylesheet editor and their texts are translation keys, edited like any other; the
structure commands take `menu`, `footer`, `page` and `component` only, so their nodes are not
edited in the visual editor. `qs.js` wires the **Accept all / Refuse all / Customize**
actions, through one listener on the page. Inside the banner and the popup every
`data-consent-action` works; anywhere else on a page, an element marked
`data-consent-action="customize"` — a footer's *Cookie settings* link, the policy
page's button — reopens the preferences, its toggles set from the visitor's
recorded choice, and only that action works there: no element outside the banner
and the popup can record a choice for the visitor. On a page without the popup it
does nothing, and a link keeps its own address. The visual editor toolbar gains two preview-only **Cookie banner** /
**Cookie popup** toggles beside Menu/Footer (they reveal the layers in the canvas
for styling, a banner no visitor would see included; they don't persist). In the canvas
the rows stay as generated, a category with no key keeping its row hidden.

The dialog, *Consent layer*, writes the banner and the popup alone, and holds no
route field. It names the page its banner links to, *The banner links to the Cookies
page at /cookies.*, or says *There is no Cookies page yet, so the banner shows no
link. Generate it in the Cookies page section of this page.* Its button is
**Generate** until the layer exists and **Update** after. When the Cookies page
exists and holds its blocks, `generateConsentLayer` writes those blocks again, never
as a rebuild (its answer's `policyRefreshed`), so the page's consent parts (below)
appear with the layer, and the result line and the toast add *The Cookies page was
updated too.* A page that holds none of the blocks is left as it is.

**The consent rule.** Once the layer is on, a value QuickSite stores is written,
read and kept only while the visitor consents to its key's category:

| The key | Write | Read | Kept |
|---|---|---|---|
| declared **essential** | always | always | always |
| declared in another category, **consented** | yes | yes | yes |
| declared in another category, **not consented** | skipped | answers nothing | deleted |
| **undeclared** | skipped | answers nothing | left where it is |

- **A refused write** is just that write, not the surrounding chain (`qs:consent:blocked`
  fires). **A refused read** answers as if nothing were stored, for every reader: the
  `data-storage-value` / `data-storage-show` / `data-auth-show` bindings, `QS.isAuthed()`,
  the sign-in token an API request sends, and a state store's `localStorage:` /
  `sessionStorage:` seed. It fires no event; the browser console's debug level gets one
  line per key and page.
- **What a refused category stored is deleted** from local *and* session storage, under
  the project's prefix: when the visitor's choice refuses it (the banner, the popup, the
  policy page's button), and at every page load, before anything shows a stored value.
  Page load covers a consent cookie that expired, a choice made in another tab, and a
  category asked again (below). Accepting again restores nothing: the site stores the
  value again the next time it writes it. A **sign-in token declared under a non-essential
  category** is no exception: refusing the category signs the visitor out.
- **What stays yours.** QuickSite deletes only what its own verbs store (local and
  session storage under `qsp_<projectId>_`), and only declared keys — an undeclared one
  is refused, never deleted. A cookie you declare is written by your own code, and so is
  anything your scripts or third-party tags store: clear it yourself on
  `qs:consent:changed`, which fires on every choice (`detail` is the choice).

**Asked again, per category.** A consent counts only while its category's
*fingerprint* — the category's declared keys and the consent version — is the one
recorded with the choice. Adding a key to a category, moving one in or out, or removing
one asks the visitor again for that category alone: the banner shows again, the
preferences reopen with that category unticked, and until the visitor chooses, its values
are refused and deleted; the other categories keep their consent and their values. An
essential key asks nothing. A change the keys do not show (a retention, a purpose, the
policy itself) asks again through the modal's **Ask visitors again** box, shown once the
layer is on: it raises the consent version, so every visitor is asked again for every
category (`generateConsentLayer` with `askAgain`). A build carries the fingerprints it
was built with: rebuild after a registry change.

The consent record is the cookie `qsp_<projectId>_consent_prefs` (an essential item), and
the `data-consent-show="granted|denied:<category>"` binding shows/hides elements on
consent state. The layer is dormant until generated, so existing projects are unaffected
until they opt in: with it off, nothing is refused and nothing deleted.

**Once generated, the layer stays on.** Nothing turns it off: **Generate** again
refreshes the banner and the popup from the registry and leaves the layer on. A site
that declares a functional, analytics or marketing key keeps asking its visitors — an
off switch would let it stop asking while it still stores what needs their consent.

**A site with nothing to ask shows no banner.** A site whose registry declares only
essential keys has no choice to offer a visitor, so no banner shows there and no consent
cookie is written. It is not an off switch: the consent rule stays on, so an undeclared
key is still refused; both structure files are still written; and a functional, analytics
or marketing key brings the banner back by itself at the next page load, with no
generation again (a build at its next build). On such a site the modal shows a warning in
place of the popup's rows line, and a **Create a banner anyway** box, which is not
mandatory (`generateConsentLayer`'s `essentialBanner`, kept in `consent.json`, default off):
ticked, the banner shows with the locked Essential row alone. The box governs that case
alone: while a non-essential key is declared a banner shows whatever it says. **Ask
visitors again** is hidden while no banner shows, and the result line and the toast say
that no banner was created and why. *No banner* does not mean *nothing to disclose*:
third-party embeds and scripts you wrote yourself are not in the registry and a banner
never gated them, which is a reason to keep a Cookies page.

When a policy is updated or deleted, QuickSite removes starting words its
generated blocks no longer need if the site uses them nowhere else and their
text still matches the starting text. An unreadable source keeps the words.

**The Cookies page.** A section of its own, at the top of the page, writes a
deterministic page listing what the site keeps in a visitor's browser. The table
adds a **Set by** column when a declared cookie names a setter. It shows **This
site** for cookies marked that way and for entries QuickSite itself keeps, the
outside server's name or address where specified, and an empty cell otherwise.
The *Consent layer* dialog writes the banner and the popup. Its intro: *A page listing what your site keeps in a
visitor's browser: the keys declared below and what QuickSite itself keeps. The
consent banner, when one shows, links to it.* The section is drawn for a role that
may read the consent status (`getConsentStatus`); a status that cannot be read is
said, *The Cookies page's state could not be read.*, and nothing is offered.

- **The route.** Until a page exists, a **Page route** field, prefilled `cookies`;
  a route recorded whose page is gone is prefilled instead, and said: *The previous
  route "cookies" no longer exists — generate to recreate it, or type a different
  one.* Once the page exists its route is locked, *Generated at /cookies*, with *To
  move it to another route, delete it and generate it again.* The route is recorded
  in `consent.json`, so there is exactly one Cookies page and no accidental
  duplicate.
- **Generate**, which becomes **Update** once the page exists, and beside it a red
  **Delete** (`deleteCookiePolicy`), asked first: *Delete the Cookies page at
  /cookies?*, the question naming its case from the status (`getConsentStatus`'
  `policyOwnParts`). On a page that holds parts of the author's beside the blocks,
  *This removes the Cookies page's blocks from /cookies. The rest of the page and its
  route stay.*; on any other, *This removes the route and its page.* A refusal stays
  in the question, in the server's words. The result line and the toast say which
  happened: *The Cookies page's blocks were removed from /cookies; the rest of the
  page and its route stay.*, *The Cookies page was deleted, with its route.*, or, for
  a recorded route already gone, *The Cookies page's route was already gone: it is
  forgotten.*; where a banner shows, they add *The banner no longer links to it.*
  Either way the route is forgotten and the banner loses its link. A Cookies page's
  route deleted any other way, on the sitemap or by Fresh Start, is forgotten the
  same way.
- **Rebuild the whole page**, a box, unticked. Ticked, a route that does not exist
  yet is written whole with no question, as it would be anyway; on a route that
  exists the command answers 409 `route.exists` and the section asks once: *Rebuild
  the whole page at /cookies?*, *The whole page is written anew from your settings:
  the parts you added to it are dropped.*, a red **Rebuild**, which sends it again
  with `overwrite`.
- **The warning**, a yellow box beside the buttons, for a role that may generate
  the page: *This page is written from your settings. It is not legal advice, and
  QuickSite cannot see everything your site does (a script you wrote, an embedded
  service, your server's own logs). Read it and check that it covers your site.* It
  is the panel's alone: the page carries no such line.
- **The stale line**, *This page no longer matches your settings.*, while the blocks
  a generation would write now differ from those the last one wrote
  (`getConsentStatus`' `policyStale`): a key declared or removed, or its scope,
  category or retention changed, the theme switch turned on or off, a sign-in
  provider offered or no longer, the consent layer turned on. The author's own
  nodes, a block's kept class and a reworded word never make the page stale.
- **Under Update**, the hint: *A regeneration rewrites each of the page's own blocks
  and keeps the rest of the page. What you added inside one of its blocks is
  rewritten too.*

The page is made of **blocks**, each one node QuickSite marks as its own, in this
order: the title; the intro; a **Change my cookie preferences** button right under
the intro (withdrawing consent must be as easy as giving it; the button is a node
marked `customize`); a table of every declared key (name / scope / category /
retention / needs-consent / purpose) and of what QuickSite itself keeps (the group
above: essential, needing no consent, their texts in every language the site's pages
read, in that language's words where QuickSite has them and in English where not);
the line that stands for an empty table; the note on a name's prefix; and a sign-in
section listing the OAuth providers the project's sign-in routes use — named as the
installation's provider list names them and linked to their `privacy_url` (§9.5), a
provider without one listed by name; a route that takes its provider from the
address lists every provider the project has keys for, in either set. If the server cannot
read that file, generation of the cookie and privacy pages stops before either writes.
Each block is
written only when it has something to say.

A route that does not exist, or an empty page, gets the whole page. On a page that
exists a generation changes the blocks alone: each one found is written again where
it stands, its own class kept as the page has it, so a block restyled by a class
keeps its look; a block with nothing left to say is removed; a missing one is added
beside its neighbours. The page's wrapper and its classes, and every node of the
author's before, between and after the blocks, stay. A copy of a block is the
author's: it loses the mark at the next generation and stays as it is. A route that
exists and holds none of the page's blocks asks first: *Add the Cookies page to
/cookies?*, *This route already exists: the Cookies page's blocks would be added to
its page, and everything else on it stays.*, **Add the blocks** (the command's 409
`route.exists`, sent again with `overwrite`). A page that already holds them is
written again with no question, unless **Rebuild the whole page** is ticked (above).

The section then says what was done: *The Cookies page was written at /cookies.*,
*The Cookies page's blocks were written at /cookies; the rest of the page was
kept.* or *The Cookies page at /cookies was rebuilt: the whole page was written
anew.*, then the languages its words were written in, and those that failed (*Its
words could not be written in:* and the languages, with a warning toast). On a page
an earlier generation wrote whole, whose parts carry no mark, a second line follows:
*An earlier generation wrote this page whole: its older parts are still on it,
beside the new blocks. Generate it once with “Rebuild the whole page” ticked to make
the whole page the generator's.*

The preferences button's paragraph, the consent record's row and a prefix note only
that row needs are the page's consent parts, written whenever the consent layer is
on, each carrying `data-consent-asks`, which `qs.js` follows at each page load: they
show while the site asks its visitors something (a functional, analytics or marketing
key declared, or **Create a banner anyway** ticked) and hide while it asks nothing,
as that cookie is set only by a visitor's choice. A key declared later so shows them
at the next page load, with no generation; the key's own row waits for **Update**,
like every row, and the stale line says so meanwhile. With no layer nothing would
hide them and nothing opens the preferences, so they are never written; the *Consent
layer* dialog's **Generate** writes the page's blocks again, so they appear with the
layer. `QS.openConsent()`, and an element of your own marked `customize`, keep
working on a site with nothing to ask: only what carries the attribute hides.

Such a site keeps no consent record either: at each page load `qs.js` removes it, as the page no
longer lists that cookie. Every way to the record is the engine's own, and a `customize` control
there opens a popup showing the locked Essential row alone, so nothing is lost. The one case with
something to lose is a script of your own that calls `QS.setConsent()` and gates on
`QS.hasConsent()` on a site declaring no non-essential key: that choice lasts until the next page
load, and it fails towards no consent. Declaring the key, which is what the registry is for, or
**Create a banner anyway** keeps it. A consent system of your own, with its own cookie, is
untouched.

With no row at all (no key, no theme switch, no sign-in, and no consent layer),
the page writes, in the table's place, one line saying the site's storage registry
declares no browser storage. It says *declares*: third-party embeds and hand-written
scripts are not in the registry, so the page cannot say the site stores nothing.
When the consent record's row is the table's only row, the table follows it
(`data-consent-asks`) and the same line is written beside it, hidden, to show in the
table's place while the site asks nothing; in the visual editor the table shows as
written.

**The theme switch's key in the policy.** When the project's theme mode and its
visitor toggle are both on (`setThemeMode`), the table also lists the key the theme
switch keeps a visitor's choice under, `qs-theme-<projectId>`: local storage,
essential, needing no consent, kept until the visitor clears it, set only by a click
on the switch. It is outside the registry and the consent rule — the click is the
visitor's own request to keep that choice — but a visitor checking their storage finds
it in the table, and this page lists it under *Kept by QuickSite itself*. Like every
row, it is the setting when the page is generated: after turning the switch on or
off, **Update** the page, as the stale line then says.

**Languages.** The banner's, the popup's and the policy pages' texts, the labels a
screen reader announces included, are written into every translation file the site's
pages read, only where a key has no text, so an edited text stays; a policy page's
generation writes only the words its blocks show. A policy page's
title is one of them: `page.titles.<route>` takes the policy's own title word
(*Cookie policy*, *Privacy policy*), and a title you wrote stays through every
**Update**. Each language's words
come from `<secure>/src/translations/<lang>.json`, read by key: a language with no file
there takes English's, and a new language is a new file there, with no code. A language
added after a generation starts from the default language's texts (`addLang`), which a
later generation leaves, as it leaves any text. The policy table's descriptions are
each language's own, rendered live on that language's page, so editing a description
updates the page immediately — regeneration is only needed for data changes (new keys,
category / retention edits). A key gets its description cell when any of the project's
languages has a description for it; in a language without one, the page shows the word
as missing, and the Translations page lists it (§9.20).

---

### 9.11 Privacy helper (/admin/privacy)

The privacy helper is the data-**sharing** half of the compliance story: what the
site sends *out* — to the APIs in the registry and to sign-in providers — and every
server outside the site that it names, what its pages load from or link to. It sits
beside the storage registry under the **Compliance** menu group and mirrors its
shape: a per-project registry (`data/privacy.json`) reconciled against a live scan,
the generated page and the settings it is written from.

The page's sections, from the top:

| Section | What it holds | What it sends |
|---|---|---|
| *Privacy page* | the page: its route, **Generate** or **Update**, **Delete**, and its out-of-date alert | `generatePrivacyPolicy`, `deletePrivacyPolicy` |
| The coverage summary | how much of what the scan found is declared (*Coverage*, below) | nothing |
| *Who runs this site* | who operates the site, and how to reach them | `setPrivacyOperator` |
| *What our servers keep* | what the privacy page says of the servers' logs | `setPrivacyLogs` |
| *Data collected* | what the site collects, a card each | `setCollectedDatum`, `deleteCollectedDatum` |
| *Endpoints sending data* | each field the API registry's endpoints send, and the datum it counts as | `setPrivacyMapping` |
| *Detected sign-in* | the OAuth and magic-link sign-in found on the site | nothing |
| *What this site keeps in your browser* | whether the generated page includes this section and whether it links to a Cookies page | `setPrivacyCookieSection` |
| *Outside servers* | every server outside the site that the site names, and how each is declared | `setPrivacyHost` |
| *Supervisory authority* | the authority a visitor can complain to | `setPrivacyAuthority` |

*Who runs this site* and *What our servers keep* are forms, each with one **Save**,
whose refusal stays in the form's error line in the server's words; the authority's
picker saves as it is chosen. A save draws the page again from a fresh status and
returns keyboard focus to **Save**. What another form holds unsaved stays in it
until its own **Save**. A text that
differs by language (the legal notice link's words, your own logs text, a third
party's name, a datum's label and purpose) is a word of the site, edited one
language at a time: on a project of two or more languages the project's languages
sit in a picker beside the field, which moves the page's language with it. A page
that already shows such a word shows an edit of it live; any other setting reaches
the page when it is generated again, and the *Privacy page* section says when the
page no longer matches.

**What it scans.** The *Endpoints sending data* section reads the
API registry (`data/api-endpoints.json`) and
enumerates every outbound field — an **atom** = a `(endpoint, field)` pair drawn
from each endpoint's declared `parameters` + `requestSchema` (response schemas are
ignored — those are the storage registry's concern). The scan never guesses:
a body-bearing endpoint (POST/PUT/PATCH) that declares no fields at all is flagged
**unverifiable** rather than assumed empty.

**Data collected.** The author declares "data collected" entries — a **label** +
**purpose** — stored as translation keys (`privacy.collected.<id>.label` and
`.purpose`), each language keeping its own, so editing is live and each language's
privacy page shows its own. On a project of two or more languages the page shows one
language at a time, as the storage registry does (§9.10): **Labels and purposes shown
in**, in the section's header, picks it, the panel's editing language (`editorLanguage`,
§6). The dialog (its × at the top right) has one picker beside the **Label** for both
words, the purpose's label naming the language shown; what was typed in a language is
kept while another shows, until **Save**, which writes each language edited
(`setCollectedDatum` with its `lang`, a label required in each) and leaves every other
language's words as they are. Commands: `setCollectedDatum` / `deleteCollectedDatum`. A
datum's card has its pencil, which opens the dialog, and its bin, which asks first, naming
the datum, and says that every field mapped to it becomes unset; a refusal stays in the
question. A save that would clash with the shape of a translation file is refused with
the server's words and changes nothing in that language (a language the same save wrote before it
stays written), as on the storage registry (§9.10). Every control of the page
that sends a command is drawn only for a role that runs it; for another role a field's
mapping shows without opening a menu.

**Mapping.** Each scanned atom is mapped to a collected datum by clicking it and
picking from a menu — or creating a new datum from that field in one step;
`setPrivacyMapping` records `(endpoint, field) → datum`, or unsets it. The menu of a
mapped field offers **Unset**, which asks first: the field no longer counts as that
datum on the privacy page, and the API is not changed.

**Outside servers.** The section lists every server outside the site that the site
names, once each, under its name (in lower case, a port kept), with their count in its
header. An address is outside when it is a full one (`https://`, `http://` or `//`)
whose server is not the site's own; an address starting with one `/`, or a relative
one, never is ([ARCHITECTURE.md §4.2](ARCHITECTURE.md), *Where an address leads*).
The servers come from four places, in this order:

| Where the server comes from | What its row says of it |
|---|---|
| an API's base address in the API registry (§9.1) | *APIs:* and each API on it |
| what the site's pages (with the menu, the footer and the consent layer), its stylesheet and its head load from it or link to (`listSiteSources`), what the two policy pages' own blocks write left out | how many of each kind and when a visitor's browser asks for them: *1 picture, 3 links (as the page loads and on a click)*. The kinds: pictures, videos or sounds, embedded frames, scripts, stylesheets, fonts, links; the moments: *as the page loads*, *when played*, *on a click*, *when the page is shared* |
| the legal notice's address under *Who runs this site* | *the legal notice's link (Who runs this site)* |
| a declared server nothing on the site names | *Nothing on the site names it any more.* |

A server both an API and the pages use shows both lines; a site naming none shows
*The site names no outside server.* Each row shows the server's name, a pill, and a
control:

| Pill | The server is | Control |
|---|---|---|
| *undeclared* | not declared yet | **Declare** |
| *your server*, or *your server, logs kept 6 months* | one you operate; the second keeps its logs for a retention of its own | its pencil |
| *this site* | the site itself, reached under this name: an address on it is the site's own | its pencil |
| *third party*, or *third party:* and the name you gave | someone else's | its pencil |

**Declare** and the pencil open **Declare an outside server** (its × at the top
right): the server's name, then **A server you operate** (with **Logs kept for**, a
duration as *What our servers keep* takes one: *Empty: as long as the site's logs
(What our servers keep).*), **A third party** (with a **Third-party name**, per
language, and a **Privacy-policy URL**) or **This site itself, under another of its
addresses** (*An address on this server then counts as the site's own: nothing leaves
the site.*); a server that has a declaration also offers **Not declared**, which
takes it back. **Save** sends `setPrivacyHost` with the server's name as `host`, its
`kind` (`self`, `third-party`, `site`, or `none`), for a server you operate its
`retention`, and for a third party `privacyUrl` and its `name`, one request per
language typed with its `lang` (while no language holds a name yet, the first is sent
without `lang` and written in every language); a refusal stays in the dialog. QuickSite cannot tell who runs a server, so the declaration is the
author's. **One declaration covers every address on the server**: an API's base
address, a picture a page loads from it, a link to it. **Two names are two
servers**: `x.com` and `api.x.com` are declared each on its own, as they may be run
apart. A datum's recipient is *derived* from the atom → endpoint → server chain,
never stored on the mapping.

**Coverage.** A summary at the top of the page reports *fields mapped*,
*unverifiable endpoints* and *outside servers not declared*, and reads *Everything
found is declared* only when every field is mapped, no endpoint is unverifiable and every
outside server is declared, *Not everything declared* otherwise. It measures what the
scan found against what is declared, and nothing more: what QuickSite cannot see is
the warning's (*The Privacy page*, below). The *Detected sign-in* section shows OAuth and
magic-link sign-in, auto-detected and surfaced as known data-collection sources
(each collects a fixed field set) plus their third-party links, the OAuth providers
named and linked from the installation's provider list as on the Cookies page
(§9.10).

**Who runs this site.** *The privacy page's section “Who runs this site”, and the
contact its section “Your rights” gives. With no name, the page has no such
section.* The form: **Name**; **The site is run by**, *a natural person*, *a legal
person (a company, an association)* or *not said on the page*; **Contact e-mail
address**; **Legal notice's address**, *An http(s) address, or an address of this
site (/legal). The page links to it.*; and **The legal notice link's words**, per
language. Until the author gives some, the link reads its default words: the
website of the name declared for the notice's server under *Outside servers*, else
of the server itself (*example.com's website*), or *this site* for an address of
this site. A language emptied reads the default words at once, written in its own
language; every language emptied gives the author's words up, and the default reads
from the next generation, the page keeping the author's words until then. **Save**
sends `setPrivacyOperator` with the four fields, an emptied one clearing its value,
then the link's words of each language edited, one request each with its `lang`,
or, when every language is left empty, one request without `lang`. A legal notice on another server puts
that server under *Outside servers*, to be declared like any other.

**What our servers keep.** *The privacy page's section on your servers' logs.
Nothing is written until you choose.* Under *The page says* nothing is ticked until
the author chooses, and **Save** waits for a choice (*Nothing chosen: the page has
no such section.*):

- **Classic**, with **Logs kept for**, a whole number from 1 to 9999 and a unit
  (days, weeks, months, years), as a retention is on the Storage page (§9.10).
  Beside it, *What Classic writes* (on a project of two or more languages, *What
  Classic writes in* and the language shown): the sentences in full as the page
  would write them in that language (`getPrivacyStatus`' `logsPreview`), and *With the retention
  saved.* or *With an example retention until you save yours.* They state that the
  site's servers are yours and keep technical access logs, the visitor's IP address
  included, for that long; that this covers the other servers of yours the pages
  load from, a server whose retention differs in a sentence of its own; that the
  logs are kept only to keep the site secure and working, the site's legitimate
  interest; and that they are shared with no one. Under them: *Classic says the
  servers are yours and that you share the logs with no one. If a hosting company
  runs your server, write your own text and name it.* Each sentence is a word of
  the site, which the author may reword.
- **My own text**, per language; on a project of two or more languages, the
  languages with no text yet are named (*No text yet in* and the languages). A
  language emptied keeps its text.
- **No section: take it off the page**, offered once one of the two is saved.

**Save** sends `setPrivacyLogs`: `classic` with its `retention`, `custom` with the
`text` and `lang` of each language typed in, or `none`.

**Supervisory authority.** *The authority a visitor can complain to, named in the
section “Your rights”.* The **Authority** picker starts on *— None*, as no authority
is a default, and offers each authority of the list by its country and its name
(*Belgium — the Data Protection Authority*), in the panel's language when the project
has it, else in the language shown; one whose address comes from the European Data
Protection Board's list alone says so beside it, *(address from the EDPB's list, not
confirmed on the authority's own site)*. Choosing one sends `setPrivacyAuthority` at
once (*— None* sends `none`): *Choosing one writes nothing into the page until you
generate it again.* The authority chosen shows its *Official name*, its *Address* (a
link, in a new tab), the line *Address from the EDPB's list, not confirmed on the
authority's own site.* when that is so, and its note in a box: Germany's says it is
the federal authority, and that a private website names the authority of its
*Land*, which the author adds to the list. An id the list no longer holds shows as
that id, *(no longer in the list)*. The list ships as
`<secure>/management/config/supervisory-authorities.json.example`, one authority per
country of the European Economic Area, and an operator's
`supervisory-authorities.json` beside it adds an entry or replaces one by id; no
command writes either file.

**The Privacy page.** The section writes the page (`generatePrivacyPolicy`), the
twin of the Storage page's *Cookies page* section (§9.10). Until a page exists, a
**Page route** field (*e.g. privacy*; a route recorded whose page is gone is
prefilled, and said: *The previous route "/privacy" no longer exists — generate to
recreate it.*) and **Generate**; once it exists, *Generated at /privacy*, its route
locked, **Update** and a red **Delete** (`deletePrivacyPolicy`). The route is
recorded in `privacy.json`. **Delete** asks first, *Delete the privacy page at
/privacy?*, the question naming its case from the status (`getPrivacyStatus`'
`pageOwnParts`): on a page that holds parts of the author's beside the blocks, *This
removes the privacy page's blocks from /privacy. The rest of the page and its route
stay.*; on any other, *This removes the route and its page.* A refusal stays in the
question, in the server's words. The result line and the toast say which happened:
*The privacy page's blocks are removed from /privacy; the rest of the page and its
route stay.*, *The privacy page and its route /privacy are deleted.*, or, for a
recorded route already gone, *The recorded route /privacy is forgotten: its page was
already gone.* Then:

- **Rebuild the whole page**, a box, unticked.
- **The warning**, the same yellow box as the Cookies page's, for a role that may
  generate the page: *This page is written from your settings. It is not legal advice, and QuickSite cannot see everything
  your site does (a script you wrote, an embedded service, your server's own logs).
  Read it and check that it covers your site.*
- **The undeclared servers line**, while an outside server found on the site is not
  declared: *2 outside servers found on your site are not declared:
  cdn.example.com and maps.example.net. The page will not mention them.* After a
  generation it names the servers that generation left out (its `undeclaredHosts`),
  else those the status finds.
- **The stale line**, *This page no longer matches your settings.*, while the blocks
  a generation would write now differ from those the last one wrote
  (`getPrivacyStatus`' `stale`): a datum added or deleted, a field mapped, a server
  declared, a setting saved, the browser-storage box ticked, a sign-in provider wired.
- **The older-page line**, after a generation on a page an earlier generation wrote
  whole: *This page was written whole by an earlier generation, whose headings this
  one does not recognise. Tick “Rebuild the whole page” and update once: the page
  becomes the generator's.*
- **Under Update**, the hint: *Update writes each block of the page again where it
  stands, its class kept: what you add between the blocks stays, what you add inside
  a block is rewritten. Labels and purposes show live, with no update.*

In *What this site keeps in your browser*, **Leave out the section “What this site keeps in your browser”**, a box sent as it
  is ticked or unticked (`setPrivacyCookieSection`, `omit` or `auto`), and under it
  what the page does: *The page leaves out its section “What this site keeps in
  your browser” (set by you).*, *Cookies page at /cookies: the section “What this site keeps in your
  browser” links to it whenever the page has that section.*, or *No Cookies page
  yet: the privacy page's section on what the site keeps in your browser links to
  none. You can generate one on the Storage page.*

A generation changes the page as the Cookies page's does (§9.10): on a route that
does not exist or an empty page, the whole page; on a page that exists, only its
blocks, each written again where it stands with its own class kept, one with nothing
left to say removed, a missing one added beside its neighbours, every node of the
author's kept. A route that exists asks once, the command's 409 `route.exists` then
sent again with `overwrite`: when it holds none of the page's blocks, *Add the
privacy page's blocks to /privacy?*, *This page exists and holds none of them yet.
Everything already on it stays.*, **Add the blocks**; with **Rebuild the whole page**
ticked, *Rebuild the whole page at /privacy?*, *The generator writes its own page in
its place: everything you added to it is removed.*, a red **Rebuild**. A page that
already holds its blocks is written again with no question, and so is a new route.

The section then says what was done, in a result line and a toast: *The privacy page
is written at /privacy.*, *The privacy page's blocks are written at /privacy; the rest
of the page is kept.* or *The privacy page at /privacy is rebuilt whole.*, then *Its
words were written in* and the languages; a language its words could not be written
in is said on a warning line of its own, *Its words could not be written in* and the
languages, and the toast is then a warning.

The page's blocks, in order, each only when it has something to say: the title and
the intro; *Who runs this site* (a name is set); *What our servers keep* (*Classic*
with a retention, or your own text); *Data we collect*, each datum's label and
purpose; *Data sharing*, each third party a mapped field is sent to — an API whose
server is declared a third party's under *Outside servers* — with the data it
receives and a link to its privacy policy when one is declared; *Third-party
sign-in*, the wired OAuth providers, named and linked as on the Cookies page
(§9.10); *What this site keeps in your browser*, unless left out: whether the site
sets a cookie and how many, the other entries, counted from the storage registry and
from what QuickSite itself keeps, and a link to the Cookies page when it exists;
*Content from other sites*, the servers declared a third party's that a visitor's
browser asks for something as a page opens or when play is pressed; *Links to other
sites*, those the pages only link to, in the order they were declared, the chosen
authority last; *Your rights* (a contact is set or an authority chosen). A server is
named by the name declared for it in the page's language, else by itself, and an
outside server nobody declared is not mentioned. The page's own words reach every
language as the Cookies page's do (§9.10); the labels and purposes of collected data
are the author's, each language's own, and show live.

**Import prefill.** A native API import (`/admin/apis` → Import) may carry optional
`privacy` blocks that populate the registry in one pass: an API-level
`{ host, name, url, collects: [{label, purpose}] }` and per-endpoint
`{ fields: { <field>: <label> } }`. Labels resolve to collected-data entries
(deduped across APIs); an endpoint field referencing a label the API didn't declare
is flagged in the import preview and skipped. A datum that comes with several purposes
is flagged too, with the one that is kept, the last, and those that are not. A part the server refuses does not stop the
import: once it is done, a warning names each refusal in the server's words. Native format
only — an import in another format (OpenAPI 3) classifies and maps afterward in the UI.

### 9.12 Memberships (/admin/memberships) & Project members (/admin/members)

Two pages cover the consent-model membership surface (see COMMAND_API.md — *Project
members* and *Your own memberships*), reached from the **Members** nav group. The group
toggle carries a count badge: pending invitations + undismissed notices awaiting
**me**, plus queue entries awaiting **my** adjudication, in every project where I may read
who waits (as shipped, where I am admin or owner). The server draws it with the page, from the
one answer it asks (`listMyMemberships`, §1): a page load sends no request for it. When
a page dispatches `quicksite:memberships-changed`, `core/members-badge.js` asks that command once and
writes it again. The dashboard shows the same numbers as a
six-stat **Memberships** card with links to both pages.

**Where the user interface keeps no members** ([ARCHITECTURE.md](ARCHITECTURE.md) §3, *Who belongs to
a project*), the panel draws neither the group, nor a count, nor the dashboard's card, and offers no
member command. Each of the two pages, opened at its address, holds one sentence: *This installation
does not manage who belongs to a project.*

**My Memberships** (`/admin/memberships`) is the caller's own surface and works for
every authenticated account — a freshly-registered, 0-membership user lands here to
accept their first invitation. It runs commands of no project, open to any
signed-in account (zero 403 noise): `listProjects`, `listMyInvitations`, `listMyProposals`, and one for
each action below; the account door keeps the project it opens and the stars (§8.0). Every project is named "Name #id"; a project you
have only asked to join shows its id alone, its name not being yours to see. A list that could not be read
says why, where its rows would be.
Sections: **My projects** (`listProjects` — your starred projects first, then
the others by name, each row starting with its ☆ / ★ toggle where stars are kept (§8.0); role chip and
OWNED badge on a project you own, as `listMyMemberships` says them, *editing* chip on the current edit
target, per-row pencil (*Edit this project*, absent on the row already edited) = the
selected-project write + reload, **Builds** on a project whose builds you may read (it
switches to that project first, then opens the Builds page), *Leave* (`leaveProject`), asked first —
hidden on owned rows; with no project, a line says so, with **Create your own
project**, the Dashboard's dialog, for someone who may create one), **Invitation
inbox** (accept, `acceptInvitation`, or decline after a question, `declineInvitation`; inviter + note + who proposed you shown; above the
rows, what accepting means, in the words of the *Invite* form (§9.12); accepting opens the project: the selected-project write + reload, the message
naming it carried across, and should that write fail you are a member and the page
stays; accepting an invitation that no longer holds says so, and takes it off the list), **My join
requests** (withdraw, `withdrawRequest`: a request's bin, asked first), **My proposals** (`listMyProposals` — pending validation
vs. awaiting the person's answer; withdraw while pending, by its bin, asked first), **Notices**
(refused / removed / deleted with the recorded reason → dismiss, `dismissNotice`, which also
unblocks re-requesting; **Proposal refused**, in red, when somebody you proposed was refused — who,
and the reason, one row for each person; and **Join request accepted**, in green, when a request
of yours was approved, *with the role* it gave you — dismissing it takes the notice
away and leaves you a member; and **Role changed**, in blue, when someone else changed your role in a
project — the project, *from* the role you were last told of *to* the new one, and
*Changed by* the account that made the latest change, by the name the roster shows;
a second change before you dismiss it keeps the first role, a change back to it takes
the notice away, and the one who makes a change is never told of it. If the new role is owner, the notice
also warns you while your projects exceed your storage limit. The page asks for the
Dashboard's figures each time it draws the notice. A project can
hold several of these at once, one row each, each dismissed on its own; the menu's dot
and the dashboard count each row), and a **Request to join** form (`requestToJoin`: project id, with or
without the `#` it is shown with, + mandatory note). Leaving, declining and withdrawing run from their question in the panel's
confirm (§5.1), which stays open while the command runs, a refusal staying in it. Every refusal is said in the
panel's words for its code (§7). An accepted
request's notice is listed only while you are a member; a later
removal or deletion replaces it with its own notice, and leaving the project takes
it away with the membership. The role notice and that of a refused proposal follow the same rule. An invitation
takes away a notice that you were refused or removed. Dismissing a notice changes nothing
of where you stand in the project.

**Project members** (`/admin/members`) manages the **edited** project — a banner
re-states the project ("Name #id") + the caller's role, and the page follows the header
picker. Under the banner, a notice lists each other project whose queue you may read where a join request
waits for you, named and ordered as in the header's list: its number, its name and **Switch to this project**, which reopens this page on
it, as the Members count covers every one of them and the page only the edited one. It is
absent when none waits. The page opens for whoever may run `listMembers` or `getProjectRoster` in the
edited project (§1, *The page gate*): as shipped, every member. The menu's entry and the dashboard's
link are drawn for the same people. The
server draws each of its sections for somebody who may run its command:

| Section | Command | As shipped, for | What it holds |
|---|---|---|---|
| **Roster** | `getProjectRoster` | every member | The members, rank-ordered, with a "you" marker and each `user_id`; on a row, a pencil that changes the role (`changeMemberRole`) and a bin that removes the member (`removeMember`), with an optional reason shown to them |
| **Pending queue** | `listMembers` | an admin and the owner | Invitation / join request / proposal chips with notes and attribution; on a row, a bin that withdraws an invitation (`cancelInvitation`), or approve (`approveJoinRequest`) / deny with mandatory reason (`denyJoinRequest`) for a request — approve of a proposal reports the conversion to an invitation; the question that denies one says who reads the reason: whoever asked, or, for a proposal, the member who made it and never the person proposed. On a proposal of your own, **Withdraw** (`withdrawRequest`) stands in place of deny |
| **Invite** | `inviteMember` | an admin and the owner | The form: name the person (*Naming somebody*, below) → role, whose picker offers the roles the caller may give → optional note. It is drawn while there is a role to give |
| **Propose** | `proposeMember` | everyone but the owner | The form: name the person the same way → suggested role + mandatory vouch. It is drawn while there is a role the caller may propose somebody for and not give directly |
| **Who can ask to join** | `setJoinPolicy` | an admin and the owner | The open/closed toggle: flipping it to open first shows the knockable-by-id privacy advisory, and the warning stays visible while the policy is open. The section says it opens no site: only members ever view a project's site |
| **Transfer ownership** | `transferOwnership` | the owner | Member picker + departing-owner role + checkbox + a final question; the page reloads after transfer since the caller's role changed |

Who is there, who waits, the roles the caller may choose among and what they may do to each person are
the user interface's answer. The server asks for it once, before the page's first byte
(`AdminRouter::members()`), by one command: `listMembers` for somebody who may run it, since it says
who waits too, `getProjectRoster` for anybody else. The page draws its sections from that answer and
hands it to its script, which draws the lists and asks the same command again only after a change. An
answer that is a refusal is said where the lists would be.

A row's button is drawn for somebody who may run its command, where the row's `may` names it, and the
transfer's list holds the members whose `may` names `transferOwnership`. The pickers offer the answer's
`roles` alone: those the caller may give (with the shipped implementation, those below their own),
those they may propose somebody for (at most their own) and those a former owner may keep. No part of
the page compares a role's name or a rank. They say what is offered; each command checks the rule
itself.

Letting somebody in is said for what it is in the **Invite** form and in the question that approves a
request or a proposal, by the one sentence that is true of the installation, which the server chooses
(`adminTrustWord()`):

- **on one address:** *This installation has one address, so share a project only with people you trust
  as yourself: whoever can change its pages could act in your name when you open them.*
- **where the previews have hosts of their own** ([ARCHITECTURE.md](ARCHITECTURE.md) §7): *Share a project
  only with people you trust: whoever can change its pages decides what they show you, and could write
  one that asks for your password.*

Changing a role, removing a member, approving (with the role to grant), denying (with its
reason), withdrawing an invitation and transferring ownership each run from a question in the
panel's confirm (§5.1), which stays open while the command runs: a refusal stays in it, in the
panel's words for its code (§7), with what was chosen or typed in it, and a reason left empty is asked for
there. Opening the join policy is asked the same way, and set once the answer is yes.

**Naming somebody** goes the same way on the **Invite** and the **Propose** form, by what the user
interface offers at the account door ([COMMAND_API.md](COMMAND_API.md), *Authentication*):

- **It offers the search** (`findPeople`; with the shipped implementation, while its `find_people`
  setting is on). You type the person's whole public name, in any case, and press **Search**: a
  single account of that name is selected at once, several are listed, each with its account id, for
  you to choose, and *No account with this exact public name* says there is none. A search that is refused
  says why in the same place, and is never shown as one that found nobody: a name that cannot be one,
  or too many searches (30 in an hour, as shipped), with the wait.
- **It does not.** A field takes the person's **account id** in place of the search: each person reads
  theirs on their own account's page (§9.13) and gives it to you. An id that is misshapen, or that no
  account has, is said when you send the form.

**People you have worked with** sits above that field on both forms, and is the same list on each: everyone the caller has already
invited or proposed, in one searchable dropdown (each person by name, with their
`user_id` under it; the search matches either). Choosing someone selects them
exactly as a search match does, or fills the account id, and the bin beside it (*Forget this contact*) drops the
person chosen, after a question: they leave the list, and their account and their
memberships are not touched. The block is hidden
entirely until there is somebody on it, so a new account never sees an empty
panel above the field; a list that could not be read says why in its place. Inviting or proposing
somebody who is not on the list is what puts them on it.

The list is the caller's own, kept for them by the user interface and read and
written at the account door (`listContacts`, `addContact`, `removeContact`). Where it does not
offer the three, there is no list and no *Forget*, and nothing asks for one. The shipped
implementation's list is deliberately **not** a directory and cannot be used as one: it
holds only the `user_id`, the display name as it read when it was recorded and
the date it was added, for 200 people at most,
and it is replayed exactly as stored rather than resolved against the
installation's accounts, so it can only ever show the caller something they
already had themselves. A name that changes afterwards refreshes the next time
they invite or propose that person, from the list as from a search; the `user_id` shown beside it
is what the invitation actually uses, so an out-of-date name never misdirects one.
A person who deletes their account leaves every list as the account goes. An id no account has, still on a list (one
written by hand, or on a list that could not be written then), is forgotten when an invitation or a proposal to it answers that no account has it,
and the toast says so.

Both pages render all dynamic rows via `QSDom` helpers (createElement +
textContent); static structure and all labels live in the PHP templates
(en/fr translated), with JS-facing strings injected per page (§7).

### 9.13 My account (/admin/account)

The signed-in account's own self-service surface, reached from the account menu,
which your name in the header opens. Every operation it drives is one of the account
door's ([COMMAND_API.md](COMMAND_API.md), *Authentication*), sent by
`QuickSiteAPI.accountDoor()` with the page's token: none is a command, each acts on the
caller alone, so the page is open to **every authenticated user** — including one who
belongs to no project — and carries no role gate. **A part is drawn only while the user
interface offers its operation** (`qs_user_offered()`): with the shipped implementation,
the password change and the deletion each follow a setting (`change_password`,
`delete_account`). When the user interface keeps a person's account elsewhere
(`account_elsewhere`), the menu's entry leads to that address and this page is not
shown.

**Identity** is read-only and rendered server-side: display name, account id (what somebody who
invites you asks you for where people are not searched by name, §9.12), and
the caller's role on the project they are editing. The username is deliberately
absent — from the page, its script config and every placeholder. It is the private
half of the sign-in, and this page opens for whoever holds the session: a browser
left signed in or a stolen cookie would otherwise learn half a credential. (Hiding it
is not what keeps such a holder from locking the owner out: failed password changes
and deletions on this page count against the owner's sign-in limit, username or not.)
After the sign-in page that shows a newly assigned username until a sign-in in that
browser — for 24 hours at most (§9.14) — nothing in the panel displays it.

**Change password** (`changePassword`) asks for the current password and the new one
twice; the two are compared, and a new password equal to the current one is refused,
before anything is sent. The page does not know the password's bounds: the door's
refusal says each (*at least 12 characters*, *at most 72 bytes*). Succeeding keeps
this session, under a new id, and ends every **other** session of the account — that
is the containment story for "someone has my old password". A wrong current password
is said in the page's own words (*your current password is not correct*), with the wait
it started when it started one; an attempt during the wait says how long is left. Each
refusal is put into words by `QuickSiteAPI.doorSays()`.

**Sessions** lists where the account is signed in (`listSessions`), read-only: this
session marked first, then each other one with its browser, its system, when it signed
in and when it was last used. Nothing else of a session reaches the page — no address,
no id, no token. *Sign out everywhere* (`signOutEverywhere`), behind a confirm, ends
every session of the account including the current one, then goes to the sign-in
page. There is no button to end one other session: *Sign out everywhere* is how the
others end.

**Delete my account** (`deleteAccount`) is irreversible and gated twice — the current
password, plus typing your username (a string only the account's owner has in mind,
and one that cannot be clicked through). The page does not hold the username, so the
door checks it together with the password: a wrong one of either is refused the same
way, on the sign-in limit, so the page never reveals which half was wrong — the wait a
refusal starts included. The account's own snippets, kept outside every project, go
with it.

**When you own projects**, nothing is deleted at first (`409 account.sole_owner`): the
question closes, and the page lists them under the form, by name and id.

- *Settle these projects first*: other people are in them. Each has *Open its members*,
  which selects that project and opens its Members page, where you remove them or make
  one of them the owner (§9.12). It is not a decision for a checkbox: there is none. A
  project your role does not let you delete is there too, says so, and has no button.
- *Nobody else is in these projects*, with how many people wait to join each, and one box,
  never ticked by the page: *Delete these projects with my account*. It cannot be used
  while the first list is there. Tick it and press *Delete my account* again: the last
  question names the projects once more, and they go with the account.

What the page sends is the list it showed you. If a project was made or somebody came in
since, nothing is deleted, the lists are drawn again and the box is empty
(`409 account.projects_changed`). A project with a file in use is named, and nothing is
deleted (`409 account.project_busy`). Should something fail once projects have gone, the
page names them and says that your account was not deleted; and it names a project that
could not be put back in its place. A user interface that answers
`owned_projects` alone gets one list, with nothing to tick.

An account with no password here (its sessions made by a
platform that embeds QuickSite) is told so by the door's refusal.

The two questions, signing out everywhere and the deletion's final one, are the
panel's confirm (§5.1): each stays open while its request runs, and a refusal stays
in it (a wrong password or username, the wait, a project in use), but for the ones that
list your projects, which close it. The sessions' table and the projects' lists are built with
`QSDom` helpers; the static shell and every label live in
`templates/pages/account.php` (en/fr).

**The account menu's two sign-outs** are operations of the door too, each drawn only
while it is offered (*Sign out* asks first while an agent is connected, §9.24): *Sign out* (`signOut`) and *Sign out everywhere*
(`signOutEverywhere`). `admin.js` (`initAccountSignOut()`) sends them as a POST with
the page's token — never a link, which any foreign page could follow. The page goes to
the sign-in page when the door signed the person out, or already recognizes nobody;
any other answer keeps the page and says the refusal. Where each project has a host of
its own, either also ends the person's previews, in every browser, as a password change
does ([ARCHITECTURE.md](ARCHITECTURE.md) §7). Both stay offered while signing
in is not: a session opened before lives until one of its limits ends it, and ending
it is always allowed.

---

### 9.14 Sign-in, registration and first run (/admin/login, /admin/register, /admin/setup)

The three pages shown to nobody signed in. Each draws its form in PHP and sends it by
its own script (`pages/login.js`, `register.js`, `setup.js`) to the account door,
showing the answer in place, in the panel's words for its code
(`QuickSiteAPI.doorSays()`); nothing reloads, and no page posts a form. A refusal that
asks to wait says how long, in the largest unit that fits, rounded up (*try again in
2 minutes*). Attempts are limited per username and per address (ARCHITECTURE.md §3,
*Sign-in attempts are counted twice*).

**Sign-in** (`/admin/login`, `signIn`): the username and the password. A success goes
to the Dashboard, or to the preview somebody was on their way to (below); a refusal keeps
the username and empties the password. The page
offers signing in only while the user interface does: with the shipped
implementation, while its `sign_in` setting is on. Off, the browser is sent to the
address the user interface names (`sign_in_elsewhere`), or, with none, the page says
that signing in is not offered here. A *create one* link shows while registering is
offered. Under the card, *No account?* says what is true of this page: creating an account is not offered
here (or, while it is, to use that link), and a lost password cannot be reset here. The page states no session length: how long one lasts is the user
interface's (with the shipped implementation, a day without a request and thirty days
in all, ARCHITECTURE.md §3).

**On the way to a preview** (`/admin/open`). Where each project has a host of its own
([ARCHITECTURE.md](ARCHITECTURE.md) §7, *Previews on hosts of their own*), a page of a project
opened in a tab that carries no pass leads to this address of the panel, for every name alike,
with a digest that stands for the browser: what the panel gives for it serves in that one alone.
Somebody signed in whose project it is goes back to the page at once, with nothing to see.
Nobody signed in gets the sign-in page there, and a sign-in asks the same address again; where
the user interface names an address to sign in elsewhere, the browser goes there, and the
person follows the link again once signed in. Somebody signed in whose project it is not gets
*This site is not available*, the same `404` as for a name no project has. A browser that keeps
no cookie of the project's host would come back without end: after two tries, a page of the
panel says so, names the address whose cookies to allow, and offers to try again. Where the
server closed `<secure>/tmp/` to QuickSite, which writes there what the browser takes to the
project's host, the page names that folder and what repairs it. On an installation of one
address, no page has this name.

**Registration** (`/admin/register`, `register`): a public name and the password, typed
twice — the two are compared before anything is sent. The page exists **only** while
the user interface offers registering (the shipped implementation's `register`
setting, off as shipped); otherwise the address goes to the sign-in page. The server
assigns the username, and the form says so before it is submitted.

**First run** (`/admin/setup`). QuickSite ships no account, so while the user
interface says the first account waits (`first_run`) every admin URL renders this
page, and once an account exists the page sends the browser to the sign-in. As it
opens, the page asks the door for the **setup key** (`setupKey`): the shipped
implementation writes it, 64 hexadecimal characters, to a file of the secure folder
and answers its place counted from that folder — `<secure>/data/user-examples/setup-key.txt`
— which the page shows without the folder's real name. Reading that file is the
authorisation, which is why creating the first account needs neither a command line
nor a shipped default password. The form then asks for the key, a display name and
the password, twice; there is no username field. A wrong key costs an attempt and
starts the same waits as a wrong password. If the key's file cannot be written, the
page says so. The account belongs to no project: its first one is made with the
Dashboard's **New Project** (§9.23).

**The assigned username.** Registering and the first run answer the username assigned
to the account (`data.login`), once. The page keeps it in this browser
(`QuickSiteAPI.assignedLogin`, the storage key `assignedLogin`, §6) and goes to the
sign-in page, which shows it — in one box with a warning that it is private, must be
saved now, and is shown for 24 hours at most — and fills the username field with it.
The first sign-in in that browser drops it, and so does any read once it is 24 hours
old. Neither registering nor the first run signs anyone in.

**The routes page** (`/admin/`, or `/admin/index.php`, on nginx, to nobody signed in).
nginx reads no `.htaccess` file: its routes are written by the operator's setup script,
and until the server block holds them every address of the panel but its entry is
nginx's own 404. So on nginx the entry answers a page, before any redirect, that asks
each of QuickSite's namespaces from the browser: `/management/`, `/admin/`,
`/admin/api/` and `/p/` (the generator's own list,
`qs_nginx_namespaces()`), each at `<namespace>qs_routes_check`, and `/p/` a second
time under a stylesheet's name, since a project's files take another way than its
pages wherever a server block answers such files itself. An address answers when its
response is `204` with `X-QuickSite-Routes: 1`, which `init.php` sends only from the
entry point the address belongs to ([ARCHITECTURE.md §6.1](ARCHITECTURE.md)): a request
that a missing route sent to nginx's own 404, or to another entry point, does not.

- **Every address answers:** the browser goes on to the first-run page while no
  account exists, to the sign-in page otherwise. Somebody signed in never sees the
  page: the entry redirects them to the Dashboard.
- **One does not:** the page lists the five addresses, each marked *answers* or
  *does not answer*, gives the command the operator runs on the server (`sudo
  ./setup.sh nginx`), says what that command does and prints, and shows the request
  body size the PHP serving the page needs nginx to accept: the figure that command
  asks for, which the server block takes too, in the `client_max_body_size` line the
  command prints. Two cases get a line of their own: only `/p/` missing (the routes
  are in place and the `@quicksite_project` block is not), and only a project's files
  missing (a second server block answers them itself). *Check again* asks anew.

The page writes nothing, names no path of the server, and needs no script but its
own; without scripts it offers the way on, and says what a 404 there means. On any
other server than nginx the entry redirects at once.

A sign-in (or a refused one), a sign-out, a registration and the first account's
creation are written to the security trail by the implementation that answers them
([COMMAND_API.md](COMMAND_API.md), *The security trail*).

---

### 9.15 Media library (/admin/media)

A grid of every media file in the project, filtered by category or by a name search, with drag-and-drop upload and paste-a-URL upload above it. The dropzone states what may be uploaded and how large each category may be **before** a user finds out by hitting a limit; both come from the server on each page load, because the size ceilings are per-directory PHP settings a deployer can change without QuickSite knowing.

#### Two independent marks per file

An image card can carry two controls, in opposite corners, and they mean unrelated things. Keeping them apart matters: they look alike and one is multi-select while the other is not.

| Corner | Control | Meaning |
|---|---|---|
| Top right | ☆ / ⭐ star | Include this file in AI workflow prompts. **Multi-select**, capped at 15. Read by the site-building workflows so generated pages use real images instead of placeholders. |
| Top left | Favicon button | Make this file the site favicon. **Single-select** — exactly one file can hold it. |

Both appear on hover, and while the keyboard's focus is anywhere in the card (a video's play button too), and stay visible while set; at a tablet's width and under, where there is no hover, both are always in view. When the grid is drawn again (after a star or a favicon), the control that held the focus has it again.

#### The favicon control

It is a **button on each card**, pressed (`aria-pressed`) on the card of the site's favicon, because a site has exactly one. Pressing another card's moves the favicon there, clearing the previous one without the old card having to be found or unset — the choice is a single value in the project config, and the grid re-reads it. Pressing the one already pressed clears the setting, which is the page's one control back to the site default. Tab reaches each card's button, and no arrow key moves the favicon from card to card, which would write it at each step.

It is only rendered on formats a browser will actually render as an icon — `ico`, `png`, `svg`, `gif`, `jpg`, `jpeg`, `webp`, `avif`. The list comes from the server, so the control appears on exactly the formats `editFavicon` accepts rather than on a copy of that list kept in the page. A `.bmp` is a perfectly good image and has no favicon control at all: an absent control says "this format cannot be an icon", which is more honest than a disabled one nobody can explain. Other kinds of files never show it.

A press marks the card immediately and then reconciles against the server's answer, restoring the previous choice and reporting the reason if the command refuses, so a press never looks lost while the request is in flight.

`editFavicon` stores a **pointer** — it writes the file's path into the project config and copies nothing. Renaming the chosen file follows the pointer; deleting it clears the pointer. So the grid can never show a favicon that is no longer there, and choosing one does not leave duplicate or backup images cluttering the library.

A card's bin asks first, naming the file (*Delete logo.png?*, *This cannot be undone.*), and **Delete Selected** asks first too, counting the files (*Delete 2 files?*); the delete runs with the question open, and a refusal stays in it in the server's words. A batch delete can delete some files and not others: the answer lists both, and the page says so in a warning, *1 of 2 files deleted. Not deleted: logo.png*. A file that is gone leaves the grid as it reloads, and one that was not deleted stays.

If the server cannot delete a requested file and no file was deleted, the Media page shows the failure. A delete is a delete once the file is gone. If the media list (each file's description, alt text and star) cannot be saved after it, or the favicon setting still names a deleted image and cannot be cleared, `deleteMedia` answers `500 server.file_write_failed`: the page shows that answer's message as an error, then does what a delete does — the edit area of a deleted file closes, a selection is cleared, the grid reloads without the file. A rename or an edit whose media list (or, for the favicon image, whose favicon setting) cannot be saved changes nothing, and an upload the media list cannot record is not kept: each is an ordinary failure, its message shown.

A page links its icon only when the icon's file exists: the chosen file, or `assets/images/favicon.png` when none is chosen. The preview checks on every view, so an icon added while you work shows on the next one; a build decides once, for the files it copies, and a built page makes no check of its own.

#### A picture's alt text, per language

A picture's **Alt Text** is what the picture shows, read by screen readers and search engines, and a page reads it in its own language. The edit form (a card's pencil, *Edit the details of “logo.png”*) shows it for a picture alone; a font, a sound or a video has none. It is a language selector and a text: the selector lists the **project's** languages, never the panel's (the panel can be in French while the site runs English, Spanish and German), and starts on the project's default language; a one-language project has no selector. What is typed in one language is kept while another is shown, and **Save Changes** writes each language typed in, and only those.

Media keeps the text in the project's word files under a translation key, which the author never sees:

- **The first text** makes the key: `alt.` and a name from the picture's file name (lower case, letters and digits, `_` for anything else, accents dropped; a random name when that leaves fewer than three characters). A name a word file already holds — on a page or on none — is not used: a random suffix of ten characters is added until it is free. The text goes to the language written, then the picture's `alt` names the key (`setTranslationKeys`, then `editMedia`).
- **A picture whose `alt` already names a key** (shaped as the renderer reads a key, held by a word file or not yet) is edited in place: each language's word under that key, no key made.
- **A text written before the alt had languages** shows as the default language's text. The first save of an alt change makes it a key, holding that text in the default language and what was typed in the others. Nothing is converted until then; a save of the Description alone converts nothing.
- **The other languages are left without a text**, never given a copy: until a language is written, its pages show the missing marker in a placed picture's `alt`, and the card says which languages are missing.
- **A text emptied** removes that language's word (on a one-language project from `default.json` too, which its pages read); the key and the picture's `alt` stay, since pages may use the key. Emptying a text written before the alt had languages leaves the picture with no `alt`. A deleted picture leaves its key.

A write that is refused stops the save: what the save already wrote is taken back, newest first, the form keeps what was typed, and the line under **Save Changes** says which language was refused and why — a key that cannot be made (`alt` held as a single word in a language) is said there, not worked around. A take-back that is itself refused is said too, with the key the word files still hold.

The **badge** under a picture's card names the languages it has no alt text in, by their codes — *No alt text: FR, DE* — or, on a one-language project, *No alt text*; a picture described in every language has none. A text written before the alt had languages counts as described. The page reads the languages and the word files once when it loads and again each time the grid reloads (a save, an upload, a rename, a delete), not once per card. The grid's own `<img alt>`, the edit form's preview and the viewer show the text in the project's default language; with none, the grid's falls back to the file name and the other two stay empty.

What reads a picture's `alt`: a picture placed in the editor (the picker copies the key into the element, §8.1), the link-preview tags (`og:image:alt`, in the page's language: no tag where that language has no text, §9.19), and the site-building workflows, which read the starred pictures with `listMedia`.

The upload queue and the address import have no alt field: a picture's alt text is written per language once it is in Media. The queue's Description stays; it is for the AI workflows, written in whatever language the author picks, and never translated.

#### A picture shown large

Media accepts SVG files that begin with an XML comment, including files without an XML declaration. Uploads are sanitized before Media can display them. When something was removed from a drawing (a script, an event, another server's file), a sentence under the uploaded file says so, and asks to see that it still looks right. The editor's own picture picker says the same in a message that stays until it is closed, and a workflow's run in the row of the step that brought the drawing in.

A click on a picture's thumbnail — a raster or an SVG — shows it in the panel's dialog: the picture, its file name, and an × at the top right; Escape, the × or a click beside it closes it, and the focus goes back to the thumbnail. The thumbnail is a button, so Tab reaches it and Enter or Space opens it. The picture shows at its own size, or smaller to fit the window, sized by the stylesheet alone; an SVG, which has no size in pixels, shows 24rem wide, or the window's width when that is narrower. A video and a sound keep their play buttons, a font its specimen. In **Select** mode a click selects the card and nothing opens: the pencils, the bin, the star and the favicon button are not drawn, and only a video's or a sound's play button still acts. Outside it the pencil opens the details. The details are a part of the page, not a dialog, and the page stays usable around them. Opened from a card, their first field takes the focus; Escape inside them or their × closes them and gives the focus back to the pencil that opened them, or to the one drawn in its place.

#### Where the panel draws a project's files from

A project's pages are at `/p/<projectId>/`, on the project's own host where it has one. What the panel itself draws of a project's files (Media's cards, viewer and details; the visual editor's pickers, its snippet preview and the starred pictures of a workflow with their **Download**; the Social previews' cards) comes from an address of the panel's own:

`/admin/files/<projectId>/<path in the project's public/>.file`

It answers on the panel's host, by the panel's session: a pass to a project's pages opens nothing here. It answers the people the project belongs to, whatever their role, by the same check as the project's pages, and only files a browser cannot run: pictures, fonts, sounds, videos and stylesheets, of the formats Media accepts as shipped. Anything else (a script, a JSON or a text file, a hidden name, a folder), any other method than `GET` and `HEAD`, and anybody else get one and the same `404`. A format an installation adds to its import settings enters a project and is not drawn here. Each answer carries a policy that keeps the file from running anything if it is opened by itself, and is for the panel's own pages alone ([ARCHITECTURE.md](ARCHITECTURE.md) §8).

The address ends in `.file` so that a web server which answers pictures and stylesheets itself, as many hosting panels set nginx up, hands it to QuickSite all the same. The ending may be left out, and a stylesheet's own relative addresses do without it: on such a server alone, the pictures and fonts that the project's stylesheet names are missing from the snippet preview.

#### What each role sees

Each control that sends a command is drawn only for a role that can run it: the upload card (`uploadMedia`); **Select**, the batch bar and a card's bin (`deleteMedia`); a card's rename pencil and star, and the edit form's Description and **Save Changes** (`editMedia`); the favicon button (`editFavicon`); the alt text (`setTranslationKeys`, `deleteTranslationKeys` and `editMedia`, all three). Every role that opens Media sees the grid, the badges, the viewer and the details: a viewer's pencil opens a picture's preview and its size, type and date, with nothing to change.

### 9.16 Builds (/admin/builds)

Where a project becomes a site you can put on a server: build it, download the archive, delete it when you are done.

**A project holds exactly one build.** Not "the newest few" — one. The page therefore shows a single build or none, never a list, and the whole design follows from that.

#### What the page shows

| State | What is on the page |
|---|---|
| No build | An explanation of what a build is, a **Build now** button, and the folder-name / URL-space options behind a closed disclosure. |
| A build | Its name, when it was made, its size, how many files and pages it carries, its languages, and the public / secure folder names and URL space it was built for. |
| A build that did not finish | The same, marked **incomplete**, with a note saying it carries no manifest and can only be deleted. |
| A build carrying real keys | A warning that names the kinds it holds (*the project's OAuth client secrets*, *the project's API keys*) and says to treat the archive as a credential, not just a website. To someone who may not set each kind it holds (as shipped, a developer), no **Download** and no **Delete** — here or in the dashboard's Manage Space — but a line naming what is not theirs to set, saying that only someone who may set it can download or delete this build, and to ask somebody who may to build again. |
| A build that does not say what it carries | Its manifest holds no `secrets_included`, so it counts as carrying every kind of key: the same warning and the same line, which say so. |
| A build whose sign-in is not ready | A warning naming the providers it carries without build keys (their sign-in fails on the deployed site until the server sets the keys or the project's build keys are entered and the project built again), the providers whose client secret it left out (their sign-in fails until the secret is written into its `<secure>/data/oauth-secrets.json` on the server, `QS_OAUTH_<PROVIDER>_CLIENT_SECRET` is set there, or the project is built again with the real secrets included), any provider a sign-in route names that the installation does not offer, and a route that takes its provider from the address when no provider has build keys — with a link to the OAuth providers page for a role that can open it. |
| A build whose pages cannot call some of their APIs | To whoever may read the project's APIs, a warning naming each API and what to do: correct an address that takes no key, then save the build key for it; save again a build key saved for another address; save a missing one, or write it on the server; for one left out, write it into its `<secure>/data/api-keys.json` on the server, set its variable there, or build again with the real secrets included. With a link to the APIs page when something is to be mended there. |
| A build just made that left something out | Until you leave the page, up to three lists: the files that are not in the build, each with its reason (a type a site does not publish, a hidden name, a path that leads out of the project, a drawing that cannot be cleaned); the drawings something was removed from; the page elements that could not be written as they stand, each by its page, its component when it is in one, and its address, with what was done. Nothing is shown when there is nothing to say. |
| A build you may download | Under the buttons, a line saying how it reaches a server: download it, and follow `README.txt` inside the archive. |

#### Choosing the folder names and the URL space

`build` takes three parameters that decide the shape of what it produces. They sit behind a closed **Folder names and URL space** disclosure beside the Build button — closed because the defaults suit most projects and the common path should stay one click, present because they are not right for everyone.

| Field | Default | When to change it |
|---|---|---|
| Public folder name | `public` | The deployed site's document root. Some hosts force the name — `htdocs`, `public_html` — and that is the server's decision, not yours. |
| Secure folder name | `secure` | The sibling folder holding the engine and the compiled pages. It has to sit outside the document root wherever it lands; renaming it is obscurity, not protection. |
| URL space | *(empty)* | Serve the site from a subdirectory: `shop` makes it answer at `/shop/`. Empty serves from the domain root. |

The resulting layout is **previewed as you type** rather than described, because the URL space is the one that gets misread: with a space set the document root is still `<public>/`, the site's own files live one level in at `<public>/<space>/`, and a bare `/` is not the site. A deployer who follows "point your document root at the public folder" and then tests `/` reaches a root that serves nothing.

The **public folder name is read-only until you unlock it**, behind an explicit *I want to change this*. It is the one of the three that is usually not the author's decision — the destination host picks it — but it has to stay reachable, because a host that forces `htdocs` leaves no alternative. The other two fields are editable straight away.

A rejected name comes back **into the form** with what was typed still in it and the disclosure opened, since the reason is almost certainly one of the three fields. Names are validated before the one-build-at-a-time refusal, so a bad name is answered as a bad name rather than sending you off to delete a build first.

#### Including the real secrets

Beside **Build now**, somebody who may set the project's OAuth keys or its API keys (as shipped, its owner and an admin) sees a box **Include the real secrets**, one for both kinds, in the warning style, unticked each time the page loads and again after a build. Its explanation says what leaving it unticked does; the two choices are:

- **Unticked** (the default): better not to share real secrets. The build writes a placeholder in the place of each: words that start with *REPLACE THIS VALUE* and say what goes there, which the deployed site reads as not set. Whoever deploys puts the real one in, on the server, in the build's file or in a variable, which the site reads first; the build's `README.txt` names both, secret by secret.
- **Ticked**: the real secrets go in, and the build is a credential (the warning above says so).

| | In the build's `<secure>/data/` | Or the server's variable | While it is not set |
|---|---|---|---|
| An OAuth client secret | `oauth-secrets.json`, beside its **client id**, which every build carries as it is: every sign-in shows it to the browser | `QS_OAUTH_<PROVIDER>_CLIENT_SECRET` | The sign-in answers that it is not configured |
| An API's key | `api-keys.json`, beside the one server it goes to | `QS_API_<API>_KEY`, which holds the address of that server, a space, then the key (below) | A page that calls the API answers the site's 500 page |

`<PROVIDER>` and `<API>` are the id upper-cased, every run of other characters folded to `_`. Two APIs whose ids give the same variable are read from the file alone, and the `README.txt` says so.

**An API's variable names its server.** It holds the address the key is for, a space, then the key, as one value: `https://api.example.com the-key`. The `README.txt` gives the line to copy, for Apache and for nginx, with the quotes a space needs. The key goes to that server and to no other. A value written otherwise is not used: nothing is sent, even when the build's file has a key, and the error log says the form. One set for another server than the build names is passed over when the build's file has a key of its own, and nothing is sent when it has none. So a site built again for another address, or two sites of one server, never send the key elsewhere. Set it for this site alone, as the `README.txt` says: a second site of that server, with an API of the same id at the same address, would send it too. The variable of an OAuth client secret holds the secret alone.

**A build carries what its site uses.** Of the providers, those its sign-in routes use; of the APIs, those its pages call with a key, each with its place in the file even when no key was ever saved for it; and the build keys alone, never the preview ones. A provider without a secret (a public client) carries none either way. An API's key goes to the server the build names beside it, wherever the key comes from, and never over plain `http` unless the deployed site runs in development: one saved for such an address, on a development installation, stays out of a build made in production.

The explanation names the build's own secure folder, as the folder-name field holds it. Nobody else sees the box, and the server refuses the parameter from them; it refuses it too from somebody who may set one kind while the project holds build keys of the other, and names that kind.

**A build that holds real keys downloads and deletes only for who may set each kind it holds.** A secret leaves the installation only through someone who could have entered it, and a download is as much a way out as the box: `downloadBuild` refuses such a build to everybody else who may build. `deleteBuild` refuses it too, because they could neither fetch the build nor make it again and this is the only copy; until somebody who may set those keys deletes it, they cannot build either. The page shows them the line above instead of the two buttons. A build that holds none downloads and deletes for every role that may build, and one that did not finish deletes for every role that may build.

**What a build holds is read in the build**, and not in its manifest alone. A build can be served where it was made, and a key written by hand into its files there counts as one that went in with the box: for the warning above, for the download, for the deletion, and for the answer to a second build. To find it wherever it was written, a file of keys counts as holding one unless it is empty or is, to the letter, what the build wrote with every key left out. A download is judged once more by the finished archive, before anything of it is sent.

#### The second build is refused, and the page says what to do

Building while a build exists does not overwrite it — the command answers 409 and nothing on disk changes. The page states that **before** you press anything: while a build is present it explains that a new one will be refused, and offers download and delete beside the explanation. If the refusal arrives anyway, the panel re-reads the build and shows the same two buttons rather than an error you cannot act on. A role that may use neither button, on a build carrying keys it may not set, is told who to ask instead, on the page and in the refusal.

The reason it works this way: the build on disk is the only copy. Overwriting one silently would destroy something nobody asked to lose.

#### Deleting offers a download first

The question says two things — that this is the only copy, and that deleting is how you make room for the next build — and, for a build that can be downloaded, puts **Download it first** inside it, above **Cancel** and the red **Delete**. Deleting is the normal step in a rebuild, so the moment you are about to lose the archive is exactly the moment to be offered it. The build is deleted with the question still open, and a refusal stays in it in the server's words.

#### The space panel, and the warning

Below the build, the page reports what the project occupies, how much of that is the build, and what is left of the account's storage quota. The figures come from the same measurement the dashboard uses (`GET /admin/api/space-usage`); the page measures nothing of its own. An installation whose user interface keeps no storage ([ARCHITECTURE.md](ARCHITECTURE.md) §3) has no such section.

A build is roughly the size of the project's content, so a project can grow past the point where its own build still fits. The page warns before that happens:

- **What must fit**: the projected build, taken as the project's current content size.
- **What is available**: the free quota **plus** the bytes the existing build already occupies — at one build per project you have to delete the old one before a new one is allowed, so its space is back by the time the new build is written.
- **When it warns**: once the projected build would take more than **half** of that.

Below the line the panel is silent. If you have no storage limit the page says so. A project one folder of which the server cannot read says *not measured* in place of its size, and nothing is warned of.

The quota is that of whoever the project is charged to, as shipped its **owner**. Any other member sees the build and its size but no quota figure — and is told that it is the owner's, rather than being shown a blank.

#### Who sees what

The page is open to every member of the project: viewing a build needs `getBuild`, which every role holds. Creating, downloading and deleting need the `build` category (developer and up); those buttons are simply **not rendered** without them — a viewer gets the same information and a line explaining that their role cannot act on it. Non-members do not reach the page at all.

#### Getting there

Three routes, each gated on the same read the page is, `getBuild`:

- **Build → Builds** in the menu.
- **Dashboard → Manage Space → Builds → Open builds page**, beside the same build the panel lists.
- **My memberships**, per project row — this one switches the edited project first, so it works from any project you belong to without visiting the picker.

### 9.17 Command console (/admin/command)

A form for every command in the Management API, generated from the same `help` metadata the API serves, plus a searchable index of them by category. It is the escape hatch into the raw API from inside the panel: everything the purpose-built pages do, and everything they do not. Command history is its own page (§9.18), not a tab here; `/admin/command?tab=history` redirects there.

In the Components category, `deleteComponent` deletes a named definition and reports references in pages, menu and footer. References from another component block the deletion. The visual editor's **Delete** beside the Edit list is the same command.

The `editStyles` form loads the current stylesheet and submits the whole file, including any palette edits or removal.

#### What a parameter's field shows

Each field is built from the parameter's `help` entry:

| From `help` | Where it shows |
|---|---|
| `example` | The field's placeholder, exactly as `help` writes it, JSON included. An example that offers alternatives — the word "or" standing alone in it, as in `landing or app/dashboard` — cannot be typed as it stands, so it is shown under the field as **Examples:** instead, and the field has no placeholder. |
| `description` | Under the field. |
| `default` | Under the field as **Default:** — what the command uses when the field is left empty. |
| `validation` | Under the field as **Validation:**. |
| `enum` | The values the command takes, and no other: the field is a list of exactly those, starting blank (an optional one left blank is not sent). `addStorageItem`'s and `editStorageItem`'s scope and category are such lists. |
| `secret` | The parameter carries a secret (COMMAND_API.md, *Secret parameters*): a text field is masked, with the eye to show it, and the console never sends it in an address. A command sent by `GET` whose secret field is filled is not sent, and the page says why. |

A parameter `help` types as `object`, `array` or a choice of the two (`object|array`) is a JSON box: what it holds is sent as JSON. A field starts empty, JSON boxes included, and a field left empty is not sent: an optional parameter the form was not given is absent from the request, so the command applies its own default.

The fields come in up to three groups, by what `help` says of each parameter: **Required Parameters**, which the form will not send without; **Required in Some Cases** — `help` marks the parameter `conditional`, and its description says when it is needed (`addNode`'s `tag` for an element, `textKey` for a translated text) — which the form never requires, since a request of the other kind must leave it out; and **Optional Parameters**.

`deleteStorageItem`'s and `editStorageItem`'s `id` is a searchable list of the project's storage items (`listStorageItems`); `deleteCollectedDatum`'s `id` one of its collected data (`getPrivacyStatus`); `setCollectedDatum`, which creates or edits, offers the existing ids with a way to type a new one. Each list comes from a read every role that may run the command holds, so it shows nothing its reader cannot read, and it is read again after the command succeeds. `setRouteResolver`'s form has one line under the route field linking to the Sitemap, where each route's resolver has an editor of its own (§9.7).

`createProject`'s `language` and `addLang`'s `code` are searchable lists of the installation's languages (`getLanguageList`; `createProject`'s with the installation's default language chosen, `addLang`'s without the project's own), each with its name in the panel's language as its line, which the search finds too.

`addNode`'s and `editNode`'s `tag` is a searchable list of every tag the commands accept, grouped and described as the visual editor's **HTML Tag** picker shows them; the tags that picker leaves out sit in its **Other** group. `editNode`'s starts blank, which keeps the node's tag.

Storage item and collected datum fields offer the registry when the role can read it. Otherwise they accept an id as text.

The `getCommandHistory` command field offers **All commands (leave empty)** as a selectable row.

`listSiteSources`' `struct` is a searchable list of the structures the command names — each page under *Pages*, the menu, the footer, the consent layer's two parts once generated, the stylesheet and the head under *Site-wide*, and each component's own file (`component-<name>`) under *Components (their own file)* — whose blank row, *All structures (leave empty)*, means every structure and stays in the list, and whose first entry, *Type another structure name…*, opens a text box for a name the list does not hold.

A parameter `help` names in braces (`{lang}`, `{name}`) travels in the command's address, and its field says *(URL segment)*. The console encodes each piece between two slashes before sending it, so `#`, `?`, `+` and `%` reach the command as typed and a slash stays a separator: a nested page name (`guides/getting-started`, `products/:slug`) reaches `getStructure` and `getPageEvents`, which take it in several segments. `getStyleRule`'s selector and media query are each one segment encoded twice, because the command decodes them once more: a media query holding a `/` (`(min-aspect-ratio: 16/9)`) stays whole. The visual editor's readers of a rule (Edit Styles, Copy From…, Animate) send the two the same way, through `QuickSiteAdmin.styleRuleSegments()`.

`getStyleRule`, `setStyleRule` and `deleteStyleRule` add a **CSS Selector Picker** above the fields, listing every rule of the stylesheet by scope. Choosing a rule fills the selector and the media query; in `setStyleRule` it also fills the styles with the rule's current declarations, one per line. The command merges what is sent into the rule: a property sent replaces that property, and the rule's other properties stay — a line deleted from the box is not a property removed, which is what `removeProperties` is for.

`deleteMedia` has a form of its own: a checkbox per file, and after a batch that deleted only some, the files it could not delete stay listed and a warning names them.

#### What the documentation beside the form shows

**View Documentation** is the command's `help` entry, read as a card: its notes; **every example the entry holds**, each in a block of its own, under whichever verb it names (`example_get`, `example_delete`, `example_batch`…); its **Success Response** and **Error Responses**. Each example alternative gives the expected HTTP status and either its response code or its media type. Alternate successes appear in the success response note.

#### A command that asks first

Before it runs, the console asks about a command whose name begins `delete`, `remove`, `clear`, `reset` or `purge`, and about one whose `help` entry says `'destructive' => true`: *Run “deleteAlias”?*, *This command may make changes that cannot be taken back.*, with **Cancel** (which takes the focus) and a red **Execute**.

The flag is for a command whose name does not say so, and the test is what is lost if it runs by mistake, not how alarming the name sounds:

| Flagged | What is lost |
|---|---|
| `cleanOrphanTranslations` | The translation files of languages the project no longer has. |
| `declineInvitation` | The invitation: only the project can send another. |
| `generateConsentLayer` | Any edit made to the banner and popup, which it writes again, and inside the Cookies page's blocks, which it writes again when the page holds them; and no command turns the layer off afterwards. |
| `leaveProject` | The caller's place in the project: they need a new invitation, or to be let in again. |
| `restoreBackup` | The project's current state, with no snapshot unless `create_backup` asks for one. |
| `setApiKey` | A stored key, when it puts another in its place or removes it. No answer gives it back. |
| `setOAuthCredentials` | A stored secret, when it clears a key set. A provider will not show it again. |
| `transferOwnership` | The caller's top role: only the new owner can give it back. |

A command run many times in a sitting stays unflagged (`editStructure`, `editStyles`, `setTranslationKeys`, `editApi`), and so does one that already asks in its own way (`generateCookiePolicy` and `generatePrivacyPolicy` refuse, without `overwrite`, a route that exists and holds none of their blocks, or a rebuild of one that exists). A flag belongs to a command, not to one way of calling it, so it cannot ask only when `setRouteResolver` clears a route or `editApi` replaces every endpoint.

The prompt is a second look, not a control. A role sees no difference and the dispatcher does not read the flag: a caller of `/management/` gets `destructive` in `help` and nothing else. The one other reader is a workflow run (§8.12), which warns of a flagged step as a delete.

#### An installation can decline to offer it

`secure/management/config/console.php` decides whether this page exists on a given installation:

| `console.php` | The console |
|---|---|
| absent | **offered** — the default, and what a fresh install has |
| `'allow_console' => true` | offered |
| `'allow_console' => false` | withheld |
| present but unreadable, broken, or holding any other value | withheld |

`setup.sh` / `setup.bat` offer it as menu item 8, and `console.php.example` documents it. Turning it on needs no file at all: the switch exists to say no.

⚠ **It is not a security control, and it is worth being blunt about that.** Every command the console runs goes through exactly the same permission check as a direct `POST` to `/management/`. The console grants nothing — a signed-in user can already call every command it lists, by hand, on an installation where this is off. **`/management/` is deliberately not gated by it**, because the commands are the product's interface and gating them would break every headless caller and the panel's own operation.

What turning it off removes is **discoverability and reach**: your users stop holding a generic runner pointed at the whole command surface, which narrows what a future authorization bug could be driven through. That is worth having on a shared or hosted installation, where people author sites through the visual editor, sitemap and media pages and have no need for the raw API. It is not a boundary, and it is not a substitute for getting roles right.

#### What is withheld, and what is not

Withheld: the command index, the per-command form, and the panel's **Commands** navigation entry. `/admin/command` still answers `200` and says the operator turned the console off — deliberately not a `404`, because the page does exist, the gate is not a secret, and a `404` on a routed page sends the next person to debug routing.

Not withheld: **command history**, which is a separate page at `/admin/history` with its own role gate (§9.18). History is a record of what ran, not a way to run anything, and commands run constantly from the panel's own pages whether or not this console exists — switching off the runner must not take the audit trail with it.

A field `help` marks `ui_type` `date` has a date picker above **Or enter manually:**. The picker opens empty, and what is picked fills that field at once; emptying the picker empties it. The field is what the form sends, so a date can also be typed there. `getCommandHistory`'s `command` is a searchable list of the index's commands: blank means all of them, and its first entry opens a text box, as a log can hold a command that has since been removed.

#### A command your role cannot run

The index leaves it out, and a search that leaves three commands or fewer the role can run shows it greyed with a lock, its bubble saying why. It is still a link: its page opens, its documentation renders, and where the fields and **Execute Command** would be, a notice says your role in this project does not allow the command: the page draws no form, and asks for none of the lists its fields would offer. This is the panel reading your permissions and no boundary: the command refuses the call itself.

#### An address that names no command

`/admin/command/<name>` with a name the engine does not route answers `404` and says **Command not found**, naming what was typed, with a link back to the index. There is no form and no `help` request behind it. With the console turned off, the page says that instead.

#### Changing it takes effect immediately

The setting is read fresh on every request, and the read drops the file from the opcode cache first. An operator turning the console **off** sees it gone on their next page load, with no restart — including on an installation tuned with `opcache.validate_timestamps=0`, where a compiled config would otherwise never be re-read at all.

### 9.18 Command history (/admin/history)

What ran on this project, who ran it, and what came back. Reached from **Build → History** in the nav (the advanced menu).

**For whoever is granted the `history` category**, which holds both commands: as shipped, an admin and the owner. The page is gated on `getCommandHistory` server-side — anyone else is redirected to the dashboard rather than shown an empty page. The nav entry needs that command and `editStructure`, and arrives hidden for anyone who lacks either (§1); the page gate is what makes the page unreachable.

**It is per project.** `getCommandHistory` reads the project named by the URL marker, so switching the edited project switches the trail. There is no installation-wide view, deliberately — see *Command history storage* in `COMMAND_API.md`.

#### The table

Each row is one command the project answered: when, which command, the HTTP method, **who ran it**, whether it succeeded (an HTTP status from 200 to 299), and how long it took. Successful commands are recorded, a download among them (the Dashboard's **Export**, the Builds page's **Download**: its response reads `operation.streamed`, as a file carries no response code, and its duration includes sending the file), and so is the one refusal that names a caller — a `403 auth.forbidden`, where somebody signed in asked for something they may not run on this project. The command name links into the console — unless the installation has the console switched off (§9.17), in which case it is plain text rather than a link to a page that would only say it is unavailable.

"Who" is the name the person has today, with the user id on hover: the log keeps the id alone, and the name is read with the history. For an account that is gone it says *A former member*. The detail view shows the two separately, since a name can change, or go with its account, and a user id cannot.

**When an agent called for that person** ([ARCHITECTURE.md](ARCHITECTURE.md) §3), its name stands under theirs, as it was at the call, whether or not the agent has ended since; the detail view gives its id too. A click on that name shows that agent's lines alone: **Agent** then stands among the filters with the name, and its ×, or **Reset**, brings everybody's back. The page opens so, on every day, from an agent's **History** on Agent access (§9.24), which names it in the address (`?agent=`). What an agent was refused has a line as well, whatever the reason, marked **Refused** where a person's says *Error*; its details say that nothing of what was sent is kept, in the place of the request body. While no line names an agent, nothing on the page speaks of one.

Refused lines have a bound of two hundred an hour, a person's and each agent's counted apart (*Command history storage* in `COMMAND_API.md`): the one that takes the last place says so in its row, and its details say why the next ones are missing.

Opening a row shows **Parameters**, then the request body, then the response — credential-shaped values, and a member command's note, already redacted server-side before they were ever written. Parameters come first because for much of the command surface they *are* the request: `getStructure/page/home` and `getRoutes?verbose=1` carry no body at all, and a record for one of those would otherwise show an empty body and nothing else. The section is omitted entirely for a command that took no parameters. The body of a very large request (a page or a language sent whole) is kept shortened: in the place of each long field stand its size, its first 500 characters and a note, and the short ones, the page's name or the language among them, are whole. Of a request of thousands of fields, those the command takes are kept first and a note says how many were left out: the entry says that the change was made, and is no copy of it (*Command history storage* in `COMMAND_API.md`). The details open in the panel's one modal (§5.1): their body takes the focus, so the keyboard scrolls it, and their ×, Escape or a click beside them closes them, the focus going back to the row's button.

**The page opens on the changes.** A project's history holds far more readings than changes, so the commands that only read are left out at first, and **Show the readings too** brings them back. Nothing less is recorded: what a person or an agent read is there as soon as the box is checked. A change is a command that counts against the write rate (*The write rate* in `COMMAND_API.md`), refused or not; `testApiEndpoint` and `getRepeatEntry`, which change nothing here and ask another server, are counted among them, and so is a command of an older version whose name is gone. Picking a command that reads in the **Command** filter checks the box by itself. The box is off again at each visit and after **Reset**. When nothing matches while it is off, the page says that the readings are hidden.

Filters narrow by date, by command, and by success or failure. The date defaults to today; clearing it widens to today and the seven days before.

**Command** is a list one searches (`QSSearchableSelect`, §9.9.2): *All commands*, then every command of the index in its groups. A part of a name typed there shows the commands that hold it. **One that is picked, by a click or by the arrows and Enter, is shown alone:** `build` without `getBuild` and `deleteBuild`. **A text that is typed and not picked finds every name that holds it:** the list's first row says so (*Names with “edit”*), Enter takes it, and so does going on to the next filter or to **Search...**; Escape leaves the filter as it was. A command picked, or a text taken with Enter, is asked for at once; the other filters wait for **Search...**. A name the index no longer has, which an old line may still hold, is found by typing it. A longer range is asked of the command itself, which reads 366 days of history at a time at most (*Command history storage* in `COMMAND_API.md`).

The history comes in pages of fifty lines. Under the table stand **First**, **Previous**, the page shown and how many there are, **Next**, **Last**, and **Go to page**, a field that goes to the number written, by itself a moment after the last key, since a phone's number keyboard may have no Enter, and at once with Enter or when the field is left: the last page for a number past it, the first for one below it, and nothing for what is no whole number. What leads nowhere is disabled. The filters stay from page to page; a change of filter begins at the first; **Reset** puts back both. With one page alone, none of it is drawn.

#### Export

**Export this page as CSV** downloads exactly what is on screen: the lines of the page shown, with its filters, and no other page. The file matches the question you were asking, and a history of several pages is exported one page at a time. Columns: timestamp, command, method, user, user id, HTTP status, response code, duration, parameters, request body and response, the last three as JSON. The user is empty for an account that is gone, its id standing in its own column. When a line on screen has one, a column more at the end for the agent, for its id, and for the refused line that is the last of its hour.

The file is written to RFC 4180: every cell is quoted, internal quotes are doubled, and records end CRLF, so a request body containing commas, quotes or newlines still parses as one row. It carries a UTF-8 byte-order mark so spreadsheets open non-ASCII content correctly.

A cell whose value would otherwise begin with `=`, `+`, `-`, `@`, tab or carriage return is prefixed with an apostrophe. Spreadsheets execute such a cell as a formula, and quoting does not prevent it — the CSV parser removes the quotes and the spreadsheet sees the bare value. A display name is chosen by the person who registered it, so this is a real path into a file an admin opens, not a theoretical one.

#### Clearing

**Clear History**, a red button, deletes stored history for the current project. It is irreversible, so its question (*Delete this project's command history?*) does not ask over an unknown quantity: choosing a date asks the command what it *would* delete and shows the answer — how many entries, in how many days, and how many kilobytes — and the red **Delete permanently** stays disabled until that preview has come back with something to delete. The history is deleted with the question still open, and a refusal stays in it in the server's words.

⚠ **A whole day at a time.** History is stored one file per day, and clearing removes whole days from **before** the chosen date. A day's date is the one in its **file name**, not the `timestamp` inside any record — so editing a record's timestamp does not move it into another day, and it cannot be cleared separately from the day it was written in.

Today is always kept: the command refuses a future date and deletes strictly before the one given, so there is no way to clear the day in progress. On a project whose only stored day is today, clearing therefore has nothing to remove — which is why, when nothing matches, the question **lists the days that are actually stored** and says how the date is applied, instead of only reporting that there was nothing to delete.

Clearing is available here whether or not the command console is switched on. That is the point of it being on this page: the same command is reachable through the console's generic runner, and an installation that has turned the console off would otherwise be able to read its history and never clear it.

### 9.19 Social previews (/admin/social-previews)

The card a link to the site gets when someone shares it on Facebook, X, LinkedIn, WhatsApp, Discord, Slack, Telegram or iMessage, drawn as a look-alike, and the values it is drawn from: the description, Open Graph and X tags every page carries in its head ([ARCHITECTURE.md](ARCHITECTURE.md) §6.4). The page reads the values, the cards and the platform table from one `getSocialPreview` (and, for a role that can write, Media's pictures for the picture lists) and writes through `setSocialPreview`; it reads again after each save.

#### The whole site, or a page

One searchable list at the top, **Site or page**, drives the page: **The whole site** first, then the project's pages, the home page first; beside it, on a multilingual site, the **Language**. The form below holds what is chosen, and the cards under it follow the choice and the language.

- **The whole site:** the values every page uses where it sets none of its own: a **picture** (a searchable list of Media's pictures, SVG left out: no platform shows one), the **card type** (large, small, or not set: large with a picture, small without), the site's **X account**, a **theme colour** (the panel's colour picker, written as `#rrggbb`), and the **territory** of the language shown: a searchable list of that language's territories as `getSocialPreview` answers them (the regions where Unicode CLDR has the language: French offers Belgium, Canada or Switzerland, never Argentina), each named by the browser in the panel's language with its code (*France (FR)*). Its first choice is none, which names the language's usual territory (*None chosen: France (FR), this language's usual one*): a page announces the territory chosen, else the usual one, to the platforms (`og:locale`). A language Unicode CLDR gives no territory (Esperanto) has an empty list, and its pages announce none. The cards are the home page's, as every page that sets no picture or card type of its own draws them; a line says so, and says when the home page sets its own.
- **A page:** its own **picture** and **card type**, each with the site's as its first choice (the page's wins when it sets one), its **title** in the language shown (read only: it is set in the visual editor, §8.2), and its **description** in that language. As the description is typed, a line names each platform that would cut it and where, judged by its words as the page's tags carry them: its formatting markers removed, as the visual editor's Description field judges it. The cards are the page's.

On a multilingual site a field that is the same in every language says so (*Same in every language.*): the picture, the card type, the X account and the theme colour. The territory, a page's title and its description are the language's own, their labels naming it (**Territory (FR)**). Changing the **Language** shows that language's own fields and keeps what was typed in the shared ones.

**Save** sends only the values changed; a field emptied is sent empty, which removes the value.

#### A picture no longer in Media

A picture deleted from Media stays named in the values, and the page's head then carries no picture. The page says so above the picture's list, which marks it *(no longer in Media)*; **Pick another** opens the list. A picture uploaded again under the same name brings the card's picture back.

#### The cards

A **Computer** / **Phone** switch sits above the cards, Computer first; the choice is kept in this browser (`socialPreviewDevice`, §6). One card per platform for the page and the language the list at the top names — X's large or small card, as the page's card type asks — each with the platform's name in words (no logo), the look-alike, the warnings `getSocialPreview` answers for it, a line naming what the platform does not publish, the date its figures were read, and its checker where it has one. Under the cards, a line says that Instagram draws no card for a link.

Every figure a card uses comes from `getSocialPreview`'s platform table (`platforms`); the page holds none:

- **The picture** is drawn large when it passes every rule the platform publishes for its large card (its minimum size, its file size, its widest shape, its formats). Where the platform publishes that a picture missing a rule is still shown small (`picture.thumbnail`: LinkedIn's under its minimum width, WhatsApp's small preview), it is drawn small beside the texts; otherwise the card has no picture. A picture is cropped to the shape the platform publishes, or drawn whole where it publishes none.
- **The texts** are cut where the platform cuts them (in characters, or in bytes for Discord), then held to the number of lines it shows on the device (`lines`); none on a device that shows none (X's description on a phone). A length or a line count the platform does not publish leaves the text whole.
- **The width** of a card is the look-alike's own, one per device (a computer's feed column, a phone's screen), never wider than the page.

The page says the cards are look-alikes: each platform draws its own card and can change it at any time, so the date under each card says when its figures were last read, and its checker shows the real card.

#### Who sees what

Every member of the project opens the page: it needs `getSocialPreview`, which every role holds. The form is drawn only for a role that can run `setSocialPreview` (editor and up); a viewer chooses the whole site or a page as anyone does, and sees the same values as text and a line saying that their role can read them, not change them. The page is in the Advanced menu, in the **Site** group after Sitemap and Translations (the group's word opens Sitemap); opened in simple mode, it says it lives in the Advanced menu (§5.1).

### 9.20 Translations (/admin/translations)

A site's words in every language, side by side, and the site's languages. In the **Site** group beside Sitemap and Social
previews, in the simple menu and the advanced one. Every member rank reaches it (the page asks `getTranslations`); every control
that writes is drawn only for a role that can run its command (`translation.write`), so a viewer reads the words and the
languages and has nothing to press.

**The one list of a site's words.** The page reads and writes through `QSSiteWords` (`js/core/site-words.js`, §5.1), as the
editor's Translations tool, the text-key picker (the Add and Edit forms, every Complex wizard, the Interactions tool, a
component's Variables panel), the enums panel, Text mode, the simple Add, the Sitemap's titles, the table wizard's paste and
Media's alt texts do. It reads when it opens, again when the list announces a change (a write on the page, in the editor of
another tab, a workflow, the console) and when its tab comes back into view; a word being edited is not redrawn over. A read
that fails says so above the table and keeps what was read last.

**Languages.** One card per language: its name and code, **Default** on the default language, **Edited** on the language the
site's words are edited in (`editorLanguage`, §6), how many words it holds, how many keys the site needs and it lacks
(**Unset**), and on another language than the default how many of its words are still the default language's. A one-language
site shows its one language, its words read from `default.json`, the file its pages read.

| Control | What it does |
|---|---|
| **Add a language** | A searchable list of the installation's languages the site does not have, each with its name in the panel's language as its line, which the search finds too, and **Add**. Asked first: its words start as a copy of the default language's (`addLang`). On a one-language site the question says the site becomes multilingual, each page then having an address per language (`/about` becomes `/en/about` and `/fr/about`, and `/about` still shows the default language), and that the site's words are kept as its pages show them: `addLang` carries `default.json`'s words into the default language's file before it copies that file. |
| **Make default** | `setDefaultLang`, asked first: an address with no language in it shows the site in that language, and a language added later starts as a copy of its words. On every language but the default. On a one-language site it sits beside **Add** instead: the language picked becomes the site's one language, in place of the one it had, its words and its addresses as they were. |
| The bin (*Delete French*) | `deleteLang`, asked first: the question names the language and how many words go, and says nothing is kept (the file is deleted); its red button says **Delete**. On every language but the default, which `deleteLang` refuses. Removing the second language of two leaves the site one language: the question also says its addresses lose their language (`/en/about` becomes `/about`, and an old `/en/…` or `/fr/…` link stops working) and lists the site's own links that name a language, by where they are (`checkStructureMulti`), or says there are none; the remaining language's words are kept as its pages show them (`deleteLang` carries them into `default.json`). |

**The language switch after a change of the language count.** Once an add or a removal of a language is done, the page asks
whether the site's language switch (the `lang-switch` component) still lists the site's languages, by the **Update Language
Switch** workflow's own test: its first phase, resolved by the server (`workflow-generate-steps`), has no step when the switch
matches. Where the switch is placed somewhere (`findComponentUsages`) and no longer matches, a note under the language list offers
one button, and nothing happens until it is pressed. With two languages or more, **Update the language switch** sends that
phase's step (`editStructure`, the component rewritten from the language list), no question asked. With one language, **Remove
the language switch** asks first, naming every place the switch is placed (the menu, the footer, a page, a component), then
removes each placement (`deleteNode`); the component file stays, and so does anything placed beside the switch, such as a
*Language* label. A site with no switch placed gets no note. The buttons send content commands: **Update** is drawn only for a
role that can run `editStructure`, **Remove** only for one that can run `deleteNode`, each also needing `getStructure` and
`findComponentUsages`. The note goes once its button is pressed and done, or when the page is reloaded.

**Words.** A row per key, a column per language (on a one-language site the one column of `default.json`), each word as it is
stored (its markers and placeholders written out), a gap where a language has none: **Unset** where the site needs a word there,
**—** where it does not. A key nothing on the site names is marked **Unused**. A word that is still the default language's says
so under it. The table scrolls in its wrapper when it is wider than the page.

| Filter | Shows |
|---|---|
| Search | The keys whose name or any word holds the text typed. |
| **Where** | The whole site, or the keys one source names: a page (by its route), the layout (menu, footer), a component, or the site's own texts (Consent layer, Media pictures, API sentences, Link previews, Storage descriptions, Privacy texts). |
| **Used** / **Unset** / **Unused** | Each a state a key has in at least one language, with its count; a row shows when one of its states is ticked. The states are those of the editor's Translations tool (§8.9). |
| **Same as the default language** | On a multilingual site: only the keys whose word in a language is still the default language's, as a language added starts. Such a word is a word, never counted unset. |

**Editing.** The pencil beside a word opens it in place: **Save** (or Ctrl+Enter) writes it in that language
(`setTranslationKeys`), **Cancel** (or Escape) leaves it. **Add a key** takes a key, a language (on a multilingual site, starting
on the edited language, and a change there is remembered) and its word, and creates it through the panel's one Create: the word
in that language alone, the others showing a gap until it is translated; a word is required; a key a language already holds a
text at is shown instead, never written over; a refusal shows the server's words and changes nothing. The bin on a row deletes
the key, asked first in a dialog that shows its word in each language: on a multilingual site in one language or in every one
(`deleteTranslationKeys`); on a one-language site from `default.json` and its language's file.

### 9.21 AI connections (/admin/ai-connections)

The AI connections the Workflows tool calls (§8.12): **cloud** ones, with a key of your own (BYOK), and **local** ones, an AI
that runs on your machine. They live in this browser and nowhere else: the page is a UI over `QSConnectionsStore`
(`pages/ai/lib/connections-store.js`, §5.4), and a call goes from the browser to the provider directly, through `QSAiCall`
(`ai-call.js`). A key never reaches the server, and the page sends no command.

| Part | What it does |
|---|---|
| **Connections** | One row per connection: its name, *Cloud* or *Local*, its models, streaming on or off, and its status (*Never tested*, *OK* with how long ago, *Failed*). Its dot tests it in place, its star makes it the default, its pencil edits it and its bin deletes it, asked first. **Add connection** opens the dialog. |
| **Defaults & automation** | **Keep my connections after closing the browser**: on, the connections, cloud and local, are kept in `localStorage`; off, in `sessionStorage`, cleared when the tab closes (`aiPersist`, `aiConnectionsV3`, §6). The box moves them at once; unticked while there are some, it says under it how many closing the tab will lose. **Run without stopping** (`aiAutoExecute`, §6), the same switch as Settings' and the Workflows tool's (§8.12). |
| **The dialog** | The panel's one modal (§5.1): it opens with the focus on its step's first control (the first kind, or the name of a connection edited), each step drawn in place of another gives the focus to its own first control, and its ×, Escape or a click beside it closes it, the focus going back to what opened it, else to **Add connection** (a save draws the list before it closes, so the focus goes back to the connection's card). First the kind: a cloud provider, a local one (Ollama or LM Studio, with their origin-scoped CORS instructions, `local-presets.js`), or a custom OpenAI-compatible endpoint. Then its name, its base URL (local and custom), its API key (optional for a local one; for Anthropic, a hint says which choice of its console gives a key), streaming, and its **output limit**: the most the AI may write in one answer, a whole number from 256 to 1000000 tokens, 16384 until one is set; for Anthropic its hint adds that current Claude models write at most 128,000 tokens, their thinking included. For Anthropic, once its model list is read, **Effort**, right under the output limit: the level the Workflows tool's calls send, `Provider's default` (none sent) first, then the levels the default model takes as the list says them, each by its word (the API's own name); hidden for a model that takes none or that the list does not describe (typed by hand, from the built-in list). Its hint says that the provider's default sends no level, that a higher level thinks longer and its thinking counts within the output limit, so an answer is cut sooner, and that no level raises the limit. A default model that does not take the saved level shows `Provider's default`, and the saved level stays for the models that take it. The Workflows tool's **Effort** menu edits the same value (§8.12). The key or the address is tested as it is typed: the test reads the provider's own model list, and sends no message, so it costs nothing. A test that works lists the models, each to enable, and the default one to pick, and keeps the effort levels each takes (Anthropic); a connection's dot reads them again. When the list cannot be read for another reason than the key (the provider fails or cannot be reached), the test says so and offers the built-in list to choose from; a refused key offers none. **Model typed by hand**, shown whatever the test found, takes a model the list does not hold yet: filled, it is the connection's default model and joins its enabled models, so the Workflows tool offers it. |

Every signed-in account reaches it: its entry is **AI** in the Settings group, in the simple menu too, and needs no command.
`/admin/ai-settings` answers with a redirect to it. Its words are the `aiConnections` section (§7), the AI library's messages
(`aiConnections.call`) among them.

### 9.22 OAuth providers (/admin/oauth-providers)

The sign-in providers the installation offers, which its operator lists in `<secure>/management/config/oauth-providers.json`,
and this project's keys for each: one set for the preview, one for a build. What a visitor's sign-in does with them is §9.5's
Tier 4; this page holds the keys.

| Part | What it shows |
|---|---|
| A provider's card | Its pills: whether each set of keys is set (*not known* while the project's file of keys cannot be read: a warning above the cards says why, and no set can be entered until it is mended), and whether the project's sign-in routes are ready, partly created or not there yet. **How to get the keys**: a link to the provider's console, the callback address to register for the preview keys, the path the deployed site's address ends with for the build keys, and the provider's own note. |
| **Preview keys** | The client ID and secret the sign-in uses while the site is tested in the preview. |
| **Build keys** | The set a build carries to the deployed site (§9.16, *Including the real secrets*); preview keys never leave the installation. Shown to the project's owner and admin only. |

Each set is entered in the panel's one form for a project's keys (`core/project-keys.js`, §5.1), which an API's card draws too (§9.1).

The page reads `listOAuthProviders`: an editor and the roles above it reach it, a viewer does not. Saving a set is
`setOAuthCredentials`, for the owner and an admin (another role reads the page and is told so): it sets or deletes one set in the
project's `data/oauth-secrets.json`, the deletion asked first. A secret is never answered back, the page learns only that one is
set, and a secret field left empty keeps the stored one. Its menu entry is **Authentication**, in the advanced menu; its address
opens it in either mode.

### 9.23 New Project (the Dashboard's dialog)

The template form asks where to build a site if its template reads installation help. The Preview dialog uses the panel's language for its sample-data note. Both are shared with **Start from a template** (§8.12).

**New Project** makes a project: left blank, or with the site of one of the templates in it ([WORKFLOW_SYSTEM.md](WORKFLOW_SYSTEM.md) *Site templates*).
It needs `createProject` and no project of one's own, so it works for an account that is a member of nothing.

**What opens it:** the Dashboard's button, and the address `/admin/dashboard?create=project` (the link *My memberships* shows somebody in no
project), which is cleaned once it has opened the dialog, so that a reload does not open it again. Both call one function,
`QSNewProject.open()`, as soon as the panel is set up, without waiting for what the page reads of your projects. For an account that has not picked
its menu yet, the mode chooser comes first and the dialog opens after the pick. Somebody who may not create a project has neither.

It is one dialog, in the panel's one modal, whose pages take each other's place, each with its own buttons in its foot.

**The first page:**

- **Project name** — free text, up to 60 characters. The server draws the project's id.
- **Main language** — a searchable list of the installation's languages (`getLanguageList`), each with its name in the panel's language, which the search
  finds too (*Dutch* finds Nederlands), the installation's default language preselected.
- **Choose a starting point** — **Leave it blank** first and chosen, then every template as a card with its picture, kind by kind, read from
  `listSiteTemplates`: four across on a computer, three on a tablet, two on a phone. The cards scroll in their own box, and the name of the one chosen stays
  over them. **Search templates** reads each word in the template’s name, description and kind, ignoring case and accents. A line says
  how many templates match, or that none does, to the eye and to a screen reader. **Leave it blank** and any selected template remain visible. Escape clears the search first, then closes the dialog
  on the next press. When the list does not come, *Leave it blank* still works and **Try again** asks for it again.
- **Preview**, under a card — the template's built preview in large, in place of the cards, with **Light** and **Dark** for one that has both, and
  **Back**. Looking at a preview chooses nothing. Somebody in no project also has a shortcut to the preview of QuickSite's own site.
- **Switch to this project after creation** and **Open the visual editor when created** — both ticked each time the dialog opens, and not
  remembered; the second shows only while the first is ticked.

With *Leave it blank*, **Create Project** makes the project at once: one `createProject`. With a template, **Next** opens its page. A main language the
template is not written in is said under the field, with those it has, and **Next** waits until you choose another: the page never changes it itself.

**The second page, for a template,** is all optional: **Another language**, among those the template and the installation share; **Include dark
mode**, when the template has one; and the facts this template asks for (**Name**, **Phone number**, **E-mail address**, **Address**, **Booking or ordering
link**), with the labels, the help and the checks of the visual editor's form. **Name** starts as the project's name and follows it until you
change it. What you leave empty may show the example's own words. **Back** keeps what you typed, for as long as the dialog is open.

**Create Project** then makes the project and, in the same dialog, its site: *Start from a template* (§8.12) run on the new project, with the same steps
and the same result as from the editor's Workflows. It asks no confirmation: the reset that run begins with is confirmed by **Create Project**
itself, for the project it has just made. Every request names that project, so the one the Dashboard is on does not change. The dialog says the
part under way, the step and how many there are, and what is being done. A wait for the write rate is said, with its time. **Stop**, or the ×, waits for the step under
way and ends there; Escape and a click beside the dialog do nothing then. The browser asks before the tab is closed.

**At the end:** with both boxes ticked, the visual editor opens on the new project's home page; with the first alone, the Dashboard on the new project; with
neither, the Dashboard stays on the project it was on, its list and its figures read again. When the panel could not switch to the new project, the dialog says so and
offers it again.

**When a run stops** (you stopped it, the write rate, a full storage, a step the server refused, a connection cut), the dialog says that the project exists, how many steps were
done and why it stopped. What is left is kept in this browser as the editor keeps a stopped run's steps (§6, `aiKeptSteps`), and there are three ways on:

- **Continue** takes it up where it stopped. A step whose answer was lost is sent again, and one the server then says is done already counts as done.
- **Delete it and start over** deletes the project this dialog has just made (`deleteProject`), after a question that names it, and brings the first page back
  as it was filled. When the project is in use, nothing of it is deleted and the question says so.
- **Keep the project as it is** closes the dialog; the × does the same. The visual editor's Workflows then shows the steps left, with **Run them** and **Discard**.

Closing the tab during a run, after the browser's question, keeps nothing: the project stays as far as it went, and *Start from a template* run on it starts over.

**When `createProject` gives no answer,** the dialog reads your projects before it offers to create again: a project of that name that the page did not
know, that you own (asked where the user interface keeps members) and whose history is empty (`getCommandHistory`) is the one it made, and it goes on with that one once you say so; with none, **Create it again**.

**Keyboard:** the focus goes to the name when it opens, to the first wrong field, and back to the button when it closes. The arrows move between the cards, Enter
presses the page's main button, and Escape goes one step back (from a preview, from the second page, from the question before a deletion) or closes the dialog.

| Part | File |
|---|---|
| The dialog | `public/admin/assets/js/pages/new-project.js` |
| Its static parts | `secure/admin/templates/partials/new-project.php` |
| The cards, the preview, the fields' checks | `public/admin/assets/js/core/template-picker.js` |
| The run | `public/admin/assets/js/core/workflow-runner.js` |
| Styles | `public/admin/assets/css/new-project.css`, over the cards' own in `css/preview-ai-tools.css` |

---

### 9.24 Agent access (/admin/agent-access)

Where a person lets a program of theirs, an AI assistant for instance, work on their sites in their name: an **agent**
([ARCHITECTURE.md](ARCHITECTURE.md) §3, *An agent that calls for a person*). It is about the person, as My account is, so the page asks no right of a
project. Its entry is in the Settings group, after AI connections, in the simple menu too, and is drawn only where the user
interface offers a person the list of their agents (`listAgentTokens`); elsewhere the page, opened at its address, says that this
installation offers no agent access. Everything on it is an operation of the account door
([COMMAND_API.md](COMMAND_API.md), *Connecting an agent*), sent by `QuickSiteAPI.accountDoor()`; none is a command.

AI connections (§9.21) is the other way round: there, the panel calls an AI with a key of yours; here, an AI calls the installation.

**To connect one:**

1. In *Connect an agent*, give it a name, tick its projects, and press **Connect an agent**. What else you may choose is folded under
   **More options**, whose line says what it holds while it is closed.
2. The dialog offers **Save a backup** for each project you ticked (below). Press **Copy the text for your assistant**, and paste it in a
   conversation with your assistant. It holds the installation's address and a **connection code**, which works once and for ten minutes, as shipped; no password, and nothing that stays.
3. Your assistant asks to connect, and tells you a **number**. The dialog shows the number of the request it received. **Confirm only if they
   are the same.** If your assistant gave you another, or says that it could not connect, refuse: somebody else may have read your
   text and come first. When a second request came with the same code before you answered, the dialog says so and asks you to refuse;
   **Confirm** stays beside it, for a person who gave their text twice themselves.
4. The dialog says that it is connected, once your assistant has come back for its token. The token goes from the installation to
   the program: it is never on this page.

Closing the dialog loses nothing but the text: a request that came waits in the list, with its number, and the header says so. The text
is shown once; **Reconnect** makes a new one.

**Which assistants can do it.** The page says it above the form: one that can send requests to your installation's address by itself. A program on
your computer or in a terminal can, such as Claude Code or Codex, once you let it use the network: some ask you each time, others have it off until you open it in their
settings. A chatbot open in a browser can read the text, and most can't act on it.

**The form** asks for the first two; the others are under **More options** and start from the safest choices that are still useful. A field in there that is refused
opens it.

| Field | What it decides |
|---|---|
| **Its name** | How you tell it from another. Everyone who works on a project it changes sees it: in the visual editor while it works (§8.2, *While an assistant works on the site*), and in the History for whoever may read it. |
| **In which projects** | The one you are editing, until you tick others. Past five projects, a search stands over them, by name or by id (a `#` before the id is allowed): the ones you ticked stay at the top, whatever you type. A row does not move as you tick it, and goes to its place at your next search. |
| **What it may do** | One of the roles below the owner's, *editor* to begin with. It never does more than you may do in a project yourself, which the form says beside a project where your own role is lower, and whatever its role it is refused your account, the members, the keys, the History and deleting a project. |
| **It ends when it has asked nothing for** | One of the times the installation offers: four hours to begin with. Whatever its use, it also ends some days after it connects, thirty as shipped. |
| **How many changes it may make** | A hundred to begin with, in all. A command that changes something counts, a read does not; with 0 it only reads. |
| **Only from the address it connects from** | Not ticked. For an assistant that runs on your own computer: a request from another address is refused, and the page says that one came. A link to a page that the assistant asked for ([COMMAND_API.md](COMMAND_API.md), *Looking at a page*) opens from any address, once and within its minute, since the browser that opens it may stand elsewhere than the assistant. |

**My defaults** keeps your own time and number, which the form starts from; they are kept with your account, not in the browser, and no agent
you have moves by them, nor a value you have changed in the form.

**A backup first.** Above the text, the dialog has a line for each project you ticked: **Save a backup** makes one, as the Dashboard's *Backup* does
(`backupProject`), and the line then says when. Where you may not save one, it says who can; one that fails says why, beside the same button. Nothing waits for it: you
can copy the text at once, and the code's ten minutes run meanwhile. An agent that only reads is offered none. You restore a backup from the Dashboard.

**The list** shows, in this order: each request that waits for you, the first that came first, with its number, **Confirm** and **Refuse**; an agent that has made its changes; those
connected; those whose code still waits for your assistant; those that have ended, with how, for thirty days (the last five, and a button for the
others). A connected one says where it works, when its last request came and from which address, said to be another than yours when it is,
when it ends, and how many of its changes it has made, with a field to change the number while it works. **Disconnect** ends it at once;
**Reconnect** makes a new text for the same agent, which keeps its name, its projects and its count, and ends the access it had: the page asks first
when it is connected. **History** opens the History of the project you are editing, or of another it works in, on what that agent did.
**Remove**, on one that has ended, takes it out of the list at once, and asks nothing first: you lose its row and its **Reconnect**, and no more. What it did stays in the
History, with its name. Your installation may not offer it: there is then no such button.

**Rows and buttons keep their places.** While the page is open a row stays where it is, whatever becomes of its agent: one you end stays there,
greyed; a request is shown in its agent's row, set in a frame; an agent connected from another window comes last. A row that has more to say
grows, and the page scrolls by as much, so that what is under your pointer stays there. A row goes when you remove its agent: the next one comes in its place, and the next of those behind the button
is drawn. While a request waits for you, nothing moves: the place stays empty until the page is opened again, so that no removal puts **Confirm** under your pointer. Opened again, the page puts them in order. On a row and in the dialog, what ends an agent (**Refuse**,
**Disconnect**) has one place, and **Confirm** has one of its own.

**What the page holds.** The connection code is in the page while the dialog shows the text, and is gone when a program has asked with it or the dialog
closes: it is in no storage of the browser. The list is asked again every few seconds only while the dialog waits, never in a hidden
tab; a few times more once your assistant is connected, and as the dialog closes on it; and once when the tab is shown again. A click on
**Confirm** carries the number that was on the screen, so a page out of date confirms nothing and shows the request as it is now. What the
page has just drawn again waits a second before its buttons can be pressed; **Refuse** never waits. **Confirm** waits until its number has been in sight for a second,
and the warning that stands over it once a second request has come: when the page opens, when either is drawn again, and when the page was hidden, in a tab behind or a window put away. Beside your assistant's window
the number stays in sight, and the click that brings the panel's window back confirms it. A click that it could not take yet confirms nothing, and a sentence beside it says so: compare the number, and press it again, or read the
warning first. On a small screen that click also brings in sight what is still to be read. The clicks of a double one count once: when a button has heard one, none hears the others. A quick series of clicks or taps on **Confirm** is heard once its
second is over, and only when it began on that **Confirm**, with what it showed then. When the server does not answer a click within five seconds, the page says so,
and the button can be pressed again. A request that became another one while the page
was open says so beside its number, until you have answered. What a program says it is, a name and an address are shown as text; anybody
can write anything there.

**When somebody comes with the code of an agent that is connected,** its row and the open dialog say so: your text may have been read by
somebody else, and if you are not sure that the one connected is yours, disconnect it and connect again. One who comes long after the code has
served is told of too, as what it is: they were given nothing.

**On every page, a mark in the header** says, in either menu, the first of these that is true: an assistant asks to connect; somebody else came with the code of an agent
that is connected, soon after it was; an agent has made its changes; an agent is connected, by its name, or how many are. It leads to Agent access. It is drawn with the page, from the one list the page asks before its first
byte, and drawn again when something changes on Agent access; a list that can't be read draws no mark, and the page all the same.

**Logout leaves an agent connected,** so it asks first while one is, or may still become so: **Disconnect and sign out**, or **Sign out, keep its access**. The × and Escape
leave you signed in, and so does a disconnection that fails, which is said. It can't ask when your session is over already, nor when the list
of your agents can't be read: you are then signed out, and told that an agent may still be connected. Nor does it ask on an installation
that lists your agents and gives you no way to disconnect one: you are signed out, and told the same. *Logout everywhere* asks nothing: it
ends them all.

**Before you let an assistant work on a site:**

- An assistant reads what others wrote there: a page, a file, the answer of an API. Any of them may hold a text meant to steer
  it. What it can then do is what its role and its projects let it do: so give it the lowest role and the fewest projects its work needs, and
  disconnect it as soon as that work is done.
- Save a backup before it changes a site, which the dialog offers, and read the History after.
- Where strangers write what your site shows (comments, an outside API), give it a role that only reads, or none. The role
  *admin* lets it set up and test the APIs, and what they answer is shown to it.
- Use an AI account of your own, under its provider's terms: each person connects theirs. What your assistant can do depends on
  its product, your plan and your country. QuickSite never asks for the login, the key or the session of your AI account.
- What you write to an assistant, and what the installation answers it, goes to its provider, who may keep it: read your provider's settings
  first, above all where a project holds other people's data. You remain responsible for what your assistant does.
- Where the installation has one address for the panel and every project's pages ([ARCHITECTURE.md](ARCHITECTURE.md) §7), whoever can change the pages of
  a project you open could act in your name in the panel, and connect an agent of theirs; an agent that may change pages counts among them, so give it a role that
  only reads, or give each project an address of its own: the page says so there. Over plain HTTP, on a name
  that is not the computer's own, the dialog says that what your assistant sends can be read on the way.

The static shell is `templates/pages/agent-access.php`, the rows and the dialog are built with `QSDom` helpers, and the text to give is
`<secure>/admin/texts/agent-short-text.txt`, the same on every installation and in English: the browser fills in your name, the address, the code, how
long it waits and this page's name.

---

## 10. Data attribute reference

QuickSite's runtime understands a small set of `data-*` attributes that
turn plain HTML elements into bindings (state-store readers, auth-state
toggles, storage value displays, cookie-consent controls, complex-element
markers, …). Every attribute on this page is **catalogued in
`secure/src/functions/qsDataAttributeCatalog.php`** — the single source
of truth read by `GET /management/p/<projectId>/listDataBindings` and by the in-editor
autocomplete + smart widgets, available on **both** the Add Element
wizard's Advanced custom-params section AND the Edit Params surface
(the action panel's **Edit Params**, between Add and Duplicate). The same picker —
autocomplete dropdown, per-attribute description box, smart widgets
(store/field cascader, enum select, the storage attributes' widget) — applies
whether you're authoring a new element OR editing an existing one's bindings; a
row Edit Params fills from the saved element shows its smart widget at once, and
its description box only once the attribute is picked again from the dropdown.

**The storage attributes' widget.** `data-storage-show`, `data-storage-value` and
`data-auth-source` get it whether their name is picked from the dropdown or typed in
full, on a line of its own under the name: `has` or `missing` for `data-storage-show`,
the scope, then the storage-key picker (§9.10) with its fixed `qsp_<projectId>_` chip.
It writes `<scope>:<key>`, or `has:<scope>:<key>` / `missing:<scope>:<key>`. Opening a
saved element and saving it changes nothing: a value is composed only when you pick a
key, or change the scope or the mode once there is a key.

This section is the task-oriented index for those attributes. For
per-feature deep-dives (semantics, edge cases, full examples), see the
existing feature sections — each table row links to its canonical
deep-dive.

### 10.1 Scannable reference

| Attribute | Category | Value shape | What it does | Deep dive |
|---|---|---|---|---|
| `data-state-value` | state | `storeId.field` | Element text = scalar field of a state store | §9.6 |
| `data-state-list` | state | `storeId.field` | Container becomes a list — first child is the per-item template | §9.6 |
| `data-state-empty` | state | text | Text shown when `data-state-list`'s array is empty | §9.6 |
| `data-state-show` | state | `storeId.field` | Toggles `hidden` on truthiness — gate Next/Prev on cursors, "Load more" on hasMore, etc. Falsy means `null` / `undefined` / `''` / `0` / `false` / `[]` | §9.6 |
| `data-state-show-empty` | state | `storeId.field` | The inverse of `data-state-show`: visible when the field is falsy. Pair the two on one field to carry a "no data" fallback beside the happy path; it is also what a route using the resolver's `onMiss: 'render-empty'` renders when the fetch fails | §9.7 |
| `data-state-pagenav` | state | `storeId` | Runtime-rendered numbered-page navigator. Companion attrs: `-page-field`, `-totalpages-field`, `-window`, `-prev-next` | §8.7 (paged-navigator) |
| `data-auth-show` | auth | `in` / `out`; also `connecting` / `failed` | Show only when logged in / out (by token presence; needs `data-auth-source` on element or ancestor); `connecting` and `failed` follow a magic-link or OAuth exchange and need no source | §9.5 |
| `data-auth-source` | auth | `localStorage:key` / `sessionStorage:key` | Where the token lives for `data-auth-show` resolution | §9.5 |
| `data-storage-show` | storage | `has:loc:key` / `missing:loc:key` | Generic show/hide on any storage key presence | §9.5 |
| `data-storage-value` | storage | `localStorage:key` / `sessionStorage:key` | Element text = the stored value | §9.5 |
| `data-consent-show` | consent | `granted:<cat>` / `denied:<cat>` | Show/hide on cookie-consent state for a category (e.g. `granted:analytics`) | §9.10 |
| `data-consent-action` | consent | `customize` / `accept-all` / `refuse-all` / `save` / `close` | A consent control: every action inside the banner and the popup; anywhere else only `customize`, which reopens the cookie preferences | §9.10 |
| `data-consent-toggle` | consent | `functional` / `analytics` / `marketing` | The checkbox of one cookie category in the popup, ticked from the visitor's choice when the preferences open; its row shows while the category has a declared key | §9.10 |
| `data-consent-asks` | consent | `true` / `false` | Shows the element only on a site that asks its visitors anything, or with `false` only on a site with nothing to ask, followed at each page load; left alone with the layer off and in the visual editor. The generated cookie policy puts it on its preferences button's paragraph and the consent record's row, both written whenever the consent layer is on, and when that row is the table's only row on the table, with a line valued `false` beside it | §9.10 |
| `data-bind` | template | field name | Per-item template field (inside `data-state-list` OR componentList) | §9.2 |
| `data-bind-attr` | template | attribute name | Variant of `data-bind` — sets the named attribute instead of textContent; never an event handler, `srcdoc`, an iframe's `src` or `sandbox`, a `data-consent-*` name, or a meta's `content` or `http-equiv`; a URL with a scheme outside the allowlist is written as `#`, and one starting with one `/` is composed as a written one is | §9.2 |
| `data-list-template` | template | `true` | Marks a hidden element as the per-item template for componentList | §9.2 |
| `data-error-for` | form | field `name` | Container for `QS.validate` error messages — set value to the input's `name` | §8.7 (field-row / form-scaffold) |
| `data-qs-complex` | complex | `table` | Marks a complex-element subtree root — enables Translate-from-CSV | §8.7 (Translate from CSV) |
| `data-qs-complex-id` | complex | identifier | Companion to `data-qs-complex` — identifies the structure for cross-language lookup | §8.7 |

The four companions of `data-state-pagenav` (`-page-field`, `-totalpages-field`, `-window`, `-prev-next`) are catalogue
entries of their own, listed in §10.3.

**Editor-only chrome** (auto-emitted by the renderer in editor mode;
users should NOT author these): `data-qs-textkey`, `data-qs-raw`,
`data-qs-textonly`, `data-qs-node`, `data-qs-struct`. The picker
hides these by default. Pass `GET /management/p/<projectId>/listDataBindings/all`
to see them.

### 10.2 How to author these — admin-panel click paths

Four common scenarios, end-to-end. Each is reachable from the visual
editor with no JSON editing.

#### Scenario A — Hide a Next button at the last page (`data-state-show`)

```
Admin Panel → Visual Editor → Select mode (cursor icon in the tools' row)
  → Click the "Next" button in the iframe to select it
  → Sidebar action panel → "Edit Params" → Advanced → "+ Add another"
  → KEY field: type "data-"
    Autocomplete dropdown opens, grouped by category. Pick data-state-show.
    Description appears in a box under the row:
      Toggle the standard hidden attribute on truthiness of a state-store
      field. Falsy (null / "" / 0 / false / []) hides; truthy shows.
      Handy for gating Next/Prev on cursors, Load-more on hasMore,
      counters on total>0.
  → VALUE: the value field gives way to two lists (the catalog declares
    valueShape: store-field-ref): pick the store "people", then the
    field "nextPage". A page with no state store shows a hint instead
  → Save → Button hides automatically when people.nextPage is null
```

#### Scenario B — Logout button visible only when logged in (`data-auth-show`)

```
Admin Panel → Visual Editor → Select mode
  → Click the element the button goes beside or inside → "Add Element"
  → Add Element → HTML Tag tab → tag = button (its text "Logout" is
    added afterwards, from the Text tab, inside the button)
  → Advanced → "+ Add another"
  → type "data-" → pick data-auth-show
    Description: "Show this element only when logged IN or OUT. Auth
    sugar over data-storage-show (presence of a token). Requires
    data-auth-source on this element or an ancestor."
  → VALUE field: select widget shows [in | out] (the catalog declares
    valueShape: enum). Pick "in".
  → The description box ends with "Often paired with: + data-auth-source"
  → Click "+ data-auth-source": a second row is added on the same
    element, with the storage widget; pick localStorage and the key authToken
  → Save. The button shows only while the project key authToken (the
    localStorage slot qsp_<projectId>_authToken) holds a value.
```

#### Scenario C — Hand-author a form field error span (`data-error-for`)

The Form Scaffold + Field Row complex elements do this for you. This
walkthrough is for users who hand-author forms or add custom error
spans to a generated form.

```
Admin Panel → Visual Editor → Select mode
  → Click a <span> placed after an <input name="email">, inside the same form
  → Sidebar action panel → "Edit Params" → Advanced → "+ Add another"
  → type "data-" → pick data-error-for
    Description: "Container for QS.validate error messages. Set the
    value to the input's name attribute."
  → VALUE field: text input, placeholder "email"
  → Type "email" → Save
```

#### Scenario D — Change an existing element's binding (`Edit Params`)

Same picker, applied to existing elements instead of authoring new ones.
The autocomplete and the smart widgets behave the same as in Scenarios
A–C. A row filled from the saved element shows its widget without the
description box, so its companion buttons appear only once the attribute
is picked again; a row added with "+ Add another" behaves as in A–C.

```
Admin Panel → Visual Editor → Select mode
  → Click any element that already has data-* attrs (or a class, or a
    mandatory attr like src/href)
  → Sidebar action panel → "Edit Params" (orange, with the pencil,
    between Add and Duplicate)
  → Form opens pre-populated:
    - Class tokens land in the CSS Class combobox as chips
    - Per-tag mandatory attrs (src for img, href for a, …) fill their widgets
    - A translation-key param (alt on img, title on iframe) fills its key
      picker, and a field's own params (a srcset's) fill that field
    - All other params become custom rows: the picker auto-attaches and a
      known catalog entry shows its smart widget in place of the value field
  → Edit any value → Save
    `editNode` receives a diff (addParams = new + changed, removeParams =
    keys removed from the form); the iframe updates in place, no full reload
  → Cancel or Back asks first, with a red Discard, if the form is dirty
```

**Out of scope on this surface**: tag swap (`<div>` → `<section>`),
editing component-call params, editing pure text nodes. For tag swap,
delete + recreate.

### 10.3 Companion attributes

Several attributes are designed to pair with another:

| If you use… | You'll usually need… |
|---|---|
| `data-state-list` | `data-bind` on descendants (per-field display) + optional `data-state-empty` |
| `data-state-pagenav` | (Optional companions) `-page-field`, `-totalpages-field`, `-window`, `-prev-next` |
| `data-auth-show` | `data-auth-source` on element or ancestor |
| `data-qs-complex` | `data-qs-complex-id` |
| `data-bind` | A surrounding `data-state-list` OR `data-list-template` container |

The catalog encodes these in each entry's `companion` field; the
description box lists them after "Often paired with:", as one "+ data-…"
button each, which adds that attribute as a new row.

`data-state-pagenav`'s four are all optional; the first three have a default
that covers the ordinary offset-pagination store, and the chevrons are off
unless asked for:

| Companion | Default | What it does |
|---|---|---|
| `data-state-pagenav-page-field` | `page` | the store field holding the current page number — written on click, then the store re-fetches |
| `data-state-pagenav-totalpages-field` | `totalPages` | the store field holding the page count, read to size the navigator. When it is missing or `≤ 1`, the navigator hides itself |
| `data-state-pagenav-window` | `2` | how many sibling pages to show each side of the current one before ellipsing. `0` collapses the whole thing to `1 … current … N` |
| `data-state-pagenav-prev-next` | none (no chevrons) | `true` adds a `‹` and a `›` button (previous page, next page). Left out, or any value other than the literal string `"true"`, there are none; the paged-navigator wizard ticks it by default and writes `true` |

The navigator itself re-renders on every store update. It is emitted by the
`paged-navigator` complex element (§8.7), but the binding is hand-authorable —
nothing about it depends on having used the wizard.

### 10.4 Tldr by family

- **`data-state-*`** = bind to a state store (live data flow). See §9.6.
- **`data-auth-*`** / **`data-storage-*`** = bind to localStorage / sessionStorage
  (auth + storage UI). See §9.5.
- **`data-consent-*`** = cookie-consent controls and consent-gated display. See §9.10.
- **`data-qs-complex*`** = mark a structure as bulk-translatable. See §8.7.
- **`data-bind`** / **`data-bind-attr`** / **`data-list-template`** = template-clone
  mechanics shared by `data-state-list` AND componentList rendering. See §9.2.
- **`data-error-for`** = `QS.validate` per-field error target. See §8.7.
- **`data-qs-textkey`** / **`-raw`** / **`-textonly`** / **`-node`** / **`-struct`** = editor-only
  selection chrome — do not author by hand.

### 10.5 Catalog file conventions

| Field | Purpose |
|---|---|
| `name` | The attribute (e.g. `data-state-show`) |
| `description` | English text; its first 80 characters show under the name in the dropdown, the whole of it in the description box once the attribute is picked |
| `category` | `state` / `auth` / `storage` / `consent` / `template` / `form` / `complex` / `internal` — the heading each group gets in the picker |
| `valueShape` | `store-field-ref` / `storage-spec` / `enum` (these three get a widget) / `selector` / `dot-path` / `plain-string` / `boolean-string` / `none` (these keep the plain text field) |
| `valuePlaceholder` | Placeholder of the value field, also shown as "Value shape:" in the description box; for a `store-field-ref` or `storage-spec` entry it picks the widget's form (`storeId` alone, a leading `has:`) |
| `valueOptions` | (enum; also written on the `boolean-string` entries, where no widget reads it) allowed values list |
| `companion` | Names of attributes commonly paired — one "+ data-…" button each in the description box, after "Often paired with:" |
| `tagsAllowed` | `['*']` or the tags it suits; informational, not enforced |
| `internal` | `true` for editor chrome (hidden from user picker by default) |
| `docAnchor` | The section of the documentation that covers the attribute; answered by `listDataBindings`, not shown in the picker |
| `examplePayload` | Short usage snippet |
| `since` | Version the attribute was introduced |

To add a new data-* attribute: implement the runtime hook (in `qs.js`
or wherever), then add one entry to the catalog. The picker picks it
up automatically; add its row to §10.1 by hand. Same pattern as
`qsVerbCatalog.php`.

---

## 11. PHP integration files

| File | Role |
|---|---|
| `secure/admin/AdminRouter.php` | Route parsing, auth gate, URL helpers. Holds the list of page names the panel serves: a first URL segment outside it answers `404`, so the files under `templates/pages/` that are partials of a parent view are not reachable as pages of their own. |
| `secure/admin/templates/layout.php` | Shell + nav + script loader; injects `window.QUICKSITE_CONFIG`. |
| `secure/admin/templates/pages/preview.php` | Preview page composition. |
| `secure/admin/templates/pages/preview-config.php` | Generates `window.PreviewConfig`. Critical boot dependency for all preview modules. |
| `secure/src/classes/WorkflowManager.php` | Workflow loader / validator / prompt renderer / step resolver. |
| `secure/src/classes/CommandRunner.php` | Internal command execution for trusted workflow data needs. |
| `secure/src/classes/CssParser.php` | CSS manipulation backing the style commands. |
