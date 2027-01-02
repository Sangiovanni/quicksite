# Your own people in QuickSite

QuickSite keeps accounts of its own. If your people already have one somewhere else (your application, a directory, a company sign-in), QuickSite can ask **your** code who they are and what they may do. This guide shows how to write that code.

You need to know PHP and your own system. You don't need to know QuickSite. These words are enough:

| Word | What it means here |
|---|---|
| **Panel** | QuickSite's own web pages, under `/admin/`. People edit their sites there. Its first page is the Dashboard |
| **Project** | one site made with QuickSite. Each has an id. `quicksite` is the one that comes with every installation |
| **Command** | one action, asked at `/management/`: `getRoutes` lists the pages of a project, `editTitle` changes the title of one. The panel works by sending commands, and any program may send them too |
| **Category** | a family of commands. `content.read` holds those that read a site, `style.write` those that change its look |
| **Engine** | QuickSite's code: everything but yours |
| **User interface** | not a screen. It is the set of PHP interfaces through which the engine asks about people |
| **Implementation** | the object you write, which answers |
| **Agent** | a program, such as an AI assistant, that a person lets work for them |
| **`<secure>`** | the folder named `secure` as shipped, beside `public`. No browser reaches it. An installation may have renamed it: in your code, its path is the constant `SECURE_FOLDER_PATH` |

- [Do you need to write one?](#do-you-need-to-write-one)
- [What you write](#what-you-write)
- [A first one that works](#a-first-one-that-works)
- [Rules for every answer](#rules-for-every-answer)
- [The required questions](#the-required-questions)
- [Where people sign in](#where-people-sign-in)
- [The optional parts](#the-optional-parts): [`UserAccounts`](#useraccounts), [`UserMemberships`](#usermemberships), [`UserStars`](#userstars), [`UserPreferences`](#userpreferences), [`UserStorage`](#userstorage)
- [Programs that work for a person](#programs-that-work-for-a-person)
- [What a request holds](#what-a-request-holds)
- [Cookies](#cookies)
- [What only you can protect](#what-only-you-can-protect)
- [When an answer is wrong](#when-an-answer-is-wrong)
- [When a project or a person goes](#when-a-project-or-a-person-goes)

## Do you need to write one?

| What you want | What to do |
|---|---|
| Accounts kept by QuickSite, with another rule: shorter sessions, open registration | nothing to write: [change a setting](ARCHITECTURE.md#the-shipped-implementation) in `<secure>/user/settings/accounts.php` |
| The same accounts, with other rights for a role | nothing to write: [change what the role grants](ARCHITECTURE.md#roles-and-permissions) in `<secure>/user/settings/roles.php` |
| People who are already known somewhere else | write an implementation |

**Yours replaces the shipped one whole.** Once it is in place, the accounts, the roles and the settings that QuickSite ships are not read any more, even for a question that yours leaves out.

## What you write

One PHP file, `<secure>/user/implementation.php`. It returns one object. At every request the engine loads it, asks it questions, and checks each answer before using it.

Your object implements three interfaces, and as many of the six others as you want. Their namespace is `QuickSite`, and the engine has loaded them already.

| Interface | Its methods | What it answers | Without it |
|---|---|---|---|
| `UserCapabilities` | `contract()`, `offers()` | where people sign in, and what they can do about their account | required |
| `UserRecognition` | `identify()`, `describe()` | who is calling, and the name to show | required |
| `UserAccess` | `projects()`, `selectProject()`, `allowed()`, `projectCreated()`, `projectDeleted()` | which projects are theirs, and what they may do there | required |
| [`UserAccounts`](#useraccounts) | `operation()` | signing in and out from the panel, a password change, the search for a person | people do all that in your system |
| [`UserMemberships`](#usermemberships) | `membership()` | who belongs to a project: roles, invitations | you decide it in your system, and the panel shows no role and no member |
| [`UserStars`](#userstars) | `starProject()`, `stars()` | the projects a person put first | the panel has no stars |
| [`UserPreferences`](#userpreferences) | `setPreference()`, `preferences()` | the menu a person chose, short or full | the panel shows the full menu |
| [`UserStorage`](#userstorage) | `storage()`, `mayGrow()`, `projectHolds()`, `personHolds()` | how much disk space a person may fill | there is no limit |
| [`UserAgentAccess`](#programs-that-work-for-a-person) | `agentAllowed()`, `agentProjects()`, `disconnectAgent()` | programs, such as AI assistants, that work for a person | no program works for anybody |

Their code is in [`<secure>/src/classes/user/`](../secure/src/classes/user/), with a comment on each method.

What the engine asks, for the two commonest requests:

```
somebody opens a page of the panel            somebody sends a command
  contract()   which version you keep           contract()
  offers()     where people sign in             offers()
  identify()   who it is, by a cookie           identify()   who it is, by a token
  projects()   their projects                   allowed()    may they run it, in this project?
  allowed()    every command they may run       … the command runs
  describe()   their name
  … the page is drawn
```

The first three always come in this order. Count on no order for the others, nor on being asked each of them once.

## A first one that works

It knows two people. Sam may change the starter project, and Lea may only read it. A small page stands for your application: it signs people in, and QuickSite does not.

> **For your own computer only.** Whoever opens that page signs in as Sam or Lea, with no password. Try it in a copy of QuickSite, and never put it on a server.

**1. The page that stands for your application.** Save it as `public/lesson.php`.

```php
<?php
// For your own computer only: whoever opens this page signs in as they like.
declare(strict_types=1);

if (!in_array($_SERVER['REMOTE_ADDR'], ['127.0.0.1', '::1'], true)) {
    exit('This page answers this computer alone.');
}

if (in_array($_POST['person'] ?? '', ['person-1', 'person-2'], true)) {
    $folder = dirname(__DIR__) . '/secure/data';
    is_dir($folder) || mkdir($folder);
    $file = $folder . '/lesson-sessions.json';
    $sessions = is_file($file) ? json_decode(file_get_contents($file), true) : [];

    $cookie = bin2hex(random_bytes(32));
    $sessions[hash('sha256', $cookie)] = [
        'person' => $_POST['person'],
        'token' => bin2hex(random_bytes(32)),
        'ends' => time() + 3600,
    ];
    file_put_contents($file, json_encode($sessions), LOCK_EX);

    setcookie('lesson', $cookie, ['path' => '/', 'httponly' => true, 'samesite' => 'Lax']);
    header('Location: /admin/dashboard');
    exit;
}
?>
<!DOCTYPE html>
<title>Your application</title>
<form method="post">
    <button name="person" value="person-1">I am Sam</button>
    <button name="person" value="person-2">I am Lea</button>
</form>
```

**2. The implementation.** Save it as `<secure>/user/implementation.php`, last: it answers every request from the moment it is there.

```php
<?php
// For your own computer only: see public/lesson.php.
declare(strict_types=1);

use QuickSite\{UserCapabilities, UserRecognition, UserAccess, UserRequest};

return new class implements UserCapabilities, UserRecognition, UserAccess
{
    /** Your people. 'may' lists the categories of commands each may run in the project. */
    private const PEOPLE = [
        'person-1' => ['name' => 'Sam', 'may' => ['content.read', 'content.write', 'translation.write', 'style.write']],
        'person-2' => ['name' => 'Lea', 'may' => ['content.read']],
    ];

    /** The session a cookie names, or null when there is none or it has ended. Here you ask your own system. */
    private function session(#[\SensitiveParameter] string $cookie): ?array
    {
        $file = SECURE_FOLDER_PATH . '/data/lesson-sessions.json';
        $sessions = is_file($file) ? json_decode(file_get_contents($file), true) : [];
        $session = $sessions[hash('sha256', $cookie)] ?? null;
        return $session !== null && $session['ends'] > time() ? $session : null;
    }

    public function contract(): int
    {
        return 2;
    }

    public function offers(#[\SensitiveParameter] UserRequest $request): array
    {
        return [
            'sign_in_elsewhere' => '/lesson.php',
            'account_elsewhere' => null,
            'operations' => [],
            'first_run' => false,
            'login_chosen' => false,
        ];
    }

    public function identify(#[\SensitiveParameter] UserRequest $request): array
    {
        $nobody = ['user_id' => null, 'token' => null, 'ends_in' => null, 'cookies' => []];

        $session = $this->session($request->cookies['lesson'] ?? '');
        if ($session === null) {
            return $nobody;
        }
        // A command needs the session's token too: the cookie alone proves nothing there.
        if ($request->surface === 'api' && !hash_equals('Bearer ' . $session['token'], $request->headers['authorization'] ?? '')) {
            return $nobody;
        }
        return [
            'user_id' => $session['person'],
            'token' => $request->surface === 'page' ? $session['token'] : null,
            'ends_in' => $session['ends'] - time(),
            'cookies' => [],
        ];
    }

    public function describe(array $userIds): array
    {
        $known = [];
        foreach ($userIds as $userId) {
            if (isset(self::PEOPLE[$userId])) {
                $known[] = ['user_id' => $userId, 'display_name' => self::PEOPLE[$userId]['name']];
            }
        }
        return $known;
    }

    public function projects(string $userId): array
    {
        return ['projects' => isset(self::PEOPLE[$userId]) ? ['quicksite'] : [], 'selected' => null];
    }

    public function selectProject(string $userId, string $project): void
    {
        // There is one project: nothing to remember.
    }

    public function allowed(string $userId, ?string $project, array $commands): array
    {
        if ($project !== 'quicksite') {
            return [];
        }
        return array_keys(array_intersect($commands, self::PEOPLE[$userId]['may'] ?? []));
    }

    public function projectCreated(string $project, string $userId): void
    {
        throw new LogicException('Nobody makes a project in this lesson.');
    }

    public function projectDeleted(string $project): void
    {
        // Nothing is kept about a project.
    }
};
```

**3. Try it.** From the folder that holds `public` and `secure`, start PHP's own server, then open the address below.

```bash
php -S 127.0.0.1:8080 -t public
```

| What you do | What you should see |
|---|---|
| Open `http://127.0.0.1:8080/admin/dashboard` | your page, with its two buttons: the panel knows nobody yet, and sends people where `offers()` says |
| Press **I am Sam** | the Dashboard, with Sam's name at the top |
| In the same browser, open `http://127.0.0.1:8080/management/p/quicksite/getRoutes` | a refusal, `401`: the browser sent the cookie, and no token |
| In a private window, start again and press **I am Lea** | the Dashboard, with Lea's name. The panel offers her nothing that changes the site |

When you have finished, delete the three files: `public/lesson.php`, `<secure>/user/implementation.php` and `<secure>/data/lesson-sessions.json`.

## Rules for every answer

An answer that breaks one of them is never repaired. The request stops, and PHP's error log says what is wrong ([below](#when-an-answer-is-wrong)).

- **Return a plain PHP array**, with every field the table gives, and no other.
- **A list has the keys 0, 1, 2…** After `array_filter()`, call `array_values()`.
- **A whole number is an `int`**, never a float: `60`, and not `60.0`.
- **Text is a `string`, in UTF-8.** An id made of digits is text too. PHP turns `'42'` into a number when it is an array's key: write `(string) $id` before you return it.
- **A length counts characters,** not bytes. *No space at either end* means no space of any kind.
- **When you can't answer, throw.** The engine stops the request and logs the exception's class, file and line. It leaves the message out, in case it holds a secret.
- **Send nothing yourself.** What you print, a header, a call to `setcookie()` or a PHP session's cookie is dropped. To set a cookie, [ask for it in your answer](#cookies).
- **Answer from what is true now.** The engine may ask the same question twice in one request, after it had to wait for somebody else's change.
- **Answer from the arguments you are given.** Don't make `allowed()` depend on what `identify()` saw: [some requests never ask `identify()`](#identify).
- **Be quick.** The first three questions come with every request. Ask a store on the same machine or the same network, not a slow service.
- **Write your data elsewhere than in `<secure>/user/`**, which is for code: on a Linux server that `setup.sh` has set up, PHP can't write there. `<secure>/data/` is where an implementation writes.

Put your other files in place first, and `implementation.php` last. If it is there and can't be loaded, every request stops: the engine never goes back to the shipped one by itself.

## The required questions

### `contract()`

Return `2`, the version of this contract. With any other number, every request stops.

### `offers()`

It says what this installation offers about accounts. It is asked before `identify()`: nobody is recognized yet.

| Field | Value |
|---|---|
| `sign_in_elsewhere` | the address of your sign-in page, or `null`. The panel sends there whoever is not signed in |
| `account_elsewhere` | the address where a person manages their account with you, or `null`. The panel's *My account* leads there |
| `operations` | the names of what [`operation()`](#useraccounts) does, such as `signOut`. An empty list without `UserAccounts` |
| `first_run` | `false`. It is `true` only while nobody has an account and your `operation()` makes the first one: the panel then shows its setup page and nothing else |
| `login_chosen` | `false`, unless people who register with you choose the name they sign in with. It informs programs; no page of the panel asks for that name |

An address is an `http` or `https` one, or a path that starts with a single `/`. It has 2,048 characters at most, and anything beyond plain address characters is written with percent signs (`%20` for a space).

Don't give `sign_in_elsewhere` and list `signIn` at the same time: it is one or the other.

### `identify()`

It says who sent this request. Return these four fields every time. A fifth, `agent`, is for [the programs that work for a person](#what-you-answer-about-an-agent).

| Field | For somebody | For nobody |
|---|---|---|
| `user_id` | their id: 1 to 255 characters, no control character, no space at either end | `null` |
| `token` | on a page, a secret that belongs to this session (below). Otherwise `null` | `null` |
| `ends_in` | the seconds left before the session ends if they do nothing more, or `null` if you can't tell | `null` |
| `cookies` | the [cookies](#cookies) to set or to clear, or `[]` | the same |

Keep one id for one person for ever: when their name changes, and after they have gone. QuickSite keeps what belongs to a person under their id. Whoever gets the id of somebody else gets their things too.

**There are two kinds of request,** and `$request->surface` says which:

| `surface` | What it is | How to know the person |
|---|---|---|
| `page` | a page opened in a browser: the panel's, or a page of a project | by the cookie of their session |
| `api` | a command, an operation about an account, or what the panel's scripts ask | by a token in the `Authorization` header. The panel's scripts send it with the cookie, and you check both |

**The token links the two.** When somebody opens a page, return a `token`. The engine writes it in the panel's pages, never in a project's, and the panel's scripts send it back with everything they ask, as `Authorization: Bearer <token>`. On `api`, check it.

**On `api`, never recognize somebody by a cookie alone.** A browser may send a cookie with a request that another site's page started. The token can only come from something that has read a page of this session. A header that your proxy adds is no better than a cookie: the proxy adds it to every request of that browser. So there too, ask for the token.

The token must be a secret that nobody can guess, and it must end with the session. Draw it at random when the session begins. If your system makes the sessions and can't be changed, compute it from the cookie's value each time: `hash_hmac('sha256', $cookie, $secret)`. `$secret` is a long random text that you draw once and keep on the server. It has 1 to 8,000 characters: letters, digits and `-._~+/`, with `=` at its end only.

Since the token is written in pages, use nothing that opens something else: not a long-lived key, nor the value that protects your own application's forms.

**Some requests never ask `identify()`.** They come from a pass: a short permission to read the pages of one project, which the engine made for somebody you had recognized. An installation can [give each project a host of its own](ARCHITECTURE.md#previews-on-hosts-of-their-own), where your cookie does not go, and a program [reads pages by a link](#the-pages-a-program-reads). There the engine asks `projects()`, `describe()` and, for a program, `agentProjects()`, with the ids alone. So `projects()` and `agentProjects()` must say by themselves that somebody has no access any more. A pass lasts fifteen minutes as shipped, an hour at most, and never longer than the `ends_in` you gave.

### `describe()`

It is given a list of user ids. Return `{user_id, display_name}` for each one you know, once. Leave out the ids you don't know, and add no other.

A name has 1 to 100 characters, no control character, and no space at either end. It is what other people see, in a project's history for instance. So go on naming somebody who is suspended, and leave out only those who are gone for good.

### `projects()`

Return every project of this person, and the one they chose to edit:

```php
return ['projects' => ['quicksite', 'h4w8tn3ra'], 'selected' => 'quicksite'];
```

An id holds letters, digits and hyphens. One that no longer exists does no harm: the engine leaves it out. `selected` is the last one given to `selectProject()`, or `null`.

For somebody whose account is suspended or closed, return no project. Somebody who has none, and is not suspended, still opens the panel: the Dashboard says that they have no project.

**The engine keeps no list of who has which project: you do.** On an installation that has projects already, each folder of `<secure>/projects/` is one, and nobody sees it until `projects()` names it. If the same people used the shipped accounts before, who had what is in that implementation's own data, and [the snippets they kept for themselves](ARCHITECTURE.md#roles-and-permissions) are under their old ids.

### `selectProject()`

Keep the project a person chose to edit, for the next `projects()`. It is one of theirs: the engine has checked. It gives no right.

### `allowed()`

It is the one question about rights. It is given a person, a project, and commands, each with its category:

```php
['getRoutes' => 'content.read', 'editTitle' => 'content.write', 'editStyles' => 'style.write']
```

Return the names of those this person may run there. In most systems a role gives categories, and the whole answer is `array_keys(array_intersect($commands, $categoriesOfTheirRole))`. You may also give or refuse one command by its name. This one allows everything but to delete the project: `array_keys(array_diff($commands, ['project.delete']))`.

- **Check that the person belongs to the project.** The engine does not look at `projects()` before it asks.
- **With `null` for a project,** the question is about what belongs to none: `createProject` and `importProject`, in the category `projects.create`. To copy a project, a person needs `project.data` in it, and `createProject`.
- **Return no name that you were not given.** That is a wrong answer.
- **Some commands are open to anybody signed in,** such as `listProjects`. You are not asked about them.
- **Your answer counts from the next command.** Somebody who has a page open loses a right as soon as you take it away.

These are the categories. The panel shows each person what their commands allow, and hides the rest.

| Category | What it allows in a project |
|---|---|
| `content.read` | read the site: its pages, texts, styles and files. Anybody who works on a site needs it |
| `config.read` | see which services the site uses, its cookies and its privacy settings, never a key. The roles that QuickSite ships give it to whoever may change the site, and not to whoever only reads it |
| `content.write` | change what is in a page: its elements, its components, its title |
| `translation.write` | change the texts in each language, add a language |
| `route.write` | add and remove pages, and change their addresses |
| `media.write` | add, change and remove pictures and other files |
| `style.write` | change the look: styles, colours, animations |
| `interaction.write` | change what happens on a click, or as a page opens |
| `privacy.manage` | the cookie banner, and the pages about cookies and privacy |
| `resolver.manage` | the data that a page reads on the server |
| `build` | make the site's finished version, download it, delete it |
| `api.manage`, `api.keys`, `oauth.manage` | the services the site calls; their keys; the keys of its visitors' sign-in |
| `project.data` | backups, exports, and copies |
| `history` | read and clear the history of what was done |
| `project.roster`, `project.propose`, `project.members`, `project.settings` | see who is in the project; propose somebody; invite, remove and give roles; say who may ask to join |
| `project.ownership` | rename the project (`renameProject`), and give it to somebody else (`transferOwnership`) |
| `project.delete` | delete it |

`GET /management/help` names the category of every command, and [the roles that QuickSite ships](ARCHITECTURE.md#roles-and-permissions) show which ones go well together.

### `projectCreated()` and `projectDeleted()`

The engine tells you that a project was made, imported or copied, and by whom. Save who owns it. Until you do, nobody sees it. If you throw, the engine removes the new project.

It tells you too that a project is gone. Forget what you know of it. An id you don't know is not an error. If you throw halfway, the engine puts the project back, and somebody will delete it again: so the same call, made twice, must do no harm.

More on both is in [When a project or a person goes](#when-a-project-or-a-person-goes).

## Where people sign in

**In your system.** Give the address in `sign_in_elsewhere`, and don't list `signIn` in `operations`. Whoever is not signed in goes to that address. Your page signs them in, then sends them back to `/admin/dashboard`. `identify()` must then recognize them, which depends on where your system is:

| Your system | What `identify()` reads |
|---|---|
| on the same host, or one whose cookie also reaches the panel's host | that cookie: look its value up in your sessions. Look at its name first: your system may have to [change it](#cookies) |
| a proxy in front of QuickSite, which signs people in | the header it adds. The proxy must remove that header when it comes from a browser, or anybody can write it |
| on another host | a cookie that a small page of yours, on the panel's host, has set. Your system sends the person to that page with a code that works once; the page checks the code with your system, sets the cookie, and sends them on to the Dashboard |

`identify()` is not given the address that was asked. So a code in an address is for a page of your own to read, as in the last row.

Your sign-in page must turn away whoever `identify()` turns away, somebody suspended for instance. If it sends them back to the panel, the panel sends them to it again, without end.

To sign out, people use your system. To have a *Logout* in the panel's menu too, offer `signOut` ([next section](#useraccounts)).

**On the panel's own page.** List `signIn` in `operations`, leave `sign_in_elsewhere` at `null`, and check the name and the password in [`operation()`](#useraccounts).

## The optional parts

Add the interface to your object's `implements` list, then write **all** its methods.

### `UserAccounts`

It answers what a person does about their own account: signing in, signing out, changing a password.

```php
public function operation(string $name, array $fields, ?string $userId, UserRequest $request): array;
```

The names are yours to choose, 1 to 64 letters and digits, a letter first. A program sends `POST /management/account/<name>`, with a JSON object or a form as its body. The panel uses these names, and shows the button or the form of each one only when you list it in `offers()`:

| Name | What the panel then has | The `code` it waits for |
|---|---|---|
| `signIn` | the sign-in form | `account.signed_in`. Set the session's cookie in the answer |
| `signOut` | *Logout* in the menu. It then leads to the sign-in page, yours if you gave one | any success. Clear the session's cookie in the answer |
| `signOutEverywhere` | the same, for every session | any success |
| `register` | the page that makes an account. It sends `display_name` and `password` | `account.registered` |
| `setupKey` and `firstRun` | the setup page, while `first_run` is `true`, listed or not | `account.setup_key_written` and `account.created` |
| `listSessions`, `changePassword`, `deleteAccount` | the parts of *My account* | any success |
| `findPeople` | the search for somebody to invite | any success |
| `listContacts`, `addContact`, `removeContact` | the people one works with, the three together | any success |
| `listAgentTokens` and eight others | [*Agent access*](#the-panels-own-page-for-programs) | any success |

The fields and the answer of each are in [COMMAND_API.md](COMMAND_API.md#with-the-shipped-implementation): give the same ones, and the panel's pages work. A success is a status from 200 to 299.

This one gives the lesson a *Logout*. Add `UserAccounts` to the `use` line and to the `implements` list, put `'operations' => ['signOut']` in `offers()`, and add the method:

```php
public function operation(string $name, #[\SensitiveParameter] array $fields, ?string $userId, #[\SensitiveParameter] UserRequest $request): array
{
    if ($name !== 'signOut') {
        return ['status' => 404, 'code' => 'account.unknown', 'message' => 'There is no such operation here.'];
    }
    if ($userId === null) {
        return ['status' => 401, 'code' => 'access.not_recognized', 'message' => 'Nobody is signed in.'];
    }
    $file = SECURE_FOLDER_PATH . '/data/lesson-sessions.json';
    $sessions = json_decode(file_get_contents($file), true);
    unset($sessions[hash('sha256', $request->cookies['lesson'])]);
    file_put_contents($file, json_encode($sessions), LOCK_EX);

    return [
        'status' => 200,
        'code' => 'account.signed_out',
        'message' => 'You are signed out.',
        'cookies' => [['name' => 'lesson', 'value' => '', 'max_age' => 0]],
    ];
}
```

In this lesson, two requests at the same moment can undo each other's change: each reads the file, then writes it whole, and `LOCK_EX` protects the writing alone. In your own system, use a transaction, or hold one lock from the reading to the writing.

**The answer,** a success or a refusal:

| Field | Value |
|---|---|
| `status` | the HTTP status: 200 to 299 but 204 and 205, or 400 to 599. There is no redirect |
| `code` | two words joined by a dot, such as `account.signed_in`: small letters, digits and underscores, each word starting with a letter |
| `message` | a sentence, never empty. The panel shows it when it has no words of its own for the code |
| `data`, optional | an array with named keys. The caller reads it, the engine does not |
| `errors`, optional | a list of `{field, code, message}`, one for each field that is wrong |
| `cookies`, optional | the [cookies](#cookies) to set or to clear |
| `retry_after`, optional | the seconds to wait before trying again, from 1 |

**What you check yourself:**

- **Every name.** You are also asked about names you don't list, and about names nobody has: answer `404`, as above.
- **Who calls.** `$userId` is the person `identify()` recognized, or `null` for nobody. Never read an id from `$fields` as the caller's.
- **Every field.** The engine checks none. A value from a form is text, and an object inside a JSON body comes as a PHP object.
- **How often somebody tries.** Nothing but you limits the attempts at a password.

Eight names are the engine's own and never reach you: `whoAmI`, `accountOptions`, `allowance`, `guide`, `selectProject`, `starProject`, `setPreference`, `disconnect`. And no program working for a person reaches `operation()`: the engine refuses it first.

### `UserMemberships`

It lets people manage who belongs to a project from the panel: its pages *Project members* and *My memberships*.

```php
public function membership(string $name, array $fields, string $userId, ?string $project): array;
```

`$name` is a command, such as `inviteMember`. `$userId` is who runs it. Your answer is the command's answer. It has the fields of an operation's answer, without `cookies`.

| The commands | `$project` | What you check |
|---|---|---|
| A project's: `listMembers`, `getProjectRoster`, `inviteMember`, `cancelInvitation`, `changeMemberRole`, `removeMember`, `transferOwnership`, `proposeMember`, `approveJoinRequest`, `denyJoinRequest`, `setJoinPolicy` | the project. `allowed()` has said yes for this person there. Its name is in `$fields['project_name']` | the person it is about, and whether the caller may give or take away that role |
| A person's own: `listMyMemberships`, `listMyInvitations`, `listMyProposals`, `acceptInvitation`, `declineInvitation`, `leaveProject`, `requestToJoin`, `withdrawRequest`, `dismissNotice` | `null`. The project is in `$fields['project']`, and may not exist | everything: anybody signed in may run them, and `allowed()` was not asked. Give one answer for a project that does not exist and for one that is not theirs, or they learn which ids exist |
| `deleteProject` | the project about to go | nothing: you are only told, to warn its people. Whatever you answer, it goes. Throwing stops it |

The engine hands you the fields that the command takes, each of its kind, and nothing else. `GET /management/help/<command>` gives them, with a full example of an answer, and needs no sign-in.

The panel reads three of these answers when it draws a page:

| Answer | What it reads in `data` |
|---|---|
| `listMyMemberships`, for **every** page | `memberships`, a list of `{project, role}`; `counts`, with `invitations`, `notices` and `to_decide`. A role is any text of yours, and the panel shows it as you write it. It translates only the six roles that QuickSite ships, such as `editor` |
| `listMembers` or `getProjectRoster` | the lists of people; `roles`, with `grant` and `propose`, the roles this person may give or propose; `join_policy` |

*My memberships* is open to everybody signed in. *Project members* is in the menu of those who may run `getProjectRoster` or `listMembers`. So if people manage the members in your system, give nobody the categories `project.roster`, `project.propose`, `project.members` and `project.settings`, nor the command `transferOwnership`. That page is then offered to nobody.

This one does so. It shows each person their role in the lesson, and nothing that waits for them:

```php
public function membership(string $name, array $fields, string $userId, ?string $project): array
{
    $lists = [
        'listMyMemberships' => [
            'memberships' => [['project' => 'quicksite', 'role' => $userId === 'person-1' ? 'editor' : 'viewer']],
            'counts' => ['invitations' => 0, 'notices' => 0, 'to_decide' => 0],
        ],
        'listMyInvitations' => ['invitations' => [], 'requests' => [], 'notices' => []],
        'listMyProposals' => ['proposals' => []],
    ];
    if (isset($lists[$name])) {
        return ['status' => 200, 'code' => 'operation.success', 'message' => 'Here is your list.', 'data' => $lists[$name]];
    }
    return ['status' => 403, 'code' => 'memberships.elsewhere', 'message' => 'Our directory decides who belongs to a project.'];
}
```

### `UserStars`

It keeps the projects that a person wants first in their lists.

```php
public function starProject(string $userId, string $project, bool $starred): void;
public function stars(string $userId): array;
```

`starProject()` adds a star, or takes it back. Doing it twice changes nothing. `stars()` returns the ids:

```php
return ['quicksite'];
```

A project that is gone, or is not theirs any more, does no harm there. A star gives no right.

### `UserPreferences`

It keeps what a person chose of the panel itself.

```php
public function setPreference(string $userId, string $name, string $value): void;
public function preferences(string $userId): array;
```

There is one preference, `menu_mode`, whose value is `simple` or `advanced`. Keep any name and value you are given: the engine has checked them. `preferences()` returns them all, each name once, or `[]` for somebody who chose nothing:

```php
return [['name' => 'menu_mode', 'value' => 'simple']];
```

### `UserStorage`

It limits the disk space a person may fill. The engine measures, and you decide who is charged and how much they may have.

```php
public function storage(string $userId): array;
public function mayGrow(string $userId, ?string $project, int $bytes): array;
public function projectHolds(string $project, int $bytes): void;
public function personHolds(string $userId, int $bytes): void;
```

| Method | When | What to do |
|---|---|---|
| `storage()` | the panel shows a person their space | return their limit, what they use, and the projects charged to them |
| `mayGrow()` | before a write | say whether it may go on. `$bytes` is what it adds. Zero, which a small edit sends, asks only whether the person charged is over their limit already |
| `projectHolds()` | after a write, or a new measure | replace the size you keep for this project. It is the whole size, never a change |
| `personHolds()` | after a person's own snippets have changed: pieces of page they keep for themselves, outside every project | the same, for that person |

You don't have to keep these sizes: two functions of the engine answer them when you ask. This one does so, and gives each person 50 MB. Sam is charged for the project:

```php
private const LIMIT = 50_000_000;

private function used(string $userId): int
{
    require_once SECURE_FOLDER_PATH . '/src/functions/spaceUsage.php';
    $own = qs_personal_snippets_space($userId) ?? 0;
    return $userId === 'person-1' ? $own + qs_project_size('quicksite') : $own;
}

public function storage(string $userId): array
{
    return [
        'total' => self::LIMIT,
        'used' => [['label' => 'QuickSite', 'amount' => $this->used($userId)]],
        'charged' => $userId === 'person-1' ? ['quicksite'] : [],
    ];
}

public function mayGrow(string $userId, ?string $project, int $bytes): array
{
    $charged = $project === 'quicksite' ? 'person-1' : $userId;
    return ['allowed' => $this->used($charged) + $bytes <= self::LIMIT, 'figure' => null];
}

public function projectHolds(string $project, int $bytes): void
{
    // Nothing to keep: the size is asked each time.
}

public function personHolds(string $userId, int $bytes): void
{
    // The same.
}
```

- **`total`** is a number of bytes, or `null` for no limit.
- **`used`** has one entry for each application that counts against that limit, QuickSite's first. It is never empty. A label has 64 characters at most.
- **In `mayGrow()`, `$userId` is who writes,** not always who is charged. With `null` for a project, the bytes are the writer's own: their snippets, or a project they are about to make.
- **`figure`** is `null`, or `{total, used}` of the person charged, to tell the writer why it is refused. Give it only when the writer may know it.
- **Answer `mayGrow()` from what you have at hand.** The command may hold the project while it waits for you, so a request of yours that changes the same project would wait for its own answer.
- **If you keep the sizes yourself,** ask `qs_project_size()` for a project you were never told of, and ask again before you refuse when `$bytes` is zero: after an edit that made the project smaller, the size you keep is too high for a while.
- **The limit is not exact.** Two writes at the same moment may both pass.

A refusal stops the command with `507 quota.storage_exceeded`. What `projectHolds()` or `personHolds()` throws is logged, and changes nothing else.

## Programs that work for a person

A person may let a program, such as an AI assistant, send commands for them. QuickSite calls it an **agent**. It has a credential of its own, and may do less than its person. This takes `UserAgentAccess`.

```php
public function agentAllowed(string $userId, string $agent, ?string $project, array $commands): array;
public function agentProjects(string $userId, string $agent): array;
public function disconnectAgent(string $userId, string $agent): void;
```

**How it works.** The agent sends its token as `Authorization: Bearer`, and no cookie. `identify()` recognizes it, and returns its person's id with the agent beside it. From then on the engine asks two questions about rights: `allowed()` about the person, and `agentAllowed()` about the agent. A command runs only when both say yes, in a project that `agentProjects()` names.

So you never work out what is left to an agent when its person loses a right. Keep answering `allowed()` and `projects()` for the whole person, and say in the agent's own methods what it was given.

Whatever you answer, the engine keeps an agent away from what is its person's own: their account, their snippets, who belongs to a project. [The whole list](ARCHITECTURE.md#the-user-interface) is in *An agent that calls for a person*.

### A first agent that works

It adds one agent to the lesson. It works for Sam, and may only read.

**1. Make its token.** Save this as `make-agent.php` in the folder that holds `secure`, and run `php make-agent.php`. It prints the token once. Only its digest, its SHA-256, is kept.

```php
<?php
declare(strict_types=1);

define('SECURE_FOLDER_PATH', __DIR__ . '/secure');
require SECURE_FOLDER_PATH . '/src/functions/userInterface.php';

$before = 'qsa_' . bin2hex(random_bytes(16)) . '_';
$token = $before . qs_agent_token_check($before);

is_dir(SECURE_FOLDER_PATH . '/data') || mkdir(SECURE_FOLDER_PATH . '/data');
file_put_contents(SECURE_FOLDER_PATH . '/data/lesson-agents.json', json_encode([
    'agent-' . bin2hex(random_bytes(8)) => [
        'person' => 'person-1',
        'name' => 'Catalogue',
        'digest' => hash('sha256', $token),
        'ends' => time() + 3600,
        'projects' => ['quicksite'],
        'may' => ['projects.list', 'content.read'],
        'changes' => 0,
    ],
]));
echo $token, PHP_EOL;
```

**2. Recognize it.** This code reads the tokens that begin with `qsa_`, as this one does. If you have agents already, with tokens of another kind, see [Its credential](#its-credential). Add `UserAgentAccess` to the `use` line and to the `implements` list. In `identify()`, put these lines just after the one that sets `$nobody`:

```php
    // An agent's token comes first, and alone: no cookie is looked at beside it.
    $token = $request->agentToken();
    if ($token !== null) {
        foreach ($this->agents() as $id => $agent) {
            if (hash_equals($agent['digest'], hash('sha256', $token))) {
                return [
                    'user_id' => $agent['person'],
                    'token' => null,
                    'ends_in' => $agent['ends'] - time(),
                    'cookies' => [],
                    'agent' => ['id' => (string) $id, 'name' => $agent['name'], 'budget' => $agent['changes']],
                ];
            }
        }
        return $nobody;
    }
```

Then add these methods to the class:

```php
/** The agents that live, by their id: neither one that has ended, nor one whose person has gone. */
private function agents(): array
{
    $file = SECURE_FOLDER_PATH . '/data/lesson-agents.json';
    $agents = is_file($file) ? json_decode(file_get_contents($file), true) : [];
    return array_filter($agents, static fn (array $agent): bool => $agent['ends'] > time() && isset(self::PEOPLE[$agent['person']]));
}

/** What one agent of a person's was given, or null when it lives no more or is somebody else's. */
private function given(string $userId, string $agent): ?array
{
    $given = $this->agents()[$agent] ?? null;
    return $given !== null && $given['person'] === $userId ? $given : null;
}

public function agentProjects(string $userId, string $agent): array
{
    return $this->given($userId, $agent)['projects'] ?? [];
}

public function agentAllowed(string $userId, string $agent, ?string $project, array $commands): array
{
    return array_keys(array_intersect($commands, $this->given($userId, $agent)['may'] ?? []));
}

public function disconnectAgent(string $userId, string $agent): void
{
    if ($this->given($userId, $agent) !== null) {
        $agents = $this->agents();
        unset($agents[$agent]);
        file_put_contents(SECURE_FOLDER_PATH . '/data/lesson-agents.json', json_encode($agents), LOCK_EX);
    }
}
```

**3. Try it,** with the token in place of `<token>`:

| What you send | What you should get |
|---|---|
| `curl -H "Authorization: Bearer <token>" http://127.0.0.1:8080/management/account/whoAmI` | Sam's id and name, and the agent's |
| the same, to `/management/p/quicksite/getRoutes` | the pages of the site |
| the same, to `/management/p/quicksite/getCommandHistory` | `403`: neither of them may read the history |
| the same, to `/management/account/guide` | a text that tells the agent how to work here. Have your programs read it first |
| `curl -X POST -H "Authorization: Bearer <token>" http://127.0.0.1:8080/management/account/disconnect` | the agent ends itself. Everything it sends after that is refused, `401` |

Delete `make-agent.php` and `<secure>/data/lesson-agents.json` too when you have finished.

### What you answer about an agent

**In `identify()`,** the field `agent`. Leave it out, or give `null`, when a person calls.

| Member | Value |
|---|---|
| `id` | 1 to 64 letters, digits, hyphens and underscores. Never give it to another agent: what the first one spent and did is kept under it |
| `name` | 1 to 64 characters, with the rules of a display name. Others see it: the visual editor shows it, with its person's name, to every member of a project that the agent is changing, and the project's history keeps it |
| `budget` | how many changes it may make in all: `0` for none, `null` for no limit. Reading is never counted. You say the number, and the engine counts |

With an agent, `token` is `null`, `cookies` is empty, `ends_in` is the agent's own, and the request is on `api`. Anything else is a wrong answer.

**In `agentAllowed()`,** the names it may run, as in `allowed()`. One thing differs: with `null` for a project, you are also asked about the commands that are open to anybody signed in, and an agent has only those you name. They are in two categories: `projects.list`, without which it can't list its own projects, and `documentation`, the lists of languages and of site templates. You are never asked about a command that decides who belongs to a project.

**In `agentProjects()`,** a list of ids, never a word for "all of them". A project that its person makes later is out of its reach until you name it. One that is gone, or is not its person's any more, does no harm.

**In `disconnectAgent()`,** nothing to return. The agent asked to end itself. From then on nobody is recognized by its credential.

### Its credential

- **Draw it at random, 128 bits at least.** The engine keeps a SHA-256 of it, with the agent's id, for about two hours after the agent has called. It never keeps the credential itself.
- **Start it with `qsa_`, if you can,** and end it with the six characters that `qs_agent_token_check()` gives for all that stands before them. A program that copied its token wrongly is then told so, `401 auth.token_miscopied`. And `$request->agentToken()` gives you any token that begins that way, even a part of one.
- **Read it first, and alone.** When `agentToken()` returns something, the answer is that agent or nobody, whatever cookie came with it. A person returned for such a token is a wrong answer.
- **If your agents' tokens begin otherwise,** take what follows `Bearer ` in `$request->headers['authorization']`, and look for it among your agents first. If you find it, the answer is that agent, or nobody when it has ended. Only if you don't, look at people.
- **Never give a person's session a `token` that begins with `qsa_`.** The panel sends it back, and it would be read as an agent's.
- **If another object recognizes people for you, return its answer whole.** If `agent` is lost on the way, the program has all the rights of its person.

### When it ends

An agent ends with its person. When an account is suspended or closed, say so in two places:

- **in `identify()`**, for what the agent sends: nobody;
- **in `agentProjects()`**, for the pages it reads (next section): an empty list.

`agentAllowed()` returns an empty list too. All three look the agent up each time, even if it was recognized a moment ago. Whether signing out everywhere also ends a person's agents is yours to decide. Tell people which it is.

### The pages a program reads

An agent's token opens no page. To look at its work, an agent runs the command `getPreviewLink`, of the category `content.read`, and gets a link. Whoever opens the link first, within a minute, can read the pages of that one project for a short time. You write nothing for this, but it relies on you twice.

**`agentProjects()` is what closes those pages.** It is asked at each page and each file. There, `identify()` says nothing about the agent: only `agentProjects()` can say that it has ended.

**Say so when an agent keeps its id and gets another credential.** The engine knows an agent by its id alone, so it can't see the change. In this order:

1. put the new credential in the place of the old one, in your records;
2. call `qs_agent_previews_end($userId, $agent)`, which closes the pages that the old one had opened;
3. only then, give the new one to the program.

Without that call, those pages stay open to whoever held the old credential, until the agent first calls with the new one. The function is there whenever your implementation runs. A script of your own loads it as `make-agent.php` does, and runs under the same account as your web server's PHP. It returns nothing and never throws: PHP's error log says what it could not close. What the agent has spent of its number of changes stays spent.

If your agents send their credential in something else than the `Authorization` header, the engine never notices a new one by itself: only the call closes those pages. An agent has one credential at a time.

If each connection gets a new id, you have nothing to do.

### The panel's own page for programs

You may make the agents in your own system, and stop here. Or people can connect them in the panel, on its page *Agent access*. This takes `UserAccounts` too, with ten operations: `listAgentTokens`, `createAgentToken`, `connectAgent`, `confirmAgent`, `refuseAgent`, `revokeAgentToken`, `reconnectAgentToken`, `removeAgentToken`, `setAgentBudget` and `setAgentDefaults`. [Connecting an agent](COMMAND_API.md#connecting-an-agent) gives their fields, their answers and the order they come in.

**You may leave `removeAgentToken` out.** It takes an agent that has ended out of its person's list, before you would do it yourself. Without it in `offers()`, the page has no *Remove* button, and nothing else of it changes. If you offer it:

- **remove an agent that has ended, and no other.** Look at your records as they are at that moment: its person may have connected it again in another window, a second before. Refuse that one with `409 account.agent_not_ended`, and give the list;
- **never give its id to another agent.** The engine keeps the history, and the number of changes spent, under that id;
- **leave everything else as it is.** What the agent did stays in the History with its name: the engine wrote it there.

Once `listAgentTokens` is in `offers()`, the panel asks it for **every** page, before it draws anything. So answer it quickly. A refusal, or an answer it can't read, stops no page: there is no list, and that is all.

Its answer has a member `allows`, which says what your installation lets an agent have. Three parts of it may be left out:

| Member of `allows` | Value | Without it |
|---|---|---|
| `ranks` | a number for each role: a role does no more than one of a higher number | the page compares no role, and proposes the first one you offer |
| `reads_only` | the roles that let an agent change nothing | it offers a backup before any agent that may make a change |
| `projects` | how many projects one agent may be given | it says nothing of a limit, and your refusal does |

## What a request holds

`offers()`, `identify()` and `operation()` are given the request. It is read-only.

| Property | What it holds |
|---|---|
| `surface` | `page` or `api` |
| `headers` | each header by its name in small letters: `$request->headers['user-agent']`. On a page there is never an `authorization`, whoever sent one |
| `cookies` | each cookie by its name, as it was sent: nothing is decoded. PHP's `setcookie()` encodes every character but letters, digits and a few marks. If your value may hold others, call `rawurldecode()` |
| `https` | whether the request came over HTTPS |
| `ip` | the address the web server was called from, or an empty text |
| `agentToken()` | a method: the token in `Authorization`, when it begins with `qsa_`, otherwise `null` ([Its credential](#its-credential)) |

**Behind a proxy,** `ip` is the proxy's address, unless the web server restores the visitor's. And `https` is `false` when the proxy alone speaks HTTPS, until the installation declares `QS_HTTPS_ONLY` ([ARCHITECTURE.md §7](ARCHITECTURE.md#7-multi-project-model)).

The address that was asked, and the fields of a form, are not there. `operation()` is given its own fields.

On a project's own host, `offers()` is asked with no cookie and no `Authorization`: there they belong to the site, not to you.

## Cookies

Ask for a cookie in the answer of `identify()` or of `operation()`. The engine sends it, and clears it with a `max_age` of 0.

```php
'cookies' => [['name' => '__Host-session', 'value' => 'kXv81qTz', 'max_age' => 86400]]
```

| Field | Value |
|---|---|
| `name` | letters, digits, hyphens and underscores. Each name once in an answer |
| `value` | plain characters, without space, quote, comma, semicolon or backslash. Encode anything else |
| `max_age` | the seconds it lives, 34,560,000 at most (400 days) |

With its attributes, a cookie is 4,096 bytes at most: browsers drop a longer one. The engine adds `Path=/`, `HttpOnly`, `SameSite=Lax`, and `Secure` over HTTPS. You can't choose others. If your cookie has a `Domain` or another `Path`, set it and clear it from a page of your own. Cleared from here, it would stay: for a browser, two cookies that differ by one of these are not the same cookie.

**Over HTTPS, start the name of a session's cookie with `__Host-`,** or with `__Secure-` when several hosts share it. The reason is this. A site made with QuickSite can call an API from the server, and its author can ask that the visitor's cookies go with the call, when the API is on the same host. The engine never sends a cookie whose name starts with one of these two. It does send yours if it has any other name, and its value is then in the hands of whoever wrote that API.

Browsers and the engine refuse these two names without HTTPS. So on your own computer, over plain HTTP, use another one: `$request->https ? '__Host-session' : 'session'`. If your system sets the cookie already, under another name, it is there that the name must change.

**Never start a name with `qs_` or `qsp_`,** nor with `__Host-qs_`. The engine's own cookies have these names, yours could overwrite one, and nothing would tell you.

**Ending a session.** Clear its cookie in the answer of `operation()`. Where projects have hosts of their own, this also closes the pages that the person had open there. A session that ends in your own system does not: those pages stay open until their pass is over, or until `projects()` stops naming the project.

## What only you can protect

The engine checks the shape of your answers, never whether they are true. Before anybody uses your implementation, check that:

- on `api`, neither a cookie alone nor a header that a proxy adds recognizes anybody ([`identify()`](#identify));
- a header that names a person is removed when a browser sends it: otherwise anybody is whoever they write;
- a session that is over recognizes nobody;
- a person who is suspended is nobody in `identify()`, **and** has no project in `projects()`;
- `allowed()` looks by itself whether the person belongs to the project;
- an agent's credential is read before any other, and gives its agent or nobody ([Its credential](#its-credential));
- an agent that has ended, or whose person has gone, gets an empty list from `agentProjects()` and `agentAllowed()`;
- over HTTPS, the cookie of a session starts with `__Host-` or `__Secure-` ([Cookies](#cookies));
- `operation()` checks who calls, what they sent and how often they try: anybody can reach it, signed in or not;
- each parameter of yours that holds a secret has `#[\SensitiveParameter]`, so that PHP leaves it out of a trace.

**What the engine does for you, and where it stops.** It refuses an operation or a command when the browser says that a page of another origin sent it, except a command from an origin that [the CORS settings](ARCHITECTURE.md#8-security-boundary) allow. But a browser does not always say it, over plain HTTP above all, and a script or a server never does. So this never replaces the token. If one of your operations is for another server, have that server send a secret, and check it.

## When an answer is wrong

The request stops with a `500`, and PHP's error log has one line:

> QuickSite: The user interface's answer to identify() is wrong: validation.required at "/cookies".

It names the method, what is wrong, and where: `/cookies` is the field, and `/projects/0` would be the first project of a list. It never holds a value of yours. A line names ten faults at most, then how many more there are.

| In the log | What to correct |
|---|---|
| `validation.required`, `validation.additional_properties` | a field is missing, or is one too many |
| `validation.type` | the wrong type: a float, text for a number, or a list whose keys are not 0, 1, 2… |
| `validation.pattern`, `validation.min_length`, `validation.max_length`, `validation.minimum`, `validation.maximum` | a value of the wrong shape, or out of its limits |
| `contract.version` | `contract()` must return `2` |
| `contract.threw` | your method threw: the line gives the class, the file and the line |
| `contract.not_json` | a value that JSON can't hold: an object, or text that is not UTF-8 |
| `contract.not_implemented` | an operation, a first run or an agent is offered without the interface it needs |
| `contract.sign_in_offered` | both `signIn` and `sign_in_elsewhere` are given |
| `contract.token_without_user`, `contract.ends_in_without_user` | nobody is recognized, and a token or a time is given all the same |
| `contract.not_asked` | an id or a command that you were not asked about |
| `contract.duplicate` | the same person, cookie or preference twice |
| `contract.https_only`, `contract.cookie_too_large` | a cookie that a browser would drop |
| `contract.status` | a status that has no body: 204, 205, or from 300 to 399 |
| `contract.no_own_entry` | `used` is empty |
| `contract.agent_left_out` | a token that begins with `qsa_` was answered with a person and no agent |
| `contract.agent_without_user`, `contract.agent_with_token`, `contract.agent_with_cookies`, `contract.agent_on_page` | an agent was named where there can be none |

When the file itself can't be used, the line says so in words: it did not load, it returned no object, or an interface is missing.

What the caller sees says nothing of the fault. A command answers `server.internal_error`, and a page of the panel shows *Something went wrong*. On an installation [declared as a development one](ARCHITECTURE.md#8-security-boundary), the same line is added to both.

**Try it before anybody uses it,** on a copy, with PHP's error log open beside you:

1. Open the panel signed out, then signed in.
2. Run a command that is allowed, one that is not, and one in a project that is not theirs.
3. Send a command with the cookie and no token: it must be refused.
4. End the session, suspend the person, take the project away. After each, try again.
5. Do the same for an agent. Have it ask for a link, and open a page by it; end the agent, and open the page again.
6. Ask for an operation that does not exist.
7. Read the log, even if all went well: some faults stop nothing.

Two addresses help: `GET /management/account/accountOptions` shows what you offer, and `GET /management/account/whoAmI` who you recognize.

## When a project or a person goes

**A project is made.** `projectCreated()` comes once all its files are written. The person was signed in when the request began. If your system has deleted them since, throw: the engine then removes the project, rather than leave it to nobody.

**A project is deleted.** `projectDeleted()` comes once its folder is set aside, and before its files go. If you throw, the engine puts the project back. With `UserMemberships`, `membership('deleteProject', …)` comes just before, so that you can tell its people.

**A person is deleted.** You delete them, and the engine has files of theirs: their projects, and a few things outside any project. Three functions of the engine settle it. Call them from an operation of your own:

| Function | What it does |
|---|---|
| `qs_person_kept($userId)` | says what the engine keeps of them outside their projects, and changes nothing |
| `qs_projects_delete($projects, $deletedBy)` | deletes projects. It asks nobody whether it may: you have decided. It calls your `projectDeleted()` for each |
| `qs_person_gone($userId)` | removes what the first one named, and returns what is left of it |

Delete the projects first, then the person, so that no project is left to nobody. `$projects` is what they own **now**, looked up again just before, and `$userId` is the person:

```php
require_once SECURE_FOLDER_PATH . '/src/functions/projectDeletion.php';

$done = qs_projects_delete($projects, $userId);
if ($done['outcome'] !== 'deleted') {
    return ['status' => 409, 'code' => 'account.project_busy', 'message' => 'A project could not be deleted. Your account stays: try again.'];
}
// Here, forget the person in your own records. Then:
$left = qs_person_gone($userId);
```

If it stops in the middle, ask again: what is gone already is no error. Hold no lock that your own `projectDeleted()` or `membership()` waits for. [Every answer of the three](ARCHITECTURE.md#the-user-interface) is in *What it asks of the engine, to delete a person*.

## See also

- [ARCHITECTURE.md §3](ARCHITECTURE.md#the-user-interface): how the engine asks, in full, and how the shipped implementation answers.
- [COMMAND_API.md](COMMAND_API.md#the-account-door): every answer a program gets, about an account or a command.
- [`<secure>/user-examples/`](../secure/user-examples/): the shipped implementation, a complete one to read.
