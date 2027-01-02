# QuickSite Workflow System — Complete Reference

> Reference for understanding, authoring, and debugging workflows.

## Table of Contents

1. [Overview](#overview)
2. [Architecture](#architecture)
3. [Files Involved](#files-involved)
4. [Workflow Types](#workflow-types)
5. [Adding a workflow](#adding-a-workflow)
6. [Site templates](#site-templates)
7. [JSON Spec Reference](#json-spec-reference)
8. [Markdown Template Reference](#markdown-template-reference)
9. [Execution Flow](#execution-flow)
10. [Condition Syntax](#condition-syntax)
11. [Known Patterns & Gotchas](#known-patterns--gotchas)

---

## Overview

The workflow system orchestrates multi-step operations — either manual (predefined API commands executed in sequence) or AI-assisted (a markdown prompt is rendered with live data, sent to an AI, and the AI's JSON response is executed as commands).

Every workflow has two possible components:
- **JSON spec** (`.json`) — defines the workflow: metadata, parameters, data requirements, steps, and/or a prompt template reference
- **Markdown template** (`.md`) — the AI prompt, rendered with dynamic data from the spec

A workflow can have steps (manual), a promptTemplate (AI), or both.

---

## Architecture

```
User fills parameters in the Workflows panel
        │
        ▼
┌─────────────────────────────────────┐
│         WorkflowManager.php         │
│                                     │
│  1. loadWorkflow(id)                │
│  2. fetchDataRequirements()         │
│     → CommandRunner executes        │
│       read-only API commands        │
│       (re-gated per command)        │
│  3. getWorkflowPhases()             │
│     each phase, when reached:       │
│     generateSteps()  [its steps]    │
│     renderPrompt()   [an AI phase]  │
└─────────────────────────────────────┘
        │                    │
    [manual]              [AI]
        │                    │
        ▼                    ▼
  Steps in the         Rendered markdown
  Batch panel          → sent browser-direct (BYOK)
        │                or copied out + pasted back
        │              → JSON response parsed
        │                    │
        └────────┬───────────┘
                 ▼
   Each command sent to /management/p/<projectId>/<command> with its declared method
   in turn, with the caller's session cookie + bearer token
```

---

## Files Involved

### Core Engine

| File | Purpose |
|------|---------|
| `<secure>/src/classes/WorkflowManager.php` | Core orchestrator — loading, data fetching, step generation, prompt rendering, spec validation |
| `<secure>/src/classes/CommandRunner.php` | Executes API commands internally (used by `fetchDataRequirements`) |

### Workflow Definitions

| Path | Content |
|------|---------|
| `<secure>/admin/workflows/schema.json` | JSON Schema defining the spec format |
| `<secure>/admin/workflows/core/*.json` | Workflow specs. **The only directory the engine reads** — a workflow you add goes here, beside the shipped ones. |
| `<secure>/admin/workflows/core/*.md` | Markdown templates, beside the spec that names them |
| `<secure>/admin/workflows/blocks/*.md` | Reusable prompt blocks injected via `{{> name}}` |
| `<secure>/admin/workflows/pins/*.md` | Pinned reminders auto-injected at top when listed in `pins: [...]` |
| `<secure>/admin/workflows/warnings/*.md` | Warnings auto-injected at top when listed in `warnings: [...]` |
| `<secure>/admin/workflows/examples/*.md` | Example fragments referenced via `{{> example.X}}` |
| `<secure>/admin/workflows/templates/*.json` | Site templates: what *Start from a template* builds, one file per template (see *Site templates*) |
| `public/admin/assets/template-previews/<template>/` | Each template's built preview, written by `<secure>/tools/template-previews.php` |
| `public/admin/assets/images/templates/<template>.jpg` | Each template's picture in the picker (`.webp` and `.png` are read too) |

**Workflows are extensible by file.** There is no in-app authoring surface and no
authoring command: a workflow *is* a JSON spec, plus a Markdown template beside it
when it drives an AI. Anyone with file access to the installation can add one —
see *Adding a workflow* below. The panel runs workflows; it does not create them.

### Admin UI

Workflows are run from the visual editor's **Workflows** mode (`ai-tools`)
(`/admin/preview` → Workflows). Any `/admin/workflows*` URL redirects there. One runs outside it too:
*Start from a template*, in the Dashboard's *New Project* dialog (*Site templates*).

| File | Purpose |
|------|---------|
| `<secure>/admin/templates/pages/preview/contextual-ai-tools.php` | DOM scaffold — workflow list + runner |
| `public/admin/assets/js/pages/preview/preview-ai-tools.js` | Client-side logic (list, filters, parameter forms, streaming, batch execution) |
| `public/admin/assets/js/core/workflow-runner.js` | A run on the project it is given: the phases resolved, the steps sent, what a stop keeps |
| `public/admin/assets/js/core/template-picker.js` | The templates' cards, their large preview, the checks of a workflow's fields |
| `public/admin/assets/js/pages/new-project.js` | The New Project dialog: its form, and the run of *Start from a template* on the project it makes |
| `public/admin/assets/js/pages/ai/lib/ai-call.js` | Browser-direct AI dispatch (BYOK) — no PHP proxy |

See [ADMIN_PANEL.md §8.12](ADMIN_PANEL.md) for the runner UX.

### API Endpoints (via admin router)

The helper endpoints live in `public/admin/api/index.php`. Both are
project-scoped, so the project marker is **required**, not optional — a call
without it is refused with `400`:

```
/admin/api/p/<projectId>/<action>
```

Each takes the same session cookie and bearer token as a person's command.


| Action | Method | Purpose |
|----------|--------|---------|
| `ai-spec-raw/<id>` | GET | Load the spec definition itself (parameter schema, metadata) |
| `workflow-generate-steps` | POST | A workflow's phases, each with its steps resolved: the whole run (the plan), or one phase when the run reaches it — an AI phase's prompt (`prompt: true`), an AI answer's commands read back with what they delete or change (`answer`), those the workflow does not allow and those whose `params` is no object left out and listed in `refused`, each with its reason. `resumed: true` says the run was stopped and is taken up again. A parameter the workflow's form would refuse answers `400`: `error`, a sentence naming each field at fault, and `errors`, a list of `{field, code, message}` (*How a run's parameters are checked*). `params` that is no object answers `400` too; left out, `null` or `[]`, it holds no parameter, and the run is planned on its defaults. The plan's `leftOut` lists each sub-workflow the run does not follow, `{workflowId, title, by, reason}` (*Sub-Workflows*), and is empty when there is none. When a reading the run needs is refused, the answer is `409` with no plan and no phase: `error`, a sentence naming the workflow and each reading with what it asked and why it was refused, and `refusedReadings`, a list of `{reading, command, asked, status, code, message}` (*`dataRequirements`*) |

Resolved commands are **not** executed through a batch endpoint. The client runs
them one at a time against the Management API at
`/management/p/<projectId>/<command>`, using the command's declared method,
the session cookie and the
caller's bearer token — so every step passes the same authorization as any other
API call. The marker is part of the base URL the panel hands the runner, which is
why a step never names a project itself.

---

## Workflow Types

### Manual Workflows

Have `steps` array, no `promptTemplate`. Steps are predefined API commands with parameter placeholders.

**Example:** `fresh-start.json` — deletes the aliases, the routes, the components and, unless it keeps them, the media files and the languages, then resets the texts and the styles. Each step is a concrete command with `forEach` loops over live data. It deletes the components in `listComponents`' `removal_order`, each one after every component that uses it, as `deleteComponent` refuses a component another one uses: one pass deletes them all. Components that use each other, and those only they use, come last and are refused, and stay. Its reset of the texts keeps the words the consent layer and the storage and privacy registries own and, when it keeps the media files (*Keep Media*, the default), the words of their `alt` keys too: Media's group `alt` and the site templates' group `photos`. **Keep Languages** (the default) keeps every language of the project and resets each one as it resets the default: `replace`, the same `keep`, and its starting words (named below) in its own language, so a kept language keeps its consent, storage and privacy words, and its pictures' when the media files are kept, and none of the old site's page words. Unticked, every language but the default is removed. Either way, the word files of languages the project does not have are removed (`cleanOrphanTranslations`). Its last step turns the theme mode off, as the switch and the dark colours went with the components and the stylesheet: a run that wants dark mode (a site template's with its dark mode, Create Website's with *Include dark mode*) sets it on again after. The site's name, the home and 404 pages' tab titles and the 404 page's heading and message it writes are QuickSite's starting words, in each of the site's languages (*Known Patterns & Gotchas*, 11).

**Use case:** Deterministic operations that don't need AI creativity.

### AI Workflows

Have `promptTemplate` pointing to a `.md` file. The markdown is rendered with live system data and user parameters, then the user sends it to an AI assistant.

**Example:** `create-website.json` + `create-website.md` — fetches help docs for relevant commands, renders a detailed prompt with conditionals based on whether multilingual is enabled.

**Use case:** Creative operations where AI generates the command sequence (page structures, styles, content).

**Create Website's options.** Both Create Website workflows (one AI request, and in phases) take the same options. Each
of the three below adds to the prompt only when it is ticked:

| Option | Parameter | What it does |
|---|---|---|
| Include dark mode | `param.darkMode` | Runs *Theme Switch Button* before the AI's phase; the prompt explains the `theme-switch` component, which the AI places once where it wants, and the dark palette, the same CSS variables written with `setRootVariables` and `"themeTarget": "dark"` (in phases, by the *Restyle* phase). After the AI's phases, *Theme mode* switches the dark mode on (light first, the visitor's switch on): the AI never sets it. |
| Let the AI bring its own pictures | `param.aiPictures` | The prompt teaches `uploadMedia` by `url` and its rules: the same link wherever the picture shows, its upload first, a link that stays reachable for at least an hour or no picture, a picture the author may use, its `alt` a key of the group `alt` with its words. Unticked, the prompt does not name the command and an answer's `uploadMedia` is left out. The run then puts the stored file in the link's place (*AI Workflow Execution* below). |
| Include my starred files | `param.includeAssets` | The starred files (at most 15) with their descriptions, the author's own words and the first thing to go by; a file's `alt` is a key of the site's texts, which the AI writes as the picture's `alt`, its words the author's (which *Fresh Start* keeps); and a note to look at the pictures if the author attached them. The panel lists the starred pictures to attach (`attachStarred`). |

With neither picture option selected, the form explains that the site may look a little simpler.

Both Create Website forms initially select the site's languages. The confirmation names each language the run will remove. At the end, Create Website checks for missing page titles and reports the affected pages and languages.

Both Create Websites run *Fresh Start* with *Keep Languages*, as *Start from a template* does: the project's languages stay, each reset as the default is (*Manual Workflows* above), and *Setup Languages* then adds and removes only what the run asks for. A picture's alt text and the consent, storage and privacy words written in a language the run keeps stay in that language's words; a language the run adds starts as a copy of the default language's.

### Hybrid Workflows

A workflow with both `steps` and a `promptTemplate` runs as an AI workflow: its prompt is built and its AI's answer runs; its `steps` are not run. To run steps before or after an AI prompt, put them in a workflow of their own and name it in `preWorkflows` or `postWorkflows` (see *Sub-Workflows*).

### Sub-Workflows

Workflows can reference other workflows via `preWorkflows` and `postWorkflows`:

```json
"preWorkflows": ["fresh-start"],
"postWorkflows": [
    {
        "id": "update-lang-switch",
        "condition": "param.multilingual === true",
        "params": { "languages": "{{param.languages}}" }
    }
]
```

Every workflow runs in phases: each pre-workflow, then the workflow itself, then each post-workflow, in order — manual and AI workflows alike, and any of them may be an AI workflow. A sub-workflow's condition is decided when the run is planned, and again each time the run reaches a phase; a phase is resolved when the run reaches it, its own data requirements fetched against the project as the earlier phases left it, so it sees what they changed. Each phase has a key — the entries that lead to it and, for a repeated entry, its item — and the run asks for a phase by its key: when a condition or a `forEach` that reads the project's data now plans another phase in its place, the run stops there with *The run's plan changed: start the run again*. If a request for the next phase fails in the Visual Editor, the rest is kept for another attempt from that phase. An AI phase builds its prompt when it is reached: an AI workflow's pre-workflows run before its prompt is built, its post-workflows after its commands. A sub-workflow takes the parameters its parent passes it and its own defaults for the rest. An entry with `forEach` runs its sub-workflow once per item, read like a step's `forEach` and `filter`, whenever the condition is, `{{$value}}` in its `params`. An AI sub-workflow whose entry says `"request": "parent"` takes its parent's *Your prompt* instead of a field of its own; each review before it shows that request, editable for the phases still to run. A sub-workflow's own pre- and post-workflows are phases of their own, five levels deep at most, the run's own workflow being the first. **What a run does not follow is said:** a sub-workflow already on the way to itself (`cycle`), one nested deeper (`tooDeep`) and one that no file of `core/` holds or that cannot be read (`missing`) are left out, the rest of the run goes on, and the plan names each in `leftOut`, with the workflow that calls it (`by`). One whose condition does not hold, or whose `forEach` has no item, is not left out: it was not to run. Between two phases the runner pauses for a review unless *Run without stopping* is on, and what a phase deletes or changes is confirmed before it runs ([ADMIN_PANEL.md §8.12](ADMIN_PANEL.md), *A run, phase by phase*).

---

## Adding a workflow

A workflow is one or two files on disk. Nothing else registers it — no command,
no database row, no build step. Drop the files in and the panel picks them up on
the next page load.

Both files go in the same directory, and it is the only one the engine reads:

```
<secure>/admin/workflows/core/my-workflow.json     the spec  — always
<secure>/admin/workflows/core/my-workflow.md       the template — AI workflows only
```

The spec's filename **is** the workflow id the engine looks up, so
`my-workflow.json` must declare `"id": "my-workflow"`.

### The smallest thing that works

This is `global-design`, shipped under `core/`, quoted whole. It is an AI
workflow with no parameters — the least a real spec can carry:

```json
{
    "$schema": "../schema.json",
    "id": "global-design",
    "version": "1.0.0",
    "meta": {
        "icon": "🎨",
        "titleKey": "ai.specs.globalDesign.title",
        "descriptionKey": "ai.specs.globalDesign.description",
        "category": "look",
        "answerLength": "short",
        "tags": ["design", "colors", "variables", "theme"]
    },
    "parameters": [],
    "dataRequirements": [
        {
            "id": "rootVariables",
            "command": "getRootVariables",
            "extract": "data.variables"
        },
        {
            "id": "helpSetRootVariables",
            "command": "help",
            "urlParams": ["setRootVariables"],
            "extract": "data"
        }
    ],
    "relatedCommands": ["setRootVariables"],
    "promptTemplate": "global-design.md"
}
```

Required: `id`, `version`, and a `meta` carrying `icon`, `category`, and one of
`name` or `titleKey` — plus either `steps` or `promptTemplate`. Everything else
above is optional.

⚠ An editor that reads `schema.json` says what is missing as you type. The engine
says it late, or not at all (*How you know it worked*, below): a manual workflow
with no name is listed under its id, and runs. Give every workflow a `name`.

⚠ **Use `name` and `description`, not `titleKey` and `descriptionKey`.** The
shipped workflows use translation keys because their text lives in the admin
locale files. A key that no such file holds is shown as it is written, so your own
workflow would be listed as `my.workflow.title` until you add its words. Direct
strings need none:

```json
"meta": { "icon": "🎨", "name": "My Workflow", "description": "What it does", "category": "look" }
```

### How the template consumes what the spec declares

This is the whole contract between the two files. Every reference in the
template resolves against something the spec named:

| In `global-design.md` | Comes from |
|---|---|
| `{{json rootVariables}}` | the `dataRequirements` entry with `"id": "rootVariables"` |
| `{{> command.setRootVariables}}` | the name listed in `relatedCommands` |
| `{{> output-json-only}}` | `<secure>/admin/workflows/blocks/output-json-only.md` |
| `{{> example.global-design-output}}` | `<secure>/admin/workflows/examples/global-design-output.md` |

So the rule is: **a template can only reach data the spec asked for.** Adding
`{{json somethingElse}}` to the template writes `(no data)` unless a
`dataRequirements` entry with that `id` fetches it first. The same holds in the
other direction for manual workflows — a step's `forEach` and `{{data.x}}`
placeholders resolve against `dataRequirements` ids, not against arbitrary names.

### Steps 1 to 5

1. **Write the spec.** Copy a shipped one whose shape matches what you want —
   `global-design.json` for an AI workflow, `setup-theme-switch.json` for a
   manual one — and change the `id` to match your filename. Point `$schema` at
   `../schema.json` so an editor that understands JSON Schema will complete and
   check the shape as you type.

2. **Declare the data you need.** Each `dataRequirements` entry runs one
   read-only command through the workflow engine before anything renders. Its
   `id` is the name your template and steps will use. `extract` picks a path out
   of the response — without it you get the whole `data` object.

3. **Write the template** (AI workflows only), named exactly as `promptTemplate`
   says, in the same directory. Reference your data requirements by their ids.
   `{{> command.X}}` inlines the API documentation for command `X`, which is the
   most reliable way to tell an AI what a command actually accepts.

4. **List `relatedCommands`.** Every command the workflow will end up calling. For
   an AI workflow it is what the answer may send: a command left out is dropped
   from the answer. It also decides who is offered the workflow, with the commands
   of the steps, which count without being listed. One that only a
   `dataRequirements` entry reads does not count, so list it too if some roles
   cannot run it.

5. **Reload the panel and run it.** Open the visual editor, switch to
   **Workflows**, and your workflow appears in the list under its group, its row
   saying what a run does. Running it is the check — see below.

### How you know it worked

**Opening the workflow shows its plan.** Open **Batch** to see each phase with its
steps, as they stand for this project and the values in the form: nothing is sent
before **Run**. The plan does not say what an AI will answer, nor whether a step
will be accepted: a spec is only correct with respect to what you wanted, and only
a run can tell you that.

What the engine does check, and what it does not, decides where a mistake shows
up:

| Mistake | Where you find out |
|---|---|
| The JSON does not parse, or has no `id` | The workflow never appears in the list at all. |
| The shape is wrong — no `category`, a parameter with no `type`, neither `steps` nor `promptTemplate` | The workflow is listed like any other. A manual one is planned all the same, with nothing to run when it has no step; an AI one stops when the run reaches its prompt, with *Invalid spec*. `GET /admin/api/p/<projectId>/ai-spec-raw/<id>` says it without a run: its `validation` lists each fault. |
| A `dataRequirements` command name is misspelt, your role cannot run it, or it refuses (what it reads is not there, say) | No plan: the panel names the reading and the command's reason (*Insufficient permissions for this command*, for a misspelt name too), and nothing runs. `mayBeMissing` lets what is not there yet pass (*`dataRequirements`*). For an AI workflow, a command beyond your role is told with the plan, and any other refusal when the run reaches its prompt. |
| A sub-workflow's `id` names no workflow, or the files call each other in a circle | The run goes on without it, and the panel says which workflow was left out, and why. |
| A template references data no `dataRequirements` entry fetched | The prompt says `(no data)` in its place, for `{{json x}}` and `{{data.x}}`; a bare `{{x}}` stays as written, and a loop writes nothing. |
| A partial name is misspelt | `{{> yourtypo}}` appears verbatim in the rendered prompt, and a line goes to the server's PHP error log. |
| A step calls a command your role lacks | That step is refused when it executes; earlier steps have already run. |

⚠ **A manual workflow's steps are not a transaction.** They execute one at a
time against the Management API, and a failure part-way leaves the earlier
commands applied. Test a destructive workflow on a project you can throw away, or take a backup
first — the shipped `fresh-start` deletes every route and component, and
every media file and language it is not told to keep, before it resets styles. It keeps the words the consent layer and the storage and privacy
registries own, as those outlive the pages: its `setTranslationKeys` steps name them in `keep`. A workflow
that replaces a language's texts does the same.

---

## Site templates

*Start from a template* (`start-from-template.json`) is one workflow for every ready-made site. Its first
parameter is a picker of templates; its steps are the picked template's. It asks no model.

**It runs in two places,** with the same steps and the same result: on the project being edited, from the visual editor's Workflows, and on a
project just made, from the Dashboard's *New Project* ([ADMIN_PANEL.md](ADMIN_PANEL.md) §9.23).

Signed-in callers can read the same template choices and translated kind labels with
`GET /management/listSiteTemplates`, even before they have a project. The command takes `lang`, the panel language
the names come in (else the request's `Accept-Language`), changes nothing, and returns the base addresses for the
pictures and previews. Its `fields` are the workflow's other parameters, each with its label, its help, its checks (`validation`), including a localized `patternMessage` when supplied, when it is asked (`condition`), whether it must be filled (`required`) and its first value (`default`), so that a
form outside the editor asks and checks what this one does: *New Project* draws them from there.

**Templates that read installation help.** Both forms show **Build for another server** for a template with an
`installation:help` resolver. Leave it clear to use the current installation. For another server, confirm the
**Public address of the QuickSite installation**, including its folder if any. The workflow offers the configured
public base when available and requires absolute HTTPS. It adds `/management` once and creates or reuses the
anonymous server-side `reference/help` endpoint. A conflicting registry entry or missing permission stops the run
before setup changes the site.

**A template is one file**, `<secure>/admin/workflows/templates/<id>.json`. Put a file there and the picker
offers it: nothing else is edited. Like workflows, templates are shipped files: only that folder is read, and
a run names a template by its id.

```json
{
    "id": "my-template",
    "icon": "🏠",
    "title": "My template",
    "description": "One line under the name",
    "languages": ["en", "fr"],
    "asks": ["businessName", "phone"],
    "steps": [
        { "command": "editStructure", "params": { "type": "menu", "structure": [
            { "tag": "nav", "children": [
                { "tag": "a", "params": { "href": "/" }, "children": [{ "textKey": "site.name" }] },
                { "$if": "param.darkMode === true", "component": "theme-switch", "data": {} }
            ] }
        ] } },
        { "command": "setTranslationKeys", "condition": "param.multilingual !== true", "forEach": "param.language",
          "params": { "language": "{{$value}}", "translations": "{{texts.{{$value}}}}" } },
        { "command": "setTranslationKeys", "condition": "param.multilingual === true", "forEach": "param.languages",
          "params": { "language": "{{$value}}", "translations": "{{texts.{{$value}}}}" } }
    ],
    "data": {
        "texts": { "en": { "site": { "name": "My site" } }, "fr": { "site": { "name": "Mon site" } } },
        "dark": { "--color-bg": "#111111" }
    }
}
```

| Key | What it is |
|---|---|
| `id` | The file's name without `.json`. A file whose `id` is not its name is left out. |
| `title`, `description` | The name and the line on the template's card, as written. `titleKey` and `descriptionKey` name a translation instead (the shipped templates use them). |
| `icon` | Shown on the card when the template has no picture |
| `languages` | The languages the template is written in. A run offers these and no other. |
| `kind` | The kind of site the template is for, as an id: `services`, `hospitality`, `shops`, `gatherings` or `general` in the shipped row. The picker lists the templates kind by kind. Left out, the template comes last. |
| `asks` | The optional fields the template asks a run for, by the row's parameter ids: `businessName`, `phone`, `email`, `address`, `bookingUrl`. The form shows a field only for a template that lists it. Left out, the template asks for none. |
| `steps` | The template's commands, read as any workflow's steps (see *`steps`*): `condition`, `forEach`, `filter`, placeholders and `$if`. A template may ship a component with slots: the step writing it keeps them, and a page fills them where it calls the component. |
| `data` | What the steps read, by key: `{{texts.fr}}`, `{{dark}}`. A template whose `data.dark` is not empty is offered with a dark mode. |

**What a run chooses, and what the steps read:**

| Field | In a step | What the row does with it |
|---|---|---|
| Template | `param.template` | The steps are that file's |
| Several languages | `param.multilingual` | Runs *Setup Languages* with the languages ticked, then *Update Language Switch* |
| Languages | `param.languages` | The template's languages, at least two ticked |
| Main language | `param.language` | The site's default language, one of the template's |
| Include dark mode | `param.darkMode` | Runs *Theme Switch Button*; shown only for a template with dark colours |
| Name, Phone number, E-mail address, Address, Booking or ordering link | `param.businessName`, `param.phone`, `param.email`, `param.address`, `param.bookingUrl` | Nothing: the template's own steps read them. Each is shown only for a template whose `asks` lists it, and is empty when left empty |

A run goes through *Fresh Start* (keeping the project's languages, each reset), *Setup Languages*, *Update Language Switch* when the site has several
languages, *Theme Switch Button* when it has a dark mode, then the template's steps. **Several languages** — the
`multilingual` box of this run and of *Setup Languages* and the two Create Websites — is the form's choice between one
language and several, with nothing stored behind it: a site with two or more languages is multilingual. *Setup
Languages* adds the languages chosen with `addLang` (adding the second carries the site's words into the default
language's file), sets the default with `setDefaultLang`, and removes the others with `deleteLang` (removing down to
one carries them back into `default.json`). The languages are set
before the template's steps, since a language's texts can only be sent once the language exists.

Picking a template initially selects the languages it shares with the site. When they share none, choose a language before running. The confirmation names every language the run will remove.

**The kinds are the picker's own list.** The row's `template` parameter lists them as its `options`, in the order the picker
shows them: each a kind's id (`value`) and the key of its name (`labelKey`). A template states one of those ids as its `kind`.
The picker then shows the templates kind by kind, each kind under its name, with a row of buttons above them (**All**, then
one per kind with the number of its templates) that shows one kind alone. A template whose `kind` is missing, or is no id of
the list, comes last under **Other**. A new kind is one more entry of `options` and its name in the translations; with no
`options` the picker shows no kinds.

**A field a template asks for is optional, and the template holds the sample that stands in for it.** The template always sends its
sample texts; a step under a condition (`"condition": "param.multilingual !== true && param.phone"`) then sends what was typed over
them, as a text of the site, the same in every language. A link is written in its two variants, each under `$if`: the field's value
(`"$if": "param.phone"`, `"href": "tel:{{param.phone | tel}}"`) or the sample's (`"$if": "!param.phone"`). The `tel` filter keeps a
number's digits and a leading `+`, which is what a `tel:` address takes. For one value to fill every place, a template keeps the
business name out of its sentences: it is a text of its own (`site.name`), shown where a name stands alone.

**What a shipped template shows.** A template by type of business holds what a person of that trade needs on one site, with sample
content that cannot pass for real: every business and person name carries *Sample* (*Exemple* in French), every address is of
`example.com` or of a street and a town that do not exist, every phone number is one that is never assigned, and a review says that
it is a sample. Nothing it shows comes from outside: its pictures are its own photos (below) or what its stylesheet draws. A way
to book, call, order or ask for a quote is a link (`tel:`, `mailto:`, or the address of the service the author uses), not a form.
One template is the exception, by design: *QuickSite* is QuickSite's own website (below), so its facts, its links and its marks are
real.

**The palette of a template.** A template brings its whole palette, so nothing of the replaced site's stays: its `editStyles`
step sends `"preservePalette": false`, then one `setRootVariables` step writes each theme's colours. Without that parameter,
`editStyles` keeps the palette the site has when the stylesheet sent holds none (see `help`), and the old variables stay in the
stylesheet beside the template's.

**Photos in a template.** A template's photos are QuickSite's own, shipped in `<secure>/admin/workflows/templates/photos/`
beside `photos.json`, the record of how each was made (the model, the prompt, any edit, the terms; the photos are CC0, but the
QuickSite template's, whose records each name their source and their own licence). One
folder holds every template's photos: a photo's name starts with its template's id, and is the file's name in a project. A run
brings each into the project's images with one `uploadMedia` step, before the pages that show it:

```json
{ "command": "uploadMedia", "params": { "templatePhoto": "trades-job.webp", "alt": "photos.trades.job" } }
```

`templatePhoto` reads that folder alone and fetches nothing, so a run brings its photos the same way on a server and on a local
install. It accepts `.webp`, `.jpg`, `.jpeg`, `.png`, `.avif` and `.svg` file names. The photo goes through every check of an
upload, including SVG sanitization. A comment before the root is accepted when the file is XML with an SVG root in the SVG namespace. A second run reuses the same photo under that name. For SVG, the sanitized shipped bytes
must match the stored file. A page shows a photo as an image (`"tag": "img"`, `"src": "/assets/images/trades-job.webp"`), never as a stylesheet
background, so an author swaps it in the editor like any image; its `alt` is a key of the template's texts, so it follows the
language. The step that brings the photo in passes that same key as `alt` (`photos.trades.job` above), so the project's media file
carries it: Media shows the photo's text in each of the project's languages, and a text changed there changes every page that
places the photo. Each photo's key is its template's own, `photos.<template>.<photo>`, the template's id written in camelCase
(`photos.foodAndDrink.room`), as a key is read only when each of its parts holds letters, digits and `_`: on a project that ran
two templates, each photo keeps its own words. No text is laid on a photo: words sit beside or under it, so their contrast is the palette's whatever photo an author
puts in its place. The previews' tool keeps a template's photos once for both themes, and a photo that changes makes its
template's preview stale.

**A template's 404 page.** A run starts from the bare page *Fresh Start* leaves: what happened, a sentence and a link to
the home page, with no style. A template writes its own with one more `editStructure` step, beside its other pages; one that
does not keeps the bare one.

```json
{ "command": "editStructure", "params": { "type": "page", "name": "404", "structure": [
    { "tag": "main", "params": { "class": "not-found" }, "children": [
        { "tag": "h1", "children": [{ "textKey": "404.pageNotFound" }] },
        { "tag": "p", "children": [{ "textKey": "404.message" }] },
        { "tag": "a", "params": { "class": "btn btn-primary", "href": "/" }, "children": [{ "textKey": "404.backHome" }] }
    ] }
] } }
```

Twelve of the thirteen shipped templates write that page the same way, each in its own look: the same three texts, in the template's words under `404`, the
template's own classes, and one drawing of its subject (a barrier, a mirror, a signpost) that its stylesheet makes. No picture and no script is added. What is drawn,
the number 404 included, sits in elements marked `aria-hidden`, so a screen reader reads the three texts alone.
The page fills the room between the menu and the footer by one rule, `body:has(> .not-found)`, which
touches no other page of the site; a browser that does not know `:has()` shows the page at its own height. *QuickSite* writes
its own, with its robot. A preview leaves the 404 page out: to see it, open an address that does not exist on a site
the template made.

**Adding a language to a template:** add its code to `languages` and its texts under `data.texts`. The
shipped templates send each chosen language's texts with one step, `{{texts.{{$value}}}}`, so nothing else
changes.

**A template fits a phone, a tablet and a computer.** QuickSite has two limits, the panel's own: a phone up
to `40rem` (640 px), a tablet up to `64rem` (1024 px), a computer above. A template is never made for one of them
alone, and it fits from the narrowest phone in use, 320 px wide, up.

- **Wrap first.** A layout that needs no width uses none: a grid's columns as `minmax(min(320px, 100%), 1fr)`, a
  title's size as a `clamp()` whose largest value is the computer's, `flex-wrap: wrap` on a row of links,
  `overflow-wrap: break-word` for a word longer than the screen. Each fits every width with no media query.
- **When a width is needed,** only `@media (max-width: 64rem)` (the tablet) and `@media (max-width: 40rem)` (the
  phone), written exactly so: at most one block of each, at the end of the stylesheet, the tablet's before the
  phone's, and no plain rule after them, which would override them. A template that needs neither has none. A
  `rem` in a media query is the browser's default text size, never the site's root size: the limits stay 640 and
  1024 px whatever the site sets on `html`, and grow only for a visitor who raised their browser's text size.
- **Nothing is out of reach.** At every width, no page is wider than the screen, no text is cut, and every link and
  button can be reached. A menu that does not fit wraps onto another row; on a phone, a bar fixed or sticky at
  the top scrolls with the page, so it never covers what is under it.
- **What the run's options add fits too:** the language switch and the light/dark button take their look from the
  template's stylesheet.

The tool below refuses a template whose stylesheet names another width, holds a second block of either, puts the
phone's before the tablet's, or a plain rule after them: it builds no preview for it, and `--check` names it. It
reads the stylesheet each template's run makes by the same rule, once the run is built, and builds no preview for one
that breaks it (the previous preview is kept). A run's steps keep the widths last: a command that adds a rule, a
`:root` or `[data-theme="dark"]` block or an animation writes it before the stylesheet's first `@media` block, and a
new width block in its order (see `setStyleRule` in `help`). A media query that names no width
(`prefers-reduced-motion`, say) is not this rule's.

**The picture and the preview.** A template's picture is `public/admin/assets/images/templates/<id>.jpg`
(`.webp` or `.png`); without one its card shows its icon. Its preview is built by a tool, from a shell:

```
php <secure>/tools/template-previews.php
```

It builds each template with every one of its languages, in its light theme and in its dark theme when it
has one, and keeps the pages as static files under `public/admin/assets/template-previews/<id>/`. The panel
shows a preview only while it matches the template's file: change the file, and its card shows no **Preview**
button until the tool has run again. `--check` builds nothing and says which previews are stale.

**Previews of pages with data.** Put public, synthetic examples under the template's top-level
`previewSamples` key, by route path and zero-based resolver slot. Each value is the whole JSON response the
resolver's `expose` paths read. Keep an unkeyed list to two representative entries. For keyed repeats, include
one entry for each key the page selects. A help fixture can show one parameter and an answer code such as
`400.route.invalid_segment`. The tool checks the sample against the rendered page, serves it in a temporary build
and fails if the run attempts a real fetch. Missing samples draw no rows. The Preview dialog shows a localized note
outside the page when a page lacks sample data. The template file and the tool's provider count toward preview freshness.
Applied templates and ordinary builds use their configured sources.

**A link that leads out of a preview.** A preview holds the template's own pages, in its own languages, and nothing else:
that list is the build's, so nothing is written in a template for it. A link to anything else (the sample's booking page, a
call, a letter, a page the preview does not hold) is switched off in the preview's copy, and a press on it makes the dialog
say, in the panel's language, that the link works on a real site. The site a run makes keeps every link.

**A page that needs the site's runtime is left out of the preview.** A preview runs none of the site's scripts, so a page whose
tags carry an attribute only the site's runtime serves (an event handler such as a search field's, a binding) is not among the
preview's pages, and a link to it is one of the links above. The tool reads the attributes of the tags alone: a page whose text
quotes such an attribute, as a reference page does, is kept. A template whose home page needs the runtime gets no preview.
A preview then holds what its visitor can reach: a page no kept page leads to, following the links from the home page, is left
out too, as is a page whose every link passes through one left out. The tool names the pages it leaves out, and `preview.json`
lists them (`left` for the runtime's, `unreached` for the others).

**QuickSite's own site is a template.** *QuickSite* (`quicksite.json`) is QuickSite's own website: its home page, its templates
gallery, its docs and its commands reference, in English and French, with a dark mode. It is the exception to *What a shipped
template shows*: its facts, its links and its marks are real by design, its pictures are QuickSite's own marks and pictures of its
panel, and their records in `photos.json` name their source and their licence. The project folder QuickSite ships
(`<secure>/projects/quicksite/`), which belongs to nobody, is this template's output: a run with both languages, English first, and dark mode. A site made
from it says nothing about who runs it: its Privacy page names no operator, no servers' logs and no supervisory authority, and
declares the server the presentation video plays from as a third party; a new owner sets their own on the panel's Privacy page.

**A template made from a project.** That template is not written by hand: a tool reads a project and writes the template
from it, re-run whenever the site changes.

```
php <secure>/tools/template-from-project.php <project-id> <template-id>
php <secure>/tools/template-from-project.php <project-id> <template-id> --check
```

It writes every address, picture, component, page, the menu and the footer, each language's words, the stylesheet with its
palette, and the privacy settings a copy may carry, then each policy generator; every structure and word list is the template's
data. It leaves out what describes who runs the site (the operator, the servers' logs, the supervisory authority, the
operator's own servers as their own), which `--deployment=<file>` writes as a step list for that site to run after the template.
It refuses a project holding anything no template step can make (another kind of media, an unsupported API, aliases, a consent layer, a
setting no command writes, and the like), and a picture whose name is not a template photo's. `--check` writes nothing and says
whether the template and its photos are still what the project gives. Then build the previews again.

The exporter carries route data resolvers for installation help and anonymous, server-callable public GET endpoints.
It writes routes, API registrations and resolvers before page structures. Ordinary API bases travel with their definitions.
Installation-help resolvers keep the portable `installation:help` source. The workflow supplies the build binding
when requested. Credentials, custom headers, a fixed query in an endpoint's path, private samples and unrepresentable
sidecars are refused by name.

---

## JSON Spec Reference

### Required Fields

```json
{
    "id": "my-workflow",           // kebab-case, unique
    "version": "1.0.0",           // semver
    "meta": {
        "icon": "🎯",             // emoji for display
        "name": "My Workflow",     // display name (alternative to titleKey)
        "category": "tools"        // see groups below
    }
}
```

> Core workflows use `titleKey`/`descriptionKey` (i18n translation keys) instead of `name`/`description`.

### Groups (`meta.category`)

The Workflows panel lists the workflows by what a person wants to do, in this order:

| Value | Group, on screen | Under it |
|---|---|---|
| `start` | Start a new site | Replaces what is there |
| `add` | Add to my site | Keeps what is there |
| `look` | Change the look | Colours, styles, animations |
| `texts` | Texts and languages | Words, translations, the switch |
| `privacy` | Cookies and privacy | Your consent banner and pages |
| `tools` | Tools | For when you know what you want |

The list is `schema.json`'s enum, and its order is the panel's; a group's words are `workflows.categories.<value>.title` and `.desc` in
the panel's translations. A group with no workflow shows nothing. Another name still runs, as the engine checks only that `category`
names a group, and the panel lists it last, under its own name.

### What a workflow's row says

Under its title, a row says what a run does, read from the workflow's file and every workflow it may reach
(`WorkflowManager::rowFacts()`), so a new file says it with nothing to declare:

- **AI or not, and how many requests:** a `promptTemplate` in its reach asks a model, unless that workflow is `pasteOnly`; one
  request, or several when its reach holds two AI workflows or a `forEach` repeats one. `meta.answerLength` adds how long the
  answer runs.
- **Can delete** and **Changes:** each step of its reach as its file writes it, and each command an AI answer may send
  (`relatedCommands`), read as a run's review reads them (*What a run warns about*, below). As nothing is fetched, each says what a
  run *can* do: a step repeated over a project's pages deletes nothing where there is none.
- **Can run any command, one that deletes included:** `answerRules.anyCommand`.
- **What it needs:** `meta.needsKey`.

### Optional Fields

#### `meta.description` / `meta.descriptionKey`
Short description shown on the workflow's row, cut at two lines.

#### `meta.tags` (array of strings)
Words the list's search reads and nothing shows. Example: `["create", "website", "multi-page"]`

#### `meta.answerLength`
`short` | `long` — how long the AI's answer runs, added to the row's words (*Uses AI: one request, short answer*): short is up to
about 5,000 characters, long is the whole of a site. Set it only from a measure or an estimate that stands far from the line; left
out, the row says how many requests and no more.

#### `meta.needsKey`
A translation key of a short text naming what the project must hold before a run makes sense, shown on the row: *Needs a cookie
banner*. It is shown in the panel's language only where that language holds the key.

#### `pasteOnly` (boolean)
The commands are pasted by hand and no model is asked: the row says *No AI: you paste the commands*, and the requests a run sends
count none for it. Its `promptTemplate` is what the paste box asks for. `run-batch` is the one.

#### `parameters` (array)
User input form fields. Each parameter:

```json
{
    "id": "languages",                    // referenced as {{param.languages}}
    "type": "text",                       // see types below
    "label": "Language",                  // direct text
    "labelKey": "specs.params.lang.label",// OR translation key
    "placeholderKey": "...",              // optional
    "helpKey": "...",                     // optional help text
    "default": "en",                     // optional default value
    "required": true,                    // optional
    "condition": "multilingual === true", // show/hide based on other param
    "validation": {                      // optional constraints
        "minLength": 2,
        "maxLength": 100,
        "pattern": "^[a-z]+"
    }
}
```

**Validation constraints**:
- `minLength` / `maxLength` — character count limits (for `text` and `textarea`)
- `pattern` — a regular expression that the whole value must match (for `text` and `textarea`); the pattern in the snippet above, for example, restricts input to lowercase letters. The browser reads it as JavaScript and the server as PHP, so write only what both understand: no character written by its code, no Unicode class. One the server cannot read is skipped there, with a line in PHP's error log.
- `patternMessage` or `patternMessageKey` — a sentence shown for a pattern mismatch, either given directly or translated like a field label. A field without one uses the panel’s generic mismatch message.
- `min` / `max` — numeric range limits (for `number`)
- `minItems` / `maxItems` — array-length limits (for `tag-select`)

Hidden parameters (those failing their own `condition`) skip these constraints and `required` — useful for "Languages must contain ≥2 entries, but only when Several languages is ticked" style rules. An empty value breaks `required` alone: a list that must hold two entries and may not be empty has both.

**Parameter types:**
- `text` — single-line input
- `textarea` — multi-line input
- `select` — dropdown (needs `options` or `optionsFrom`)
- `tag-select` — multi-select (needs `optionsFrom`; backed by an array value)
- `checkbox` — boolean toggle
- `number` — numeric input (renders `<input type="number">`)
- `selector` — auto-fills from the visual editor's current iframe selection. Read-only display in the Workflows panel; the param value is a structured object `{ tag, classes, struct, node }`. Workflow steps reference subfields with `{{param.X.tag}}`, `{{param.X.struct}}`, etc.
- `template` — a picker of site templates: one radio card per file of `templates/`, with its picture, its name and its line. Its value is the template's id. Its choices are not written in the file: the engine lists the folder. Its `options`, when it has some, are the kinds the cards are grouped under, never its values. See *Site templates*.
- `hidden` — not shown in UI, neither a field nor a label; value set programmatically

#### How a run's parameters are checked

The form checks each field as it is filled, and the server checks the run's parameters again, by the same rules and with the same sentences, before it plans anything: a request sent by hand, or kept in a browser from an older form, is held to what the form would have sent. It concerns the workflow a person chose; what a workflow hands its sub-workflows is not checked. In order:

1. A name the workflow does not declare is dropped.
2. A parameter left out takes its `default`. A `checkbox` left empty is one left out, so a run only ever reads it as true or false; so is a `select` left empty, unless its list holds an empty choice.
3. Each value is of its field's kind, whether the field shows or not: true or false for a `checkbox`, a text for a `text`, a `textarea` or a `select`, a list of texts, each there once, for a `tag-select`, a number for a `number`, the id of a template for a `template`. A choice the file lists in `options` is one of them.
4. A field that shows and reads its list from the project's data (`optionsFrom`) holds what that list offers, narrowed by `filterFrom` and `excludeFrom` as the form narrows it. What the project holds now, the field's own `default`, is a choice too, listed or not. This is asked as a run starts, for its plan and its first phase: a later phase and a run taken up again read a project the run has changed, and the commands read it as it is.
5. A field that shows keeps to `required` and to its `validation`. A text that holds two opening braces side by side is refused: the run would read it as a placeholder of the file. A field that does not show keeps the value it was sent, and such a text there is emptied.

A visibility condition is read by the browser as JavaScript and by the server through a small reader of what the *Condition Syntax* table lists, its parts joined by the reader of every other condition. A condition neither can read shows its field, which is then checked: write only what the table lists.

**Default values from data**: `default` accepts either a literal value or a template string referencing fetched `dataRequirements`. For example:

```json
{
    "id": "languages",
    "type": "tag-select",
    "default": "{{data.langData.languages}}"
}
```

`WorkflowManager` resolves the template against the fetched data before serving the spec to the UI, so the parameter initializes with live system state. Use this to make workflows context-aware — e.g. preselect the project's current languages, current default route, current theme — instead of static seeds.

**Static options:**
```json
"options": [
    { "value": "en", "label": "English" },
    { "value": "fr", "labelKey": "specs.params.french" }
]
```
Each option has `value` and either `label` (direct text) or `labelKey` (translation key).

**Dynamic options via `optionsFrom`:**
Populates a `select` from data fetched by `dataRequirements`.

```json
"optionsFrom": "routes"
```
Shorthand — uses the data array directly as values.

```json
"optionsFrom": {
    "data": "routes",
    "value": "path",
    "label": "title",
    "prepend": [{ "value": "", "label": "None" }],
    "filterFrom": "languages"
}
```
Full form — `data` references a `dataRequirements` ID, `value`/`label` pick fields from each item, `prepend` adds fixed options at the top. `also` names a second `dataRequirements` ID, whose options come after, those not offered yet: Setup Languages and the two Create Websites offer the project's own languages so, one the installation's list no longer holds included.

Data that is a map rather than a list gives one option per entry, its key the value and its value the label (`value` / `label` are not read): Translate Site's two fields read `getLangList`'s `language_names` so, showing each language's name and sending its code.

`filterFrom` cascades the resolved options from another parameter's value: the option list is restricted to entries whose `value` appears in the referenced parameter's current selection. The cascade only applies when the referenced parameter is currently visible (its own `condition` is truthy) AND has a non-empty value — otherwise the full list is used. The auto-correct rule: when the cascade narrows the option set and the dependent's current value is no longer valid, the dependent flips to the first available option.

Example: setup-languages's `defaultLanguage` uses `filterFrom: "languages"`. With **Several languages** unticked, Languages is hidden, so the cascade is skipped and Default language shows all 230 languages. Tick it and pick `[en, fr]` in Languages, and Default language re-renders with just English + Français.

`excludeFrom` names another parameter whose current value — or values, for a list — is left out of the options, read as `filterFrom` reads its parameter (only while that one is visible and has a value), drawn again on the same changes and with the same auto-correct. Translate Site's *Language to write* has `"excludeFrom": "from"`, so it never offers the *Translate from* language.

`"named": "language"` in `optionsFrom` says each option's value is a language code: the option also carries that language's name in the panel's language, from the browser's own names, left out when the browser has none or when it is the label already. A `tag-select`'s row reads *Nederlands (Dutch)*, a searchable `select` shows the name as the item's line, and the field's search finds either, so *Dutch* or *néerlandais* finds the language listed as Nederlands. `language` is its one value; the language fields of `setup-languages`, the two Create Websites and `start-from-template` say it.

`"searchable": true` beside the `type` of a `select` or a `tag-select` gives its list a search that matches an option's name and its value: the `select` becomes a dropdown you type in, the `tag-select` gets a search field above its checkboxes that hides the options that do not match but never one already ticked. On any other type it is ignored.

`"attachStarred": true` on a `checkbox` whose prompt sends the starred media files (Create Website's *Include my starred files*): ticked, the panel lists the project's starred pictures beside the workflow's own prompt, each with its thumbnail and a download, for the person to attach to their AI chat. A prompt sent through an AI connection carries no picture, and the panel says so in their place. On any other type it is ignored.

**Conditional visibility:** `"condition": "multilingual === true"` — references another parameter's ID (not prefixed with `param.`).

**Fields that follow a picked template.** Beside a `template` parameter:
- a condition reads the template picked as `chosen.<the parameter's id>`, which is empty until one is picked: `"condition": "chosen.template && chosen.template.dark === true"`. It holds the template's `languages` and `dark`.
- `filterFrom` may name the `template` parameter: the options are then limited to the picked template's languages. `filterFrom` also takes a list of parameters, each narrowing the options in turn: `"filterFrom": ["template", "languages"]`.
- when a template is picked, a `tag-select` its languages filter starts with all of them ticked, or, where `templateLanguageDefaults` names it, with those the project has too.

#### `dataRequirements` (array)
System data fetched before execution via `CommandRunner`:

```json
{
    "id": "routes",                       // becomes {{data.routes}} or forEach source
    "command": "getRoutes",               // API command name
    "extract": "data.flat_routes",        // optional: extract nested path from response
    "params": {},                         // optional: command params
    "urlParams": ["addRoute"],            // optional: what the command reads from its address, in order
    "condition": "multilingual === true", // optional: skip if condition is false
    "mayBeMissing": true                  // optional: what it reads may not exist yet
}
```

The `extract` field navigates into the API response. Without it, the full `response.data` is stored. What a command reads from its address goes in `urlParams`, in its order (`["component", "lang-switch"]` for `getStructure`), never in `params`: the reverse of a step, which puts everything in `params`.

**A reading that is refused stops the run.** Nothing is planned and no prompt is written from data that could not be read: what is refused would read as what is not there, and a run would add a page again, or leave what it came to delete. It holds for each reading of a phase whose `condition` holds. The person reads the reading's `id`, what it asked and the command's reason, in the words that command gives them: *switchNow (getStructure/component/lang-switch): Invalid JSON in structure file: Syntax error*. Met when the run reaches a later phase, a refusal stops it there: what ran stays done, and the rest is kept. Whoever adds a workflow file to `core/` says with two words when a reading is not needed:

- `condition`: the run does not need it with these parameters, so it is not read.
- `mayBeMissing: true`: what it asks for may not exist yet. Its command's `404`, that the thing is not there, then reads as nothing, and the steps see to the rest: a step with `"condition": "!data.switchNow"` runs only when there was nothing. *Update Language Switch* reads the switch, and writes the first one on a project that has none. Any other refusal still stops the run: a switch that is there and cannot be read is not written over, and a command beyond your role is no missing thing.

#### `staticData` (object)
Hardcoded data that the steps and the sub-workflows' entries read as `data.*`. A `dataRequirements` entry of the same name takes its place. A Markdown prompt does not see it:

```json
"staticData": {
    "assetCategories": ["images", "font", "audio", "videos"]
}
```

#### `relatedCommands` (array of strings)
List of API command names. An entry may instead be a command with a condition, read as a data requirement's
condition is (parameter ids, no `param.` prefix):

```json
"relatedCommands": ["editStructure", "editStyles", { "command": "uploadMedia", "condition": "aiPictures === true" }]
```

Such a command counts for who sees the workflow whatever the run's options, but only a run whose options meet
its condition has a prompt that teaches it and an answer that may send it: with the condition unmet, its help is
not in the prompt and an answer's step sending it is left out. The list is used for three things:

1. **Deciding who is offered the workflow.** The panel offers it to whoever's role
   grants every command in `relatedCommands` and every command named by a `steps`
   entry, its sub-workflows' included. Anyone else sees it greyed, and only with
   **Show workflows my role can't run** ticked. This is a filter, not the
   enforcement: each command is authorized again when it actually runs, once by
   the workflow engine for a data requirement and once by the Management API for
   a step. A workflow that slips through the filter still fails at the refused
   command.
2. **Building command documentation into the prompt** — `{{> command.X}}`,
   `{{> command.$relatedCommands}}` and the `{{#each commands}}` context all draw
   on help data fetched for these names.
3. **Bounding an AI answer** — an answer runs only the commands named here, unless
   `answerRules` says otherwise. A command it does not name is left out, and the
   panel says so before anything runs.

#### `promptTemplate` (string)
Filename of the markdown template (e.g., `"create-website.md"`). Loaded from the same folder as the JSON spec.

#### `answerRules` (object)
What an AI answer of this workflow may run, beyond its `relatedCommands`. `WorkflowManager::answerSteps()` reads
them each time an answer comes back: a step they refuse never becomes a step, and the answer's status line in the
panel names it. Each is optional.

| Rule | What it does | Example |
|------|--------------|---------|
| `anyCommand` | The answer may send any command, each still passing the user's role. For a workflow whose purpose is any command. | `run-batch` |
| `selectorStarts` | Where a step names a `selector`, every selector of its list begins with one of these, as a whole name: `#a b` begins with `#a`, `#a-b` does not. A `+` or `~` straight after the start's own part is refused, as it selects what follows the element, not what is inside it; one deeper in is not. A selector with an escape or a comment is refused, as a browser reads it otherwise than its text. | `["#qs-consent-banner", "#qs-consent-popup"]` |
| `forbiddenProperties` | A step whose `styles` declare one of these is left out, whatever the case of its name. An object's values are read as declarations too, and a property name with anything but letters, digits, `-` and `_` (an escape, say) is refused, as a browser could read it as one of these. | `["display", "position"]` |

#### `steps` (array)
For manual workflows. A step names its command and puts every argument in `params`, including arguments the command reads from its path. The server takes the method, path parameter order and encoding from the command's `help` entry. It ignores top-level `method`, `pathParams` and `urlParams` on authored steps and AI answers. The runner encodes the path values as the command console does, then sends the remaining arguments in the query for `GET` or the JSON body for other methods. A path value that is one dot or two dots, or holds one of them between slashes, is refused before anything is sent, and the step fails with the reason: a browser takes such a part out of an address, so the request would name another command. A resumed run refreshes its request shape from the server.

Each step:

```json
{
    "command": "deleteRoute",
    "comment": "Remove all non-home routes", // optional, ignored during execution
    "params": {
        "route": "{{$value}}"             // resolved from context
    },
    "condition": "param.keepAssets !== true",
    "forEach": "routes",                  // iterate over data requirement
    "filter": "{{$value}} !== 'home'",    // filter items
    "abortOnFail": false,                 // continue on error
    "retryOn": [409],                     // retry on these status codes
    "maxRetries": 2,
    "retryDelayMs": 500
}
```

**A part of `params` kept only on a condition.** An object anywhere inside `params` that carries `$if` is kept, without that key, when its condition holds, and left out when it does not. The condition is read as a step's `condition`. A structure can hold a node for one choice only:

```json
{ "$if": "param.darkMode === true", "component": "theme-switch", "data": {} }
```

**What a placeholder in `params` becomes.** A `{{path}}` reads the run: `param.x`, `data.x`, a data requirement's id, a loop's `$value`, `$key` or `$item`, and a filter after `|`. A whole value takes what the path holds (a list stays a list); inside a longer text it is written in. One that nothing answers becomes empty. Five kinds are left as written for the reader that fills them later: a system placeholder (`{{__current_page;lang=en}}`, gotcha 7), a request-time one (`{{param:NAME}}`, `{{resolved:NAME}}`) and a page repeat's row (`{{row:ALIAS.value}}`), filled when the page is served; a starting word, filled in the step's language (gotcha 11); and a component's slot, below.

**A step that writes into a component keeps the component's slots.** In a step whose `type` is `component` (an `editStructure` of a component, an `addNode` or an `addComponentToNode` into one), a placeholder of a slot's shape — `{{name}}` or `{{$name}}`, the name letters, digits, `_` and `-` — is that component's slot. It stays as written, as a whole value or inside a text, and is filled where a page calls the component, from the call's `data`. The step's `type` and `name`, which name the component, resolve as in any step, and so does every other placeholder: a dotted path, a filter, a starting word. Where a loop gives them, `{{$value}}`, `{{$key}}` and `{{$item}}` are the loop's. So inside a component's step the run's data is read by a dotted path (`{{data.langData.languages}}`, `{{param.language}}`), never by a bare data requirement id, which has a slot's shape:

```json
{
    "command": "editStructure",
    "params": {
        "type": "component",
        "name": "card",
        "structure": {
            "tag": "figure",
            "params": { "class": "card {{tone}}", "data-language": "{{param.language}}" },
            "children": [
                { "tag": "img", "params": { "src": "{{picture}}", "alt": "{{alt}}" } },
                { "tag": "figcaption", "children": [{ "textKey": "{{title}}" }] }
            ]
        }
    }
}
```

writes `{{tone}}`, `{{picture}}`, `{{alt}}` and `{{title}}` as they are, and `data-language` in the run's language.

A step that fails is counted and the run carries on, unless it sets `abortOnFail: true`: the run then stops at that step — the later steps and phases do not run, and the rest is kept for later. `retryOn` lists the HTTP statuses that send the step again, up to `maxRetries` times (1 to 10), `retryDelayMs` apart (100 to 30000); left out or outside those limits, they are 3 and 1000. A command the write rate refuses has not failed: the run waits for the limit to free, or stops and keeps the rest ([ADMIN_PANEL.md §8.12](ADMIN_PANEL.md), *The write rate*).

**What a run warns about.** Before a step runs, the panel says what it deletes or changes, read from the step itself (`WorkflowManager::stepEffect()`): a read and a command that adds something are never warned; a step deletes when its command's name begins with delete, remove, clear, reset or purge, when its help marks it destructive, or when it deletes a node; any other write to the site's content changes it. There is nothing to declare: a new deleting step is warned as one. A step whose help marks it destructive and that deletes nothing stops a run the same way and says what it does (`restoreBackup`: it puts a backup back, over the project's current state).

**Filter operators**:
- `===`, `!==`, `==`, `!=` — equality comparison on the forEach `$value` / `$value.field` / `$key`. Right side accepts literals, `{{$value}}` placeholders, or `{{path}}` references resolved against the context.
- `in`, `not_in` — membership check against an array. Left is a value, right is an array reference (typically `{{data.X}}` or `{{param.X}}`). The right side must resolve to an array; otherwise `in` returns false and `not_in` returns true (matches the intuitive read of an empty list).
- Several comparisons join with `&&`, `||` and parentheses, as in every condition (*Condition Syntax*).

The `in` / `not_in` operators are the foundation of diff-style workflows. For example, a "remove only the languages the user un-picked" step in setup-languages:

```json
{
    "forEach": "data.langData.languages",
    "filter": "{{$value}} not_in {{param.languages}}",
    "command": "deleteLang",
    "params": { "code": "{{$value}}" }
}
```

Paired with the symmetric `not_in` step against `param.languages` filtered by `data.langData.languages`, this lets a workflow synchronise the project state with the user's selection — only adding new items and only deleting absent ones, leaving the rest untouched.

#### `templateLanguageDefaults` (object)

Names the template picker (`picker`), a data requirement that extracts the
`getLangList` data (`data`), the checkbox for several languages (`multilingual`),
the language tag selector (`languages`), and the required main language select
(`main`). Filter both language fields by the template and filter the main
language by the visible list of chosen languages. Each template choice selects
the overlap with the project. The project default is preferred when supported.
If there is no overlap, the main language starts empty and the panel asks for a choice.

#### `checkPageTitles` (boolean)

When true, the panel checks the project's current languages after a completed
run and names any missing page titles.

#### `simplerSitePictureOptions` (array)

Names two picture checkbox parameters. When both are unticked, the panel shows
the simpler-site hint next to the second checkbox.

#### `stepsFrom` (string)
The id of one of the workflow's parameters, of type `template`. The workflow's steps are then the picked template's, and the template's `data` is the run's static data; the workflow's own `steps` stays empty. A run with no template picked has no phase. A run that names something that is no template is refused whole: none of its phases is resolved, the workflows before its steps included. A workflow with `stepsFrom` has no `promptTemplate`. See *Site templates*.

#### `preWorkflows` / `postWorkflows` (array)
Sub-workflows to run before/after. Can be a simple string ID or an object with `id`, `params`, `condition`, `forEach` with its `filter` and `label`, and `request`. Each one runs as a phase of its own (one per item with `forEach`), and may be an AI workflow (see *Sub-Workflows*).

---

## Markdown Template Reference

Templates are processed by `WorkflowManager::renderPrompt()` through a **7-pass rendering engine**.

### Pass 0: Pin/Warning Auto-Injection

If the workflow JSON declares `pins: [...]` or `warnings: [...]`, the renderer prepends:

```markdown
## Pins

{{> pin.lang-switch}}

## Warnings

{{> warning.json-only}}

---
```

at the top of the template before any other pass. Each ID maps to a file under `<secure>/admin/workflows/pins/` or `<secure>/admin/workflows/warnings/`. Set `meta.suppressPinsHeader: true` to opt out (rare).

### Pass 0.5: Partials — `{{> name}}`

Reusable prompt blocks. Resolved BEFORE conditionals/loops, so an inlined block is itself a first-class template fragment (its `{{#if}}`, `{{param.x}}`, etc. all run normally).

| Form | Resolves to |
|---|---|
| `{{> blockname}}` | `<secure>/admin/workflows/blocks/blockname.md` |
| `{{> pin.X}}` | `<secure>/admin/workflows/pins/X.md` |
| `{{> warning.X}}` | `<secure>/admin/workflows/warnings/X.md` |
| `{{> example.X}}` | `<secure>/admin/workflows/examples/X.md` |
| `{{> command.X}}` | `formatCommandFull(X, helpCache[X])` — inline command docs |
| `{{> command.$relatedCommands}}` | One `formatCommandFull` per item in the workflow's `relatedCommands` list, joined by `---` |

Recursion is depth-limited (max 5 levels). Cycles are detected and broken. Missing or mistyped partials are LEFT INTACT in the rendered prompt — you see `{{> yourtypo}}` in the output rather than a silent gap — and a line is written to the server's PHP error log.

**`relatedCommands` decides who sees the workflow; `{{> command.X}}` decides what the prompt says.** Keep a command listed in `relatedCommands` even when you reference it only through a partial — otherwise the prompt teaches a command that the answer may not send, and the workflow is offered to people whose role cannot run it.

### Pass 1: Conditionals — `{{#if}}`

```markdown
{{#if param.multilingual === true}}
Content shown only for multilingual workflows.
{{else}}
Content shown for single-language workflows.
{{/if}}
```

**Supported in conditions:**
- `param.xxx` — user parameter values
- `data.xxx` — fetched data values
- Bare references — checked in fetchedData, then userParams
- Operators: `===`, `==`, `!==`, `!=`, `>`, `>=`, `<`, `<=`
- Negation: `{{#if !param.skipStyles}}`
- Boolean normalization: `"true"`, `"on"`, `"1"` → `true`

- Several of them: `&&`, `||` and parentheses, read as in every condition (*Condition Syntax*)

### Pass 2: Loops — `{{#each}}`

```markdown
{{#each data.languages}}
- {{@key}}: {{this}}
{{/each}}
```

**Loop sources:**
- `data.xxx` — any data from `dataRequirements`
- Bare names — checked in `fetchedData`
- `commands` — each command the workflow's `relatedCommands` lists, keyed by its name, its `help` entry as the value

**Loop variables:**
- `{{@key}}` — current key (index for arrays, key for objects)
- `{{this}}` — current value (formatted)
- `{{this.field}}` — access object property

A command's documentation is written with the partial form (*Pass 0.5*), not with a loop:

```markdown
{{> command.$relatedCommands}}
```

or for inline insertion of a single command's docs interleaved with prose:

```markdown
First, add a route:

{{> command.addRoute}}

Then wire styles:

{{> command.editStyles}}
```

The partial form routes to `formatCommandFull()`, which writes the description, the method, the parameters with their types and whether each is required, always or in some cases, and one fenced example: the first `example_*` of the command's help, as `{"command": …, "params": …}` when its line shows a request's body, the shape an answer uses, and as the line itself when it shows none. The answer `help` expects of each example (`[HTTP 200 operation.success]`) is left out of a prompt, here as in a `help` entry written by `{{json}}`.

### Pass 3: JSON Export — `{{json}}`

```markdown
```json
{{json rootVariables}}
```⁠
```

Outputs `json_encode($fetchedData[key], JSON_PRETTY_PRINT)`. Useful for showing current system state to the AI.

### Pass 4: Data References — `{{data.xxx}}`

```markdown
Default language: {{data.langData.default_language}}
```

Accesses `$fetchedData['langData']['default_language']`: a data requirement's id, alone or with one field under it. A longer path stays in the prompt as written; for a deeper value, name it in the requirement's `extract`. (An `{{#if}}`, and a step's placeholders and conditions, read any depth.)

### Pass 5: Parameter References — `{{param.xxx}}`

```markdown
Languages requested: {{param.languages}}
Pages to create: {{param.pages}}
```

Direct substitution from user input.

### Pass 6: Helpers — `{{helpers.xxx}}`

```markdown
Generated on: {{helpers.date}}
```

Available helpers:
- `{{helpers.date}}` — `Y-m-d`
- `{{helpers.datetime}}` — `Y-m-d H:i:s`
- `{{helpers.timestamp}}` — Unix timestamp

### Pass 7: Bare References — `{{xxx}}`

```markdown
{{rootVariables}}
```

Fallback: checks `$fetchedData[key]`. Unknown placeholders are left as-is.

### Template Writing Tips

1. **Start with output rules** — tell the AI to output JSON only, no explanations
2. **Show the expected format** — `[{ "command": "...", "params": {...} }]`
3. **Use conditionals** for branches (multilingual vs single-language)
4. **Include current state** via `{{json dataId}}` so the AI knows what exists
5. **Show command docs** via `{{> command.$relatedCommands}}`
6. **Be explicit about order** — AI needs to know command dependency order
7. **Add examples** — a concrete JSON example shows the AI the form you expect

---

## Execution Flow

### AI Workflow Execution (in `preview/preview-ai-tools.js`)

```
1. User fills the parameter form, and a Your prompt per AI phase (one for every phase that takes its parent's)
2. Click the primary action button
3. POST /admin/api/p/<projectId>/workflow-generate-steps  { workflowId, params }
   → the run's phases (getWorkflowPhases()), each resolved against the project as it is
4. Each pre-workflow phase runs, resolved again when reached, a review between
5. The same request with { phase, prompt: true } for the AI phase
   → WorkflowManager.renderPrompt(): the markdown, built from the project as the
     pre-workflows left it
6. Prompt goes to the AI — browser-direct via QSAiCall when a BYOK
   connection is configured, otherwise copied out and pasted back
7. Client validates the JSON response structure
8. The same request with { phase, answer } reads the commands back, with what each
   deletes or changes and, in "refused", what the workflow does not allow; each kept
   command is sent with its declared method to /management/p/<projectId>/{command} in turn, results shown
   per-row in the Batch panel
9. Each post-workflow phase runs
```

**A picture brought in by its link.** `uploadMedia` names the file it stores itself (after a redirect, with `_1`, `_2`
when the name is taken), so a step cannot know that name beforehand. In any run, once an `uploadMedia` step with a
`url` succeeds, the runner writes the stored path it answers wherever that link stands as a whole address in the
steps still to run: an attribute, a `srcset`'s files, a stylesheet's `url(…)`, a longer address that merely starts
with it left alone, and the `url` of an `uploadMedia` step left as it is. The Batch's rows show the stored path from
then on, and a stopped run's kept steps carry it.

**Pictures from outside the site.** When a run ends, finished or stopped, the panel lists every picture address its
steps placed outside the site, whatever the reason (a download that failed, a use before its upload, an address with
no upload): an image's or a source's `src` and `srcset`, a video's `poster`, a `url(…)` in a style attribute or a
stylesheet command, and any link an upload of the run named, wherever it still stands. Each is "not one of your
assets: replace it, or it may disappear." A run with none shows no list.

### Manual Workflow Execution

```
1. User fills parameter form
2. POST /admin/api/p/<projectId>/workflow-generate-steps  { workflowId, params }
   → the phases (getWorkflowPhases()), each with its steps resolved against the
     project as it is now
3. The phases and their steps shown in the Batch panel
4. User clicks "Run"
5. Each phase is resolved again when the run reaches it
   ({ workflowId, params, phase }), then its steps are sent one by one to the
   Management API using their declared methods; between two phases, a review (unless Run without stopping)
```

### Step Generation Pipeline (one phase)

```
1. Merge staticData into fetchedData
2. Build context: { param, data }
3. For each main step:
   a. Evaluate condition → skip if false
   b. If forEach: expand into N steps (one per item)
      - Apply filter if present
      - Create item context with $key, $value, $item
   c. Resolve params: {{param.x}}, {{data.x}}, {{$value}}, etc. (a step of type
      component keeps its component's slots; see steps)
   d. Resolve $each loops in params (for generating arrays)
   e. Fill starting words in the step's language
4. Return the phase's resolved commands
```

---

## Condition Syntax

**Joining conditions is the same everywhere.** `&&` binds tighter than `||`, parentheses group, and `!` before a parenthesis turns its group round: `param.all === true || param.pages === true && param.texts === true` holds when `param.all` is true, whatever the two others are. A sign inside a text in quotes or inside `{{…}}` is part of it, and joins nothing. A part is read only when those before it leave the answer open.

What one part can say depends on where the condition is:

| Context | `!` before one part | Comparison ops | Supported paths |
|---------|-----|----------------|-----------------|
| Step conditions, a sub-workflow's condition, `$if` | ✅ | `=== == !== != > >= < <=` | `param.x`, `data.x` |
| Data requirement conditions, `relatedCommands` conditions | ✅ | `=== == !== != > >= < <=` | Direct param names |
| Template `{{#if}}` | ✅ | `=== == !== != > >= < <=` | `param.x`, `data.x`, bare |
| Parameter visibility | ✅ | `=== !== > >= < <=` | Direct param IDs, `param.x`, `chosen.x` (the template picked in the field `x`), `.length`, `.indexOf(…)` |
| forEach filter | ❌ | `=== == !== !=`, `in`, `not_in` | `$key`, `$value`, `$value.field` |

In a step condition and a sub-workflow's condition, the right side of a comparison is a literal (a quoted string, a number, `true`, `false`, `null`) or a `{{path}}`, read from the context as the left side is: `param.defaultLanguage !== {{langData.default_language}}` compares two values. A right side without braces is a literal. A forEach filter reads its right side the same way.

A `*` in a path reads every item of a list: `switchNow.children.*.params.data-lang` is each child's `data-lang`, as a list.

### Value Normalization

Boolean-like strings are automatically normalized:
- `"true"`, `"on"`, `"1"` → `true`
- `"false"`, `"off"`, `"0"` → `false`

That is how the prompt's `{{#if}}` reads a `param.` value and how a data requirement's `condition` reads its parameter. A step condition and a sub-workflow's condition normalize a value read from the context, on either side, from `"true"` / `"1"` and `"false"` / `"0"` only: `"on"` and `"off"` stay text.

### Filter Syntax (step params)

```json
"params": {
    "langName": "{{$value | langname}}"
}
```

Available filters: `uppercase`/`upper`, `lowercase`/`lower`, `ucfirst`/`capitalize`, `ucwords`/`title`, `trim`, `tel` (a phone number as a `tel:` address takes it: its digits and a leading `+`, a `(0)` written after a country code left out), `langname`/`language`

---

## Known Patterns & Gotchas

### 1. `&&` binds tighter than `||`
`a || b && c` is `a`, or both `b` and `c`. Write `(a || b) && c` for the other reading.

### 2. `dataRequirements` conditions use bare param names
In `dataRequirements`, write `"condition": "multilingual === true"` (not `param.multilingual`).

### 3. Step conditions use prefixed paths
In `steps`, write `"condition": "param.keepAssets !== true"` (with `param.` prefix).

### 4. `extract` navigates the API response
`"extract": "data.flat_routes"` means: take `response.data.flat_routes`. Without extract, you get the full `response.data`.

### 5. `forEach` source paths
`"forEach": "routes"` looks in `fetchedData['routes']`. For nested: `"forEach": "assetsData.images"`.

### 6. Sub-workflow params are resolved from parent context
`"params": { "languages": "{{param.languages}}" }` forwards the parent's `languages` parameter to the sub-workflow.

### 7. System placeholders (`{{__xxx}}`)
Placeholders starting with `__` (like `{{__current_page;lang=en}}`) are preserved through step resolution — they're filled when the page is served, not by WorkflowManager. So are the request-time ones, `{{param:NAME}}` (the address's values) and `{{resolved:NAME}}` (what a route's resolver fetched); `{{param.x}}`, with a dot, is the run's own parameter. A component's slots are kept too, in a step that writes into a component (see *`steps`*).

#### Page repeat placeholders

A workflow preserves row placeholders in a page structure, including component placement data. Write a binding in the form its final text, attribute or enum choice accepts. The page's repeat supplies the value when the component is drawn.

### 8. `$each` in step params — late resolution for arrays
```json
"params": {
    "translations": {
        "$each": "{{param.languages}}",
        "$item": {
            "lang": "{{$value}}",
            "keys": { "page.titles.home": "Home" }
        }
    }
}
```
This generates an array of translation objects, one per language.

### 9. Naming convention
- **Meta section:** `name`/`description` (direct strings) for a workflow of your own; the shipped ones use `titleKey`/`descriptionKey` (translation keys). Where a file holds both a `name` and a `titleKey`, the `name` is shown.
- **Parameters:** Use `label` (direct text) OR `labelKey` (translation key). Non-hidden parameters must have one or the other. `labelKey` is resolved through the admin locale files, then returned as-is.

### 10. When a spec is checked, and when it is not
Loading a spec does **not** validate it. `loadWorkflow()` only requires the file
to be valid JSON carrying an `id`, so a spec with a broken shape still appears in
the workflow list and still looks runnable.

The check happens when the runner asks for the rendered prompt, so a manual
workflow, which has none, is never checked. That request
refuses an invalid spec outright, answering `500` with the error list rather than
rendering half a prompt. `WorkflowManager::validateWorkflow()` checks:
- Required fields: `id`, `version`, `meta`
- Meta must have `titleKey` or `name`, and `category`
- `category` must be a text that is not blank; any name passes
- Parameters need `id` and `type`
- Data requirements need `id` and `command`
- Must have either `steps` or `promptTemplate`

It is a **shape** check and nothing more. It does not confirm that a command you
named exists, that a `dataRequirements` id you referenced is the one your template
reads, or that a partial you wrote resolves to a file. Those surface when you run
the workflow — see *Adding a workflow*.

### 11. Starting words (`{{startingWord:<key>}}`)
A step's parameter may hold `{{startingWord:<key>}}`: QuickSite's own word `<key>`
from its word files (`<secure>/src/translations/<lang>.json`), in the step's
language. That is the step's own `language` parameter as its other placeholders
resolved it (a loop's `{{$value}}`, a fetched default language), and the project's
default language when the step names none or names `default`. A language with no
word file of its own takes its base language's word, else English. The word's
`{{name}}` markers are left as written, and a key no word file holds stays as
written, where the result shows it. *Fresh Start* writes a site's name, its tab
titles and its 404 page's words this way, and *Theme Switch Button* the switch's
name and first label, each in every language of the site.

### Page repeat placeholders

A workflow writing a page structure keeps `{{row:ALIAS.value}}`, `{{row:ALIAS.key}}` and `{{row:ALIAS.position}}` in its step parameters, including placeholders embedded in a longer string. The page renderer fills them when it draws the repeat. The structure command still validates the declaration and its scope.
