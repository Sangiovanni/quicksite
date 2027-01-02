<?php
/**
 * surfaceB.php — `/p/<projectId>/` live project view + static passthrough.
 *
 * Surface B: the live WIP site of a project, rendered from
 * `secure/projects/<id>/public/` + templates by the existing engine, and served under
 * `/p/<id>/`. EVERY project is reached this way: none is privileged, and the web
 * root is free (the renderer lives at public/p/index.php).
 *
 * ONE ENTRY, ALWAYS. A project is reached at `/p/<id>/` and nowhere else: no
 * domain serves an unbuilt project at its root. A project stays in development
 * at `/p/<id>/` for its whole life, and what answers the public internet is its
 * BUILD, so a live project is never a visitor's to reach.
 *
 * Two-part flow, wired into public/p/index.php:
 *   1. qs_surface_b_maybe_handle()  — runs FIRST, BEFORE init.php. Binds the project
 *      from the detected /p/<id>/ request: the id is the segment after the FIRST
 *      'p' marker, so an optional PUBLIC_FOLDER_SPACE prefix that we cannot read
 *      pre-init does not matter.
 *      Whether that id names a real project is NOT asked here — the gate decides,
 *      and it is the same decision for "not a member" and for "does not exist", which
 *      is what keeps the two indistinguishable (see qs_surface_b_gate).
 *      Sets BASE_URL before init.php would derive it. PUBLIC_CONTENT_PATH is NOT set here: it is bound
 *      beside PROJECT_PATH in qs_load_project_context(), so there is no competing
 *      definition to pre-empt.
 *   2. qs_surface_b_finish()        — runs AFTER init + qs_load_project_context(id).
 *      Reached by a member only, it either serves a static asset
 *      through the canonicalise+prefix-checked passthrough (secrets UNREACHABLE),
 *      or sets up the HTML live-render (freshness/backfill of qs-*.js, CSP header,
 *      REQUEST_URI rewrite) and returns so public/p/index.php's normal pipeline renders.
 *
 * The static passthrough serves ONLY files inside `…/public/`; `config/`,
 * `data/` (api-endpoints.json), `routes.php`, `config.php`, `templates/`,
 * `translate/` are unreachable by construction.
 */

require_once __DIR__ . '/projectPublicArtifacts.php'; // QS_RESERVED_BASE + regen helpers
require_once __DIR__ . '/projectContext.php';         // qs_request_origin — pre-init-safe
require_once __DIR__ . '/projectRestore.php';         // qs_project_door_leave
require_once __DIR__ . '/PathManagement.php';         // is_valid_project_name — pre-init-safe (functions only)
require_once __DIR__ . '/previewHosts.php';           // which host this is, and who may show its answers in a frame

/**
 * How big a file may be before its ETag stops being a content hash.
 *
 * At or below this, the validator is md5 of the bytes: it changes when the
 * content changes and at no other time, which is what a strong validator has to
 * mean. That covers the files an author actually edits — stylesheets, scripts,
 * JSON, most images — and hashing them costs far less than the response the
 * validator saves. Above it, the validator is the file's modification time and
 * size, the same pair Apache and nginx ship by default: re-reading a 200 MB
 * video on every conditional request would cost more than sending it.
 *
 * Neither form contains a path, an inode or anything else about the filesystem.
 * Absolute paths are kept out of responses on purpose, and an ETag is a
 * response header like any other.
 */
const QS_SB_ETAG_CONTENT_MAX = 1048576; // 1 MiB

/** How many times a file that can't be opened, or not read whole, is tried, 5 ms apart. */
const QS_SB_OPEN_TRIES = 40;

/** Read size for a range body — big enough not to syscall per packet, small
 *  enough that a 200 MB file never sits in memory. */
const QS_SB_STREAM_CHUNK = 262144; // 256 KiB

/**
 * The surface-B membership gate: a project's site is served to the people it
 * belongs to, whatever their role, and to nobody else. PRE-INIT-safe: it needs
 * SECURE_FOLDER_PATH (defined here from the computed secure root when init.php
 * has not run yet) and the user interface, which needs nothing more.
 *
 * EXISTENCE POSTURE: every refusal is 404, the SAME status an id that names no
 * project gets. A project is therefore indistinguishable from one that
 * does not exist — for an anonymous visitor and for an authenticated
 * non-member alike. `/management` answers a uniform 403 for both cases
 * on every project-scoped command; answering 401 (no identity) or 403 (identity,
 * not a member) here would confirm "this id is a real project" to anyone who
 * asked. The cost is accepted and deliberate: a signed-out member of a
 * project sees 404 rather than a prompt to sign in.
 *
 * THE GATE ASKS ONE QUESTION, whatever the id: is it among the caller's
 * projects (qs_caller_projects())? An id naming nothing, one of another shape
 * and somebody else's project are all "not among them", found by the SAME
 * LINES, so they cannot answer differently. Whether the project exists is asked
 * in one place, inside that function, about the caller's OWN projects alone and
 * after their identity: a project theirs whose folder is gone is left out of the
 * list, and refused like the rest. Nothing is learned from it about a project
 * that is not theirs.
 *
 * That property is load-bearing. Routing that looks at the disk first takes a
 * real id and a ghost id down two paths, and the headers each path happens to
 * send tell the two apart to anyone holding any cookie. There is ONE refusal
 * path, so there is no second path to keep in step. DO NOT introduce an
 * existence test ahead of the identity check below, here or in the caller.
 *
 * ONE GATE, TWO SURFACES. The panel's reader of a project's files (`/admin/files/<id>/…`,
 * secure/admin/functions/projectFiles.php) asks this same function, after init.php.
 *
 * WHERE THE INSTALLATION DECLARES ITS HOSTS (previewHosts.php) the reader is the only one
 * that asks it: a project's pages answer on the project's own host, where the session never
 * comes and a pass is read instead (qs_surface_b_host_gate()). This gate knows no pass: what
 * opens a project's pages on its own host opens nothing on the panel's. Nor does what an agent
 * reads by on an installation of one address, which speaks after this gate, at a project's pages
 * alone (qs_surface_b_one_gate()), and never for the panel's reader.
 *
 * A PAGE'S IDENTITY. The gate asks the user interface who calls on the page's
 * surface, where the example recognizes the panel's session cookie and
 * nothing else. A preview iframe is a plain browser navigation and can carry no
 * header of its own, and every request this gate sees is same-origin with the
 * panel, `/p/<id>/` on an installation of one address and the panel's reader being the only ways in, so the cookie is always the
 * credential that is available. An `Authorization` header is never handed to
 * the user interface here, whatever it holds (qs_user_request()): nginx forwards
 * one to this surface and Apache may not, so the same code would answer
 * differently on the two. And an agent named here is a wrong answer
 * (QuickSite\People::identify()): it reads a project's pages by a link of its own.
 *
 * WHAT IS NEVER KEPT. The question is asked at every request, a page's and each
 * of its files': somebody taken out of the project is refused from the next one.
 *
 * Safe to call with ANY id a URL can carry — malformed, oversized, naming
 * nothing. Those cases are refused by the ordinary refusal path, not by
 * an early return of their own.
 *
 * @return int|null null = allowed (the project is the caller's);
 *                  404 = refused, reason deliberately not distinguished.
 */
function qs_surface_b_gate(string $id, string $secure): ?int {
    if (!defined('SECURE_FOLDER_PATH')) {
        define('SECURE_FOLDER_PATH', $secure); // init.php's own define is if(!defined())-guarded
    }
    require_once SECURE_FOLDER_PATH . '/src/functions/userInterface.php';

    // Identity first, for every id: a project, an id naming nothing and a
    // malformed id all walk this same check. Who calls is the user interface's
    // answer, asked on the page's surface: a preview is a plain navigation, so
    // the example recognizes it by the session cookie alone, read without
    // holding the session open, and the author's-site OAuth state store can
    // still start its own session later in this same request. An
    // implementation that cannot be used answers the crash page, for every id
    // alike.
    qs_user_boot('page', QS_FATAL_SHAPE_HTML);
    // A preview is one person's view of a project of theirs: never cached.
    // Sent for every id, admitted or not, so that both answers carry the same
    // headers; a refusal and a served file state their own over these.
    if (!headers_sent()) {
        header('Expires: Thu, 19 Nov 1981 08:52:00 GMT');
        header('Cache-Control: no-store, no-cache, must-revalidate');
        header('Pragma: no-cache');
    }
    if (qs_caller_id() === null) {
        return 404; // no identity — indistinguishable from "no such project"
    }
    // Every id of another shape, every id that names nothing and every project of
    // somebody else is simply not in the list.
    if (!in_array($id, qs_caller_projects()['projects'], true)) {
        return 404; // identity, but not theirs — same answer, no oracle
    }
    return null;
}

/**
 * The gate of a project's pages and files on an installation of one address: the caller's session first, as ever
 * (qs_surface_b_gate()), and an agent's pass where that recognized nobody.
 *
 * AN AGENT, a program that calls for a person, has no session a page could be served by. It asks a command for a link
 * (qs_preview_link()), an address of the project that holds a ticket; whoever opens it has a pass, a cookie that a browser sends to
 * that project's addresses and to no other. It opens the project's pages and files, to read, while the agent has the project
 * and its person does, which is asked at every request (qs_sb_pass_opens()).
 *
 * THE SESSION SPEAKS FIRST. Whoever the user interface recognized is answered by the gate as if no pass were there, a refusal
 * included: a pass left in their browser opens nothing for them, closes nothing to them, and nothing they do is its agent's. So a
 * link opened in a browser where somebody is signed in gives no pass either: its ticket is spent, and they read by their session.
 *
 * NO PAGE LEADS TO ONE. A link shows a page of its author's at the panel's own address, to somebody who is no member and accepted
 * nothing from them, where a sign-in page would stand. It is made for a program, and for a browser that is given its address: where a
 * browser says that another page led there (qs_sb_led_here()), its ticket is spent and gives nothing.
 *
 * EVERY TICKET THE ADDRESS HOLDS IS SPENT before anybody is asked, whatever the address names, whatever is asked and whatever comes
 * of it. A page or a file asked with one that lived is answered by a redirect to the same address without it, whoever asks: nothing
 * of a project is shown under a link. One that does not live, spent, late, another project's, of another kind or never made, is
 * as if it were not there: the answer is what that address has always been answered, and says nothing of why.
 *
 * @param array{id: string, before: list<string>, after: list<string>} $address qs_surface_b_address()'s
 * @return int|null as qs_surface_b_gate(): null for a reader admitted, 404 for anybody else
 */
function qs_surface_b_one_gate(array $address, string $secure): ?int {
    $id      = $address['id'];
    $tickets = qs_sb_tickets_spend($id, 'agent');
    $refused = qs_surface_b_gate($id, $secure);
    $nobody  = qs_caller_id() === null;

    if ($tickets !== [] && qs_sb_reading()) {
        $holder = $nobody && qs_sb_document() && !qs_sb_led_here() ? qs_pass_holder($tickets[0]) : null;
        if ($holder !== null) {
            qs_user_take_pass($holder);
            $made = qs_sb_pass_opens($id) ? qs_pass_make($tickets[0]) : null;
            if ($made !== null) {
                header('Set-Cookie: ' . qs_pass_cookie_line('agent', $made['value'], $made['seconds'], qs_pass_cookie_path($id)), false);
            }
        }
        qs_sb_without_ticket();
    }

    $pass   = $nobody && qs_sb_agent_may_ask($address) ? qs_sb_pass_sent($id, 'agent') : null;
    $holder = $pass === null ? null : qs_pass_holder($pass);
    if ($holder === null) {
        return $refused;
    }
    qs_user_take_pass($holder);
    if (qs_sb_pass_opens($id)) {
        return null;
    }
    qs_pass_remove($pass);
    return $refused;
}

/** Whether a page or a file is asked to be read, and nothing sent. */
function qs_sb_reading(): bool {
    return in_array(strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')), ['GET', 'HEAD'], true);
}

/**
 * Whether an agent's pass may open what is asked, whichever the project: a page or a file of it, to read. Not what the visual
 * editor asks under the same address, a page drawn for its frame, a component by itself, live data asked for a trial, or its own
 * files; and nothing sent.
 *
 * The names are looked for as every reader of them does, in $_GET.
 *
 * @param array{id: string, before: list<string>, after: list<string>} $address qs_surface_b_address()'s
 */
function qs_sb_agent_may_ask(array $address): bool {
    return qs_sb_reading()
        && array_intersect_key($_GET, QS_SB_EDITOR_NAMES) === []
        && !isset(QS_SB_EDITOR_FILES[implode('/', $address['after'])]);
}

/**
 * The names the visual editor asks a project's page by, under the project's address (preview.js): the page for its frame, a component
 * by itself, live data, the values given in their place, and a component to be looked at alone.
 */
const QS_SB_EDITOR_NAMES = ['_editor' => 1, '_component' => 1, '_live' => 1, '_emulate' => 1, '_look' => 1];

/**
 * Spend every ticket this request's address holds, each once and whichever its kind, and answer those that lived and serve here, in
 * their order: of this project and of these kinds.
 *
 * They are looked for in the query as it came, wherever they stand in it (qs_sb_query_values()).
 *
 * @return list<array<string, mixed>> qs_ticket_spend()'s
 */
function qs_sb_tickets_spend(string $id, string ...$kinds): array {
    $carried = qs_sb_query_values('_qs_ticket');
    if ($carried === []) {
        return [];
    }
    require_once __DIR__ . '/previewPass.php';
    return array_values(array_filter(array_map(static fn (mixed $value): ?array => qs_ticket_spend($value, $id, ...$kinds), $carried)));
}

/**
 * Whether the answer will be a document of its own, as a browser says it wherever it can, and as whatever says nothing is taken
 * for: a ticket serves for one alone, so that no frame and no picture brings a browser its pass.
 */
function qs_sb_document(): bool {
    return ($_SERVER['HTTP_SEC_FETCH_DEST'] ?? 'document') === 'document';
}

/**
 * Whether a browser says that a page led to this request, by a link or a script, through a redirect or not. False where a person or
 * another program gave it an address, this one or one that redirects here; and where nothing is said: a program, and a browser over
 * plain HTTP on a name that is no computer's own.
 */
function qs_sb_led_here(): bool {
    return !in_array($_SERVER['HTTP_SEC_FETCH_SITE'] ?? 'none', ['none', ''], true);
}

/** Answer a request whose address held a ticket: the same address without it, nothing of the way kept nor told to where it leads. */
function qs_sb_without_ticket(): never {
    header('Referrer-Policy: no-referrer');
    header('Location: ' . qs_request_origin() . qs_sb_target('_qs_ticket'), true, 302);
    exit;
}

/**
 * The pass this request reads a project by, among those of these kinds its cookies hold: of several that live, the one that lasts
 * the longest, and an agent's only where the person has none of their own.
 *
 * @return array<string, mixed>|null qs_pass_read()'s
 */
function qs_sb_pass_sent(string $id, string ...$kinds): ?array {
    require_once __DIR__ . '/previewPass.php';
    $pass = null;
    foreach (qs_pass_cookies(...$kinds) as $sent) {
        $found = qs_pass_read($sent['value'], $id, $sent['kind']);
        if ($found !== null && ($pass === null || [$found['kind'] !== 'agent', $found['ends']] > [$pass['kind'] !== 'agent', $pass['ends']])) {
            $pass = $found;
        }
    }
    return $pass;
}

/**
 * Whether the caller a pass made reads a project now: it is among their projects, an agent's own and its person's both
 * (qs_caller_projects()), and the person is somebody, whatever the user interface still says of the projects of one who is not.
 */
function qs_sb_pass_opens(string $id): bool {
    $callerId = qs_caller_id();
    return $callerId !== null
        && in_array($id, qs_caller_projects()['projects'], true)
        && qs_person_names([$callerId])[$callerId] !== null;
}

/**
 * The gate on a project's own host, where the installation declares its hosts (previewHosts.php): the binding let through the
 * addresses of the project that host names, and nothing else (qs_hosts_bind()).
 *
 * WHO READS IS SAID BY A PASS (previewPass.php), a cookie of this host. The panel's session never comes here, and the user
 * interface is not asked who calls; it is asked whose the project is, at every request, a page's and each of its files', as the
 * other gate asks it: somebody taken out of the project, and an account that is gone, are refused from the next one.
 *
 * THE POSTURE IS THE OTHER GATE'S: no answer says whether the name is a project's. Without a pass that opens the project, what is
 * answered depends on what was asked alone, and is the same for every name:
 *
 *   a page, asked for a tab       a redirect to the panel's host, which knows who is there (AdminRouter::openPreview()): nobody
 *                                 gets its sign-in page and then the page, somebody whose project it is gets a ticket and comes
 *                                 back, anybody else gets the 404 there
 *   a page the editor asked for   the 404, with a word to the panel that its frame holds no pass (qs_sb_no_pass()); never the
 *   its frame (`_editor`,         redirect, which would show the panel inside itself
 *   `_component`)
 *   anything else                 the 404: a picture, a stylesheet, a form sent, what a page's own script asks for
 *
 * A pass whose person has lost the project is removed, and gets the 404. A tab's pass past half its time takes the redirect too,
 * unseen by somebody still signed in: what they read never ends in the middle, and a session that ended is found out sooner.
 *
 * AN AGENT'S PASS (qs_surface_b_one_gate(), which says what it is) is read here too, for a page or a file, to read, and after the
 * person's own: a browser that holds both reads by theirs, and one that holds theirs as it opens an agent's link is given none. It is
 * never renewed. Once it opens the project no more, it is removed and the request is answered as one that carried none.
 *
 * A TICKET COMES IN BY TWO DOORS, the editor's by one, a tab's and an agent's by the other, and is spent there before anything is answered:
 *
 *   POST ?_qs_pass=1, the ticket as the whole body   the panel's page itself asks it, from its own origin, before it sends its
 *                                                    frame here. Answered {ok, ends_in}, which only that origin may read
 *   GET  ?_qs_ticket=…, whatever the address names   answered by a redirect to the same address without the ticket, whatever
 *                                                    became of it: nothing of a project is shown under an address that holds one.
 *                                                    It is looked for in the query as it came, since PHP reads so many names and
 *                                                    no more, and a tab's serves in the browser that began the way alone
 *                                                    (qs_ask_begin()); an agent's, in whichever opens it first
 *
 * It returns for a reader admitted; for anybody else it answers, and ends the request.
 *
 * @param array{id: string, before: list<string>, after: list<string>} $address qs_surface_b_address()'s
 */
function qs_surface_b_host_gate(array $address): void {
    require_once SECURE_FOLDER_PATH . '/src/functions/userInterface.php';
    require_once __DIR__ . '/previewPass.php';

    $id     = $address['id'];
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    // What is asked, told by the request alone.
    $taking = $method === 'POST' && ($_GET['_qs_pass'] ?? null) === '1';
    $page   = qs_sb_reading() && !qs_sb_looks_static(implode('/', $address['after']));
    $framed = isset($_GET['_editor']) || isset($_GET['_component']);
    // A tab's page is a document of its own.
    $forTab = $page && !$framed && qs_sb_document();
    // Every ticket the address holds is spent here, before anybody is asked and whatever comes of it; the first that serves counts.
    $tickets = qs_sb_tickets_spend($id, 'tab', 'agent');
    $ticket  = qs_sb_document() ? $tickets[0] ?? null : null;
    $sent    = qs_sb_reading() && qs_sb_query_values('_qs_ticket') !== [];

    if ($taking) {
        // The panel's page reads the answer, whichever it is, and no other page can.
        header('Access-Control-Allow-Origin: ' . qs_panel_origin());
        header('Access-Control-Allow-Credentials: true');
        header('Vary: Origin');
    }

    $pass = null;
    qs_user_boot_by_pass(static function () use ($address, $id, $taking, $sent, &$ticket, &$pass): ?array {
        if ($taking) {
            // The panel's page alone, where the browser says whose request it is: it says so of every POST a page sends.
            $ticket = in_array($_SERVER['HTTP_ORIGIN'] ?? null, [null, qs_panel_origin()], true)
                ? qs_ticket_spend((string) file_get_contents('php://input', false, null, 0, 65), $id, 'editor') : null;
        }
        if ($sent && ($ticket['kind'] ?? null) === 'agent' && qs_sb_pass_sent($id, 'tab', 'editor') !== null) {
            // A browser where the person reads by a pass of their own is given no agent's: theirs opens the page, and a sign-out leaves nothing there.
            $ticket = null;
        }
        if ($taking || $sent) {
            return qs_pass_holder($ticket);
        }
        $pass = qs_sb_pass_sent($id, 'tab', 'editor', ...(qs_sb_agent_may_ask($address) ? ['agent'] : []));
        return qs_pass_holder($pass);
    }, QS_FATAL_SHAPE_HTML);

    // As the other gate: one person's view of a project of theirs, never kept, and the same lines for every name.
    header('Expires: Thu, 19 Nov 1981 08:52:00 GMT');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('Pragma: no-cache');

    $theirs = qs_sb_pass_opens($id);

    if ($taking || $sent) {
        $made = $theirs && $ticket !== null ? qs_pass_make($ticket) : null;
        if ($made !== null) {
            header('Set-Cookie: ' . qs_pass_cookie_line($ticket['kind'], $made['value'], $made['seconds']), false);
        }
        if ($taking) {
            http_response_code($made !== null ? 200 : 403);
            header('X-Content-Type-Options: nosniff');
            header('Content-Type: application/json');
            echo json_encode(['ok' => $made !== null, 'ends_in' => $made['seconds'] ?? 0]);
            exit;
        }
        if (($ticket['browser'] ?? null) !== null) {
            header('Set-Cookie: ' . qs_ask_cookie_line($ticket['browser'], '', 0), false);
        }
        qs_sb_without_ticket();
    }

    if ($theirs) {
        if ($forTab && $pass['kind'] === 'tab' && time() - $pass['made'] >= ($pass['ends'] - $pass['made']) / 2) {
            qs_sb_ask_panel($id);
        }
        return;
    }
    if ($pass !== null) {
        qs_pass_remove($pass);
        // An agent's is gone as if it had never been there: a tab the person opens in the same browser finds its way.
        $pass = $pass['kind'] === 'agent' ? null : $pass;
    }
    if ($page && $framed) {
        qs_sb_no_pass();
    }
    if ($forTab && $pass === null) {
        qs_sb_ask_panel($id);
    }
    qs_sb_deny(404, 'This site is not available.');
}

/**
 * The values a name has in this request's query as it came, one for each time PHP would read a parameter of that name there:
 * $_GET holds the last alone, and none past the names PHP reads of one request (`max_input_vars`).
 *
 * @return list<mixed>
 */
function qs_sb_query_values(string $name): array {
    $values = [];
    foreach (explode('&', explode('?', (string) ($_SERVER['REQUEST_URI'] ?? ''), 2)[1] ?? '') as $part) {
        parse_str($part, $read);
        if (array_key_exists($name, $read)) {
            $values[] = $read[$name];
        }
    }
    return $values;
}

/**
 * The path and the query of this request, as they came; '/' when they are none a browser sends. A parameter named is left out,
 * wherever PHP reads one of that name.
 */
function qs_sb_target(?string $without = null): string {
    $target = (string) ($_SERVER['REQUEST_URI'] ?? '');
    if (!str_starts_with($target, '/') || preg_match('/[\x00-\x20\x7f]/', $target) === 1) {
        return '/';
    }
    if ($without === null) {
        return $target;
    }
    [$path, $query] = array_pad(explode('?', $target, 2), 2, '');
    $kept = array_filter(explode('&', $query), static function (string $part) use ($without): bool {
        parse_str($part, $read);
        return $part !== '' && !array_key_exists($without, $read);
    });
    return $path . ($kept === [] ? '' : '?' . implode('&', $kept));
}

/**
 * Send a page asked on a project's host with no pass to the panel's host, which knows who is there, with the name asked for, the
 * address to come back to, and what the ticket is to serve this browser alone by (qs_ask_begin()). The same for every name,
 * whether or not a project has it.
 */
function qs_sb_ask_panel(string $name): never {
    $begun = qs_ask_begin();
    foreach ($begun['lines'] as $line) {
        header('Set-Cookie: ' . $line, false);
    }
    header('Cache-Control: no-store');
    header('Referrer-Policy: no-referrer');
    header('Location: ' . qs_panel_origin() . (PUBLIC_FOLDER_SPACE === '' ? '' : '/' . PUBLIC_FOLDER_SPACE)
        . '/admin/open?project=' . rawurlencode($name) . '&by=' . $begun['digest'] . '&to=' . rawurlencode(qs_sb_target()), true, 302);
    exit;
}

/**
 * The 404 a frame of the editor gets when its request carries no pass that opens the page: the refusal's own page, with one
 * script that says so to the panel's page, now and each time that page asks (core/editor-bridge.js: `nopass`, `ping`). It is said
 * to the panel's origin by name, and a page of the panel alone may show it.
 */
function qs_sb_no_pass(): never {
    $panel  = qs_panel_origin();
    $script = '(function(){var to=' . json_encode($panel, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) . ',say=function(){parent.postMessage({qs:"editor",v:1,epoch:0,type:"nopass",data:{}},to)};'
        . 'addEventListener("message",function(e){if(e.source===parent&&e.origin===to)say()});say()})()';
    http_response_code(404);
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; script-src 'sha256-" . base64_encode(hash('sha256', $script, true)) . "'; frame-ancestors " . $panel);
    header('Content-Type: text/html; charset=utf-8');
    echo qs_sb_page(404, 'This site is not available.', '<script>' . $script . '</script>');
    exit;
}

/**
 * What an address of the `/p/` entry names: the project's id, the segment after the FIRST 'p' marker, decoded; and the
 * segments before it (an optional URL space, the marker, the id as it came) and after it (a page's or a file's, still
 * encoded). Null when it names no id: a bare `/p/`, or a path that carries no marker.
 *
 * The marker is anchored rather than searched for, so an optional space prefix (`/<space>/p/<id>/…`) still resolves, and a
 * project's own route that happens to contain a 'p' segment cannot pull the id off its place.
 *
 * ⚠ THIS LOOKUP IS DELIBERATELY FILESYSTEM-FREE. Accepting only a 'p' whose next segment is an EXISTING project directory would
 * make "does this project exist?" a ROUTING decision taken BEFORE the gate: a real id would run the gate and a ghost id would
 * not, and what the gate sends on the way would tell the two apart to anyone holding any cookie at all. The gate settles it,
 * inside the caller's own list of projects. Adding an is_dir() here reopens the oracle (see qs_surface_b_gate).
 *
 * @return array{id: string, before: list<string>, after: list<string>}|null
 */
function qs_surface_b_address(): ?array {
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
    if (!is_string($path) || $path === '') {
        return null;
    }
    $segs = array_values(array_filter(explode('/', $path), fn($s) => $s !== ''));
    for ($i = 0, $last = count($segs) - 1; $i < $last; $i++) {
        if ($segs[$i] === 'p') {
            return ['id' => rawurldecode($segs[$i + 1]), 'before' => array_slice($segs, 0, $i + 2), 'after' => array_slice($segs, $i + 2)];
        }
    }
    return null;
}

/**
 * Detect a `/p/<id>/` request and set up the surface-B constant overrides.
 * No-op (returns) for every non-surface-B request.
 *
 * Called from init.php, for the /p/ entry point only, AFTER SECURE_FOLDER_PATH is
 * resolved and BEFORE BASE_URL is derived — the overrides below have to win. The body
 * stays independent of init.php's constants, so that ordering is the only thing it needs.
 */
function qs_surface_b_maybe_handle(): void {
    // This file is <secure>/src/functions/, so its own grandparent IS the secure folder and
    // its great-grandparent the server root — correct whatever those folders were renamed
    // to. Never spell 'secure' here: setup can rename it.
    $secure     = dirname(__DIR__, 2);
    $serverRoot = dirname(__DIR__, 3);

    $address = qs_surface_b_address();
    if ($address === null) {
        // No id named at all — a bare `/p/`, or a path funnelled here by a
        // deployment's own FallbackResource / try_files that carries no marker.
        // Nothing to gate, and no id whose existence could leak: public/p/index.php
        // answers the generic 404 below its own require of init.php. There is no
        // privileged project to fall back to.
        return;
    }
    $id = $address['id'];

    // ---- membership gate — PRE-INIT deliberately ---------------------------------
    // THE single decision point for every id this surface is asked about: a project,
    // a nonexistent id and a malformed one all arrive here and are answered by the
    // same lines at the same moment in the request. A refused request answers a
    // generic, engine-owned status page and stops before the rest of init.php,
    // whichever of the three it was: one refusal path, and no second one whose
    // responses would have to be kept matching by hand.
    // The page is the engine's: no project is privileged, so there is none to borrow
    // a template from, and the REQUESTED project's own template would hand a
    // non-member that project's styling and branding.
    // The generic page is byte-identical whatever the reason, so it adds no oracle.
    // The gate needs the user interface alone, and none of the init constants.
    // On a project's own host the reader is known by a pass, and what is refused has
    // answers of its own there, as alike for every id.
    if (qs_at_project_host()) {
        qs_surface_b_host_gate($address);
    } else {
        $denyStatus = qs_surface_b_one_gate($address, $secure);
        if ($denyStatus !== null) {
            qs_sb_deny($denyStatus, 'This site is not available.');
        }
    }
    // Admitted ⇒ the project is among the caller's, and the function that lists them
    // left out any whose folder is not there. Binding below needs no existence test
    // of its own (and must not grow one — see qs_surface_b_address()).

    $subpath = implode('/', $address['after']);              // the rest (route or asset), RAW: kept encoded for the resolver

    // Validated origin, never the raw Host header.
    $baseUrl = qs_request_origin() . '/' . implode('/', $address['before']) . '/';

    $GLOBALS['__qs_sb'] = [
        'id'         => $id,
        'secure'     => $secure,
        'serverRoot' => $serverRoot,
        'subpath'    => $subpath,
        'projectDir' => $secure . '/projects/' . $id,
    ];

    // Override the base-derived URL BEFORE init.php derives it (all if(!defined())).
    // PUBLIC_CONTENT_PATH is bound with the project by qs_load_project_context().
    if (!defined('BASE_URL'))             define('BASE_URL', $baseUrl);
    if (!defined('QS_SURFACE_B_PROJECT')) define('QS_SURFACE_B_PROJECT', $id);
    if (!defined('QS_SURFACE_B'))         define('QS_SURFACE_B', true);
}

/**
 * POST-INIT: serve a static asset (passthrough) OR set up the
 * HTML live-render and return. Call in public/index.php right after init.php +
 * qs_load_project_context(QS_SURFACE_B_PROJECT).
 */
function qs_surface_b_finish(): void {
    if (!isset($GLOBALS['__qs_sb'])) {
        return;
    }
    $sb         = $GLOBALS['__qs_sb'];
    $id         = $sb['id'];
    $projectDir = $sb['projectDir'];
    $subpath    = $sb['subpath'];

    // (The membership gate ran PRE-INIT in qs_surface_b_maybe_handle — a denied
    // request never reaches this function. Reaching here = a member.)

    // ---- static passthrough ------------------------------------------------------
    if ($subpath !== '') {
        // qs.js is the shared ENGINE runtime, identical for every project — serve the
        // canonical copy, never a per-project file. The canonical copy
        // is engine-owned at secure/src/runtime/qs.js (unshadowable by a user file at
        // the now-free web root); it is reachable ONLY through this passthrough.
        if ($subpath === 'scripts/qs.js') {
            qs_sb_send_file($sb['secure'] . '/src/runtime/qs.js');
        }
        // So are the editor's three files, the panel's own: the page loads them from its own address, and
        // nothing from the panel's.
        if (isset(QS_SB_EDITOR_FILES[$subpath])) {
            qs_sb_send_file(ADMIN_ASSET_ROOT . QS_SB_EDITOR_FILES[$subpath]);
        }
        $resolved = qs_surface_b_resolve_static($projectDir . '/public', $subpath);
        if (isset($resolved['file'])) {
            qs_sb_send_file($resolved['file']);
        }
        // A subpath that LOOKS like a file (has an extension) but didn't resolve is a
        // 404 — do NOT fall through to the HTML renderer (which would 200 a "page").
        if (qs_sb_looks_static($subpath)) {
            qs_sb_deny((int) ($resolved['status'] ?? 404), 'Not found');
        }
        // else: extension-less subpath → a page route → fall through to HTML render.
    }

    // ---- HTML live-render setup --------------------------------------------------
    // Freshness / backfill: the project's own qs-*.js may be missing (an older
    // project never had them) or stale. Regenerate in editor mode (preview must be
    // current) or when stale.
    $editor = isset($_GET['_editor']) && $_GET['_editor'] === '1';
    if ($editor || qs_project_scripts_stale($projectDir)) {
        qs_regenerate_project_scripts($projectDir, $id);
    }

    // The project dir, explicitly: PROJECT_PATH is not bound yet at this point
    // in the request, and connect-src is derived from THIS project's registry.
    qs_surface_b_send_headers($projectDir);

    // Rewrite REQUEST_URI so TrimParameters + the whole pipeline see a clean path
    // (the optional-space + p + id marker stripped; sub-route + query preserved).
    // The space went with the marker, so nothing after this point takes it off
    // again: qs_path_without_base() reads the flag set here.
    $query = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_QUERY);
    $_SERVER['REQUEST_URI'] = '/' . $subpath . ($query ? '?' . $query : '');
    $GLOBALS['__qs_sb']['rewritten'] = true;
    // return → public/index.php continues its normal render pipeline.
}

/**
 * The editor's part of a page: the names it is asked by under the project's address, and the panel's own file behind each
 * (from ADMIN_ASSET_ROOT). The names are the engine's, as `scripts/qs.js` is: a project's own file never answers for one.
 */
const QS_SB_EDITOR_FILES = [
    'scripts/qs-editor.css'        => '/admin/assets/css/preview-iframe-overlay.css',
    'scripts/qs-editor-markers.js' => '/admin/assets/js/core/text-markers.js',
    'scripts/qs-editor.js'         => '/admin/assets/js/pages/preview/preview-iframe-inject.js',
];

/**
 * The three tags the editor's version of a page (`_editor=1`) ends its <head> with, and no other page has: the overlay's
 * stylesheet, the grammar of a text's markers, the editor's script. The script is a plain one, in the <head>, so that it
 * holds the page's links before one can be clicked. Its own tag tells it where the panel is, by an address on the panel's
 * origin: the only one it obeys. On one address that is the root of the page's own; on a project's host it names the panel's.
 *
 * @param string $base The page's own base address, a slash at its end.
 */
function qs_surface_b_editor_tags(string $base): string {
    $href = static fn(string $name): string => htmlspecialchars(
        $base . $name . '?v=' . qs_asset_version(ADMIN_ASSET_ROOT . QS_SB_EDITOR_FILES[$name]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return '<link rel="stylesheet" href="' . $href('scripts/qs-editor.css') . '">'
        . '<script src="' . $href('scripts/qs-editor-markers.js') . '"></script>'
        . '<script src="' . $href('scripts/qs-editor.js') . '" data-qs-panel="' . (qs_at_project_host() ? qs_panel_origin() : '') . '/"></script>';
}

/**
 * Static resolver — the passthrough. Returns ['file'=>abs] to serve, or ['status'=>code] to refuse.
 *
 * @param string $publicRoot secure/projects/<id>/public
 * @param string $subpath     RAW path after /p/<id>/ (still URL-encoded)
 */
function qs_surface_b_resolve_static(string $publicRoot, string $subpath): array {
    $decoded = rawurldecode($subpath);
    if (strpos($decoded, "\0") !== false)          return ['status' => 400]; // null byte
    if (preg_match('#%2e|%2f|%5c#i', $subpath))     return ['status' => 400]; // encoded traversal token

    // No HIDDEN segment anywhere in the path. Inspecting only basename() would
    // refuse `style/.htaccess` but SERVE
    // `.hidden/x.json` — a hidden DIRECTORY would publish everything inside it, and
    // `.git/` is the classic case (source history disclosure). A project's
    // public/ holds the website as it is; anything a deployment needs at a
    // hidden path (a `/.well-known/` TLS challenge, server config) is served
    // from the deployment's OWN web root, which never enters this passthrough.
    // The rule is "no segment may START with a dot", not "no dots" — files need
    // their extensions.
    foreach (explode('/', str_replace('\\', '/', $decoded)) as $segment) {
        if ($segment !== '' && $segment[0] === '.') return ['status' => 403]; // hidden file or directory
    }
    $ext = strtolower(pathinfo($decoded, PATHINFO_EXTENSION));
    if ($ext === 'php' || $ext === 'phtml')         return ['status' => 403]; // never serve source

    $root = realpath($publicRoot);
    if ($root === false)                            return ['status' => 404];

    $real = realpath($root . DIRECTORY_SEPARATOR . $decoded);
    if ($real === false)                            return ['status' => 404]; // non-existent

    // THE jail check: canonical target must live inside …/public/ (trailing separator
    // so /public2 cannot satisfy /public). Case-insensitive compare on Windows.
    $jail = rtrim($root, '/\\') . DIRECTORY_SEPARATOR;
    $hay  = $real . (is_dir($real) ? DIRECTORY_SEPARATOR : '');
    if (DIRECTORY_SEPARATOR === '\\') { $jail = strtolower($jail); $hay = strtolower($hay); }
    if (strncmp($hay, $jail, strlen($jail)) !== 0)  return ['status' => 403]; // escapes jail

    if (is_dir($real))                              return ['status' => 403]; // no dir listing
    return ['file' => $real];
}

/** True if a subpath names a file (has an extension) rather than a page route. */
function qs_sb_looks_static(string $subpath): bool {
    return pathinfo(rawurldecode($subpath), PATHINFO_EXTENSION) !== '';
}

/**
 * Send a static file with an allowlisted content-type, a cache validator and
 * byte-range support, then exit.
 *
 * ⚠ THE GATE HAS ALREADY RUN. Nothing in this function decides who may read
 * anything. It has two callers, and each asked qs_surface_b_gate() first, a refusal
 * calling qs_sb_deny(), which exits: qs_surface_b_finish(), after
 * qs_surface_b_maybe_handle() admitted the request, and the panel's reader
 * (secure/admin/functions/projectFiles.php), which answers fewer kinds, by a list of
 * its own. A Range request is not a way round that — it is a
 * request header, read here, long after the decision. Adding a caller that
 * reaches this function without passing the gate would be the bug; the range
 * arithmetic below cannot be one.
 *
 * WHAT THIS ANSWERS, and why each matters on a site made of project assets:
 *
 *   Accept-Ranges / Range → 206
 *      Without it a browser cannot ask for the middle of a file. A video
 *      scrubber stalls or never appears, and a PDF viewer must fetch every page
 *      before it can draw the first. The content-type allowlist below has
 *      carried mp4, webm, ogg, mp3, wav and pdf all along.
 *   ETag / Last-Modified → 304
 *      The bigger everyday cost. With no validator there is nothing to
 *      revalidate against, so once max-age lapses the browser cannot ask "has
 *      this changed?" and has to refetch the whole file. That applies to every
 *      asset on every project site; it is merely invisible when the asset is a
 *      4 KB stylesheet rather than a 200 MB video.
 *
 * MULTI-RANGE IS DECLINED HERE, NOT FAKED. A Range naming more than one range
 * is ignored and the whole representation is sent with 200 — a legitimate
 * answer (RFC 9110: a server MAY ignore a Range header) and an honest one.
 * Answering 206 with one range while the client asked for several would
 * misdescribe what it received, and multipart/byteranges is a lot of machinery
 * for something nothing fetching a project asset asks for.
 *
 * ⚠ What the CLIENT sees may still be a multipart 206, because declaring
 * `Accept-Ranges: bytes` on a 200 with a known Content-Length arms the web
 * server's OWN range filter. Measured on Apache 2.4.62: a two-range request
 * comes back as a correct `206 multipart/byteranges` with per-part
 * `Content-range` headers, assembled by Apache from the full body sent here.
 * That is a better answer than the one this function chose, and it costs
 * nothing to be right about: single ranges never reach that filter (a 206 is
 * not re-sliced), and an ignored-because-invalid range stays ignored (Apache
 * rejects the same malformed and inverted specs, and honours If-Range the same
 * way). So the guarantee this function makes is "a correct response either
 * way", not "always 200" — do not write a test that asserts the status.
 *
 * @param bool $policyOnEveryKind Whether the kinds that cannot run script carry the sandbox policy too: the
 *                                panel's reader, whose answers are on the panel's own origin.
 */
function qs_sb_send_file(string $file, bool $policyOnEveryKind = false): void {
    if (!is_file($file)) {
        qs_sb_deny(404, 'Not found');
    }
    static $types = [
        'css' => 'text/css', 'js' => 'application/javascript', 'mjs' => 'application/javascript',
        'json' => 'application/json', 'map' => 'application/json', 'txt' => 'text/plain; charset=utf-8',
        'xml' => 'application/xml', 'svg' => 'image/svg+xml', 'png' => 'image/png',
        'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif', 'webp' => 'image/webp',
        'ico' => 'image/x-icon', 'avif' => 'image/avif', 'bmp' => 'image/bmp',
        'woff' => 'font/woff', 'woff2' => 'font/woff2',
        'ttf' => 'font/ttf', 'otf' => 'font/otf', 'eot' => 'application/vnd.ms-fontobject',
        'mp4' => 'video/mp4', 'webm' => 'video/webm', 'ogv' => 'video/ogg',
        'ogg' => 'audio/ogg', 'mp3' => 'audio/mpeg', 'wav' => 'audio/wav', 'pdf' => 'application/pdf',
    ];
    $ext   = strtolower(pathinfo($file, PATHINFO_EXTENSION));
    $ctype = $types[$ext] ?? 'application/octet-stream';
    $held  = qs_sb_open_file($file);
    if ($held === null) {
        qs_sb_deny(404, 'Not found');
    }
    // Open or read whole, it is this request's whatever takes its place: a restore never waits for somebody who receives it slowly.
    qs_project_door_leave();
    ['handle' => $handle, 'text' => $text, 'size' => $size, 'mtime' => $mtime] = $held;
    $etag  = qs_sb_etag($text, $size, $mtime);
    $isHead = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'HEAD';

    // Everything a 200, a 206 and a 304 all carry. Content-Length is NOT here:
    // it differs per outcome (the file, the range, or absent), and declaring it
    // early is how a 206 ends up announcing the size of the whole file.
    header('Content-Type: ' . $ctype);
    header('X-Content-Type-Options: nosniff');
    // `private`, never `public`: `public` invites ANY cache to store this, shared
    // proxies and CDNs included, and every asset here is a member's, so a shared
    // copy is one a non-member's request could be answered from.
    //
    // `private`, NOT `no-store`: a member's own browser holding an asset it was
    // entitled to fetch is fine and is the whole point of the ETag/Last-Modified
    // validators above. `no-store` would forbid that too, so every navigation
    // would refetch the bytes instead of answering 304 — a real cost paid for no
    // gain, since the thing being kept out is the SHARED cache and `private`
    // already keeps it out.
    header('Cache-Control: private, max-age=300');
    header('Accept-Ranges: bytes');
    header('ETag: ' . $etag);
    header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $mtime) . ' GMT');
    // A file served from a project's public/ shares this install's ORIGIN with
    // the panel and every other project, so a served document that runs script
    // runs it on that shared origin — able to read every project's localStorage
    // and act on /admin/ with a signed-in visitor's cookie. `.svg`
    // (image/svg+xml) carries script, and `.xml` (application/xml) can hold an
    // XHTML/SVG <script> a browser runs when the file is opened as a document.
    // Rather than enumerate the script-capable types (which rots), the rule is
    // inverted: everything gets the sandbox CSP EXCEPT the types that provably
    // cannot run web script on this origin. That is INERT MEDIA (images, fonts,
    // audio, video), and `.pdf` — whose JavaScript executes inside the viewer's
    // isolated API, never as web script with DOM/storage/fetch access, so the CSP
    // buys nothing there and a sandbox directive breaks some built-in PDF
    // viewers. The header on a passive subresource (a .css/.js a page loads) is
    // not enforced against the loading document, so applying it to those is
    // harmless.
    static $sandboxExemptExts = [
        // images
        'png', 'jpg', 'jpeg', 'gif', 'webp', 'ico', 'avif', 'bmp',
        // fonts
        'woff', 'woff2', 'ttf', 'otf', 'eot',
        // document viewer runs its own isolated JS, not web script (see above)
        'pdf',
    ];
    // Audio and video are inert as well, and told apart for the caller that wants the policy on
    // every kind: one opened by itself is a document that asks its own file again to play it, and
    // a browser asks it across origins when the sandbox gives the document an origin of its own.
    // So theirs lets the document load media of this origin and keep its origin. It still runs no
    // script: `allow-scripts` is not given, here or below.
    $played = in_array($ext, ['mp4', 'webm', 'ogv', 'ogg', 'mp3', 'wav'], true);
    // On a project's host the policy also says who may show the file in a frame, which X-Frame-Options says elsewhere: this
    // policy takes the place of the one init.php sent there for that (qs_send_framing()).
    $framing = qs_at_project_host() ? '; frame-ancestors ' . qs_frame_ancestors() : '';
    if ($played && $policyOnEveryKind) {
        header('Content-Security-Policy: default-src \'none\'; media-src \'self\'; style-src \'unsafe-inline\'; sandbox allow-same-origin' . $framing);
    } elseif ($policyOnEveryKind || !($played || in_array($ext, $sandboxExemptExts, true))) {
        header('Content-Security-Policy: default-src \'none\'; style-src \'unsafe-inline\'; sandbox' . $framing);
    }

    // ---- conditional request: is what the caller already has still current? ----
    if (qs_sb_not_modified($etag, $mtime)) {
        http_response_code(304);
        exit; // no body, and no Content-Length to contradict it
    }

    // ---- byte range ------------------------------------------------------------
    $range = qs_sb_parse_range($_SERVER['HTTP_RANGE'] ?? null, $size, $etag, $mtime);
    if ($range === 'unsatisfiable') {
        // The caller asked for bytes past the end. Tell it how long the file
        // actually is so it can ask again — that is what the '*' form is for.
        http_response_code(416);
        header('Content-Range: bytes */' . $size);
        header('Content-Length: 0');
        exit;
    }
    if (is_array($range)) {
        [$start, $end] = $range;
        http_response_code(206);
        header(sprintf('Content-Range: bytes %d-%d/%d', $start, $end, $size));
        // THE LENGTH OF THE RANGE, not of the file.
        header('Content-Length: ' . (string) ($end - $start + 1));
        if (!$isHead) {
            if ($text !== null) {
                echo substr($text, $start, $end - $start + 1);
            } else {
                qs_sb_emit_range($handle, $start, $end - $start + 1);
            }
        }
        exit;
    }

    header('Content-Length: ' . (string) $size);
    if (!$isHead) {
        if ($text !== null) {
            echo $text;
        } else {
            fpassthru($handle);
        }
    }
    exit;
}

/**
 * A file to send, by one opening of it: its size, its date and its bytes are those of one text, whatever takes its
 * place meanwhile (an edit replaces a file by another one, jsonIo.php). Asked one after the other of its name, they
 * could be those of two, and a browser would keep one cut at the length of the other.
 *
 * Up to QS_SB_ETAG_CONTENT_MAX the text is read whole and the file closed, before anything is sent: on Windows a file
 * that is open is not replaced, and whoever receives it slowly would keep an edit waiting. Above it, its handle.
 *
 * @return array{handle: resource|null, text: ?string, size: int, mtime: int}|null null when it can't be read
 */
function qs_sb_open_file(string $file): ?array {
    // On Windows a file being replaced can't be opened for an instant, nor read while it is written where it stands.
    for ($try = 0; $try < QS_SB_OPEN_TRIES; $try++) {
        $try === 0 || usleep(5000);
        $handle = @fopen($file, 'rb');
        $stat = $handle === false ? false : fstat($handle);
        if ($stat === false) {
            continue;
        }
        if ($stat['size'] > QS_SB_ETAG_CONTENT_MAX) {
            return ['handle' => $handle, 'text' => null, 'size' => $stat['size'], 'mtime' => $stat['mtime']];
        }
        $text = @stream_get_contents($handle);
        fclose($handle);
        if (is_string($text) && strlen($text) === $stat['size']) {
            return ['handle' => null, 'text' => $text, 'size' => $stat['size'], 'mtime' => $stat['mtime']];
        }
    }
    return null;
}

/**
 * The cache validator for a file. Strong in both forms — see
 * QS_SB_ETAG_CONTENT_MAX for why there are two and where the line sits.
 *
 * @param string|null $text the file's text, or null for one above that line
 */
function qs_sb_etag(?string $text, int $size, int $mtime): string {
    return $text !== null ? '"' . md5($text) . '"' : sprintf('"%x-%x"', $mtime, $size);
}

/**
 * Does the caller already hold this exact representation?
 *
 * If-None-Match decides alone when it is present: it compares a validator the
 * server chose, while If-Modified-Since compares a clock, and RFC 9110 gives
 * the entity tag precedence for exactly that reason. The comparison is the weak
 * one the spec requires for GET — `W/"x"` and `"x"` name the same
 * representation for caching purposes.
 */
function qs_sb_not_modified(string $etag, int $mtime): bool {
    $inm = $_SERVER['HTTP_IF_NONE_MATCH'] ?? null;
    if (is_string($inm) && trim($inm) !== '') {
        if (trim($inm) === '*') {
            return true;
        }
        foreach (explode(',', $inm) as $candidate) {
            $candidate = trim($candidate);
            if (strncmp($candidate, 'W/', 2) === 0) {
                $candidate = substr($candidate, 2);
            }
            if ($candidate === $etag) {
                return true;
            }
        }
        return false; // it named tags, none of them ours
    }
    $ims = $_SERVER['HTTP_IF_MODIFIED_SINCE'] ?? null;
    if (is_string($ims) && trim($ims) !== '') {
        $since = strtotime($ims);
        return $since !== false && $mtime <= $since;
    }
    return false;
}

/**
 * Resolve a Range header against a file of $size bytes.
 *
 * @return array{0:int,1:int}|string|null  [start,end] to answer with 206;
 *         'unsatisfiable' to answer 416; null to ignore the header and send the
 *         whole file with 200.
 *
 * The three answers are not interchangeable, and the difference is where range
 * implementations go wrong:
 *   - UNSATISFIABLE means the caller asked for a position past the end. Only
 *     that. It earns a 416.
 *   - INVALID (last byte before first, junk where a number belongs, a unit that
 *     is not bytes, more than one range) is not an error at all: the header is
 *     ignored and the whole file is sent, which is always a correct response to
 *     a GET.
 */
function qs_sb_parse_range(?string $header, int $size, string $etag, int $mtime) {
    if (!is_string($header) || trim($header) === '') {
        return null;
    }

    // If-Range: honour the Range only while the caller's copy still matches this
    // representation. If the file changed under it, the pieces it holds and the
    // piece it is asking for do not belong to the same file, and the whole file
    // is the only safe answer.
    $ifRange = $_SERVER['HTTP_IF_RANGE'] ?? null;
    if (is_string($ifRange) && trim($ifRange) !== '') {
        $ifRange = trim($ifRange);
        $stillValid = ($ifRange === $etag);
        if (!$stillValid) {
            $asDate = strtotime($ifRange);
            $stillValid = ($asDate !== false && $asDate === $mtime);
        }
        if (!$stillValid) {
            return null;
        }
    }

    if (strncasecmp($header, 'bytes=', 6) !== 0) {
        return null; // a range unit we do not implement
    }
    $spec = trim(substr($header, 6));
    if ($spec === '' || strpos($spec, ',') !== false || strpos($spec, '-') === false) {
        return null; // empty, multi-range (refused by design), or malformed
    }

    [$fromRaw, $toRaw] = explode('-', $spec, 2);
    $fromRaw = trim($fromRaw);
    $toRaw   = trim($toRaw);

    if ($fromRaw === '') {
        // Suffix form `bytes=-N`: the LAST N bytes, not the first N.
        if ($toRaw === '' || !ctype_digit($toRaw)) {
            return null;
        }
        $wanted = (int) $toRaw;
        if ($wanted <= 0 || $size === 0) {
            return 'unsatisfiable'; // `bytes=-0` names no bytes that exist
        }
        return [max(0, $size - $wanted), $size - 1]; // asking for more than there is = all of it
    }

    if (!ctype_digit($fromRaw)) {
        return null;
    }
    $start = (int) $fromRaw;
    if ($toRaw === '') {
        $end = $size - 1;            // open-ended `bytes=N-`
    } elseif (ctype_digit($toRaw)) {
        $end = (int) $toRaw;
        if ($end < $start) {
            return null;             // invalid, not unsatisfiable — ignore it
        }
        $end = min($end, $size - 1); // a request past the end is clamped, not refused
    } else {
        return null;
    }
    if ($start >= $size) {
        return 'unsatisfiable';      // also the whole answer for a zero-byte file
    }
    return [$start, $end];
}

/**
 * Write exactly $length bytes starting at $start.
 *
 * Seek and read — never readfile(), which would read the file from byte zero
 * and hand the client the whole thing under a header promising a slice of it.
 *
 * @param resource $fh the file, open
 */
function qs_sb_emit_range(mixed $fh, int $start, int $length): void {
    if ($start > 0) {
        fseek($fh, $start);
    }
    while ($length > 0 && !feof($fh)) {
        $buf = fread($fh, (int) min(QS_SB_STREAM_CHUNK, $length));
        if ($buf === false || $buf === '') {
            break;
        }
        echo $buf;
        $length -= strlen($buf);
        // Keep memory flat across a large range even if something upstream
        // started an output buffer.
        if (ob_get_level() > 0) {
            @ob_flush();
        }
        @flush();
    }
    fclose($fh);
}

/**
 * Emit surface-B response security headers for the HTML render.
 *
 * The policy itself is written in src/functions/contentSecurityPolicy.php, which
 * a built site also carries and calls: one writer, so that the preview and the
 * artifact a visitor reaches are protected alike. Read that file for why each
 * directive is the value it is, and in particular for why `connect-src` is
 * derived from the project's API registry rather than fixed at `'self'`.
 *
 * init.php already says who may show the answer in a frame (qs_send_framing());
 * `frame-ancestors` agrees with it, and on a project's own host, where no
 * X-Frame-Options is sent, it says it alone: the page's own origin and the panel's.
 * The install's own public/.htaccess adds X-Content-Type-Options.
 *
 * ⚠ Referrer-Policy is sent HERE, from PHP, for the reason a built site sends
 * it from PHP: a project's public/.htaccess sets it, but that file governs the
 * project's static directory, and a `/p/<projectId>/` PAGE is live-rendered
 * through the install's front controller instead. Without this line a built page
 * would carry a header its preview does not.
 *
 * @param string|null $projectPath The project being served; defaults to PROJECT_PATH.
 */
function qs_surface_b_send_headers(?string $projectPath = null): void {
    require_once SECURE_FOLDER_PATH . '/src/functions/contentSecurityPolicy.php';
    qs_send_content_security_policy($projectPath, qs_frame_ancestors());
    if (!headers_sent()) {
        header('Referrer-Policy: strict-origin-when-cross-origin');
    }
}

/**
 * The DEPLOYMENT's own page for a given deny status, or null.
 *
 * `SetEnv QS_ERROR_PAGE_404 /404.html` (per-vhost, or .htaccess on shared
 * hosting) lets a deployment back QuickSite's project-less status pages with
 * its own root-level files — the same declare-and-obey mechanism as
 * QS_PUBLIC_BASE_URL. Constraints, deliberately tight:
 *
 *   - root-relative path only, realpath-jailed to the DOCUMENT ROOT (the static
 *     passthrough's idiom) — a config value can never read outside the web root;
 *   - .html / .htm only, served via readfile — NEVER an include, so a config
 *     value can never become an execution or source-disclosure primitive;
 *   - anything invalid → error_log + null, and the caller degrades to the
 *     built-in generic page (a typo never breaks the deny).
 *
 * QuickSite ships NO files at the web root — "root stays free" holds; the
 * built-in page below remains the default when the deployment declares nothing.
 */
function qs_sb_error_page_file(int $status): ?string {
    $value = $_SERVER['QS_ERROR_PAGE_' . $status]
        ?? $_SERVER['REDIRECT_QS_ERROR_PAGE_' . $status]
        ?? '';
    if (!is_string($value) || $value === '') {
        return null;
    }
    $reject = static function (string $why) use ($value, $status): ?string {
        error_log("QuickSite: ignoring QS_ERROR_PAGE_{$status}='{$value}' — {$why}. Serving the generic page.");
        return null;
    };
    if ($value[0] !== '/' || strpos($value, "\0") !== false) {
        return $reject('must be a root-relative path under the document root');
    }
    $ext = strtolower(pathinfo($value, PATHINFO_EXTENSION));
    if ($ext !== 'html' && $ext !== 'htm') {
        return $reject('only .html/.htm files are served');
    }
    $docRoot = realpath($_SERVER['DOCUMENT_ROOT'] ?? '');
    if ($docRoot === false) {
        return $reject('document root unresolvable');
    }
    $real = realpath($docRoot . $value);
    if ($real === false || !is_file($real)) {
        return $reject('file not found');
    }
    $jail = rtrim($docRoot, '/\\') . DIRECTORY_SEPARATOR;
    $hay  = $real;
    if (DIRECTORY_SEPARATOR === '\\') { $jail = strtolower($jail); $hay = strtolower($hay); }
    if (strncmp($hay, $jail, strlen($jail)) !== 0) {
        return $reject('resolves outside the document root');
    }
    return $real;
}

/**
 * Refuse a surface-B request, then exit. The deployment's own page wins when
 * declared and valid (QS_ERROR_PAGE_<status>); the built-in minimal page
 * is the default.
 *
 * EVERY REFUSAL THAT NAMES AN ID HAPPENS PRE-INIT, through the one gate, so
 * every response an id-existence comparison could be built from is produced by
 * this function at the same point in the request. What still reaches it AFTER
 * init.php is the bare `/p/` backstop in public/p/index.php — no id, nothing to
 * compare — and the in-project asset / page 404s, which only a caller already
 * admitted to that project can reach. Those two carry init.php's own baseline
 * headers ahead of the ones set here, so their header ORDER differs from a
 * pre-init deny. That is accepted: neither can be reached for an id whose
 * existence is still secret. This function emits init.php's two baseline
 * security headers itself so the header SET is the same either way (init.php's
 * own header() calls are idempotent).
 *
 * That header symmetry is a courtesy, not the containment. Containment is that
 * "private" and "does not exist" are ONE code path: symmetry alone holds only
 * until one side gains a header of its own.
 *
 * A REFUSAL'S HEADERS DEPEND ON NOTHING BUT ITS STATUS. The cache trio below is
 * emitted unconditionally for exactly the reason above: an implementation of the
 * user interface may start a PHP session when it reads the gate's cookie, and
 * session_start()'s cache limiter emits
 * `Expires` / `Cache-Control` / `Pragma` on its own. Emitting them here too
 * means a caller holding a cookie and a caller holding none get the same
 * response — PHP's versions are simply overwritten in place, keeping their
 * position, so the ORDER matches as well. Without this the deny would carry
 * three extra headers for anyone who presented a cookie, and tell the signed-in
 * refusal from the anonymous one.
 */
function qs_sb_deny(int $status, string $message): void {
    if (!headers_sent()) {
        http_response_code($status);
        // Cache posture FIRST — that is where session_start() already put its
        // copies, and header() replaces in place, so declaring them in this
        // order makes both the with-session and without-session responses come
        // out identical. `no-store` alone is enough for a modern client; the
        // other two are the HTTP/1.0 belt PHP itself sends.
        header('Expires: Thu, 19 Nov 1981 08:52:00 GMT');
        header('Cache-Control: no-store');
        header('Pragma: no-cache');
        // Then init.php's two baseline security headers, in init.php's own
        // order, so a post-init deny (where init.php already sent these) ends
        // up with the same header ORDER as a pre-init deny that sends them
        // here. Same status, same body, same headers, same order.
        header('X-Content-Type-Options: nosniff');
        qs_send_framing();
        header('Content-Type: text/html; charset=utf-8');
    }
    $custom = qs_sb_error_page_file($status);
    if ($custom !== null) {
        readfile($custom);
        exit;
    }
    echo qs_sb_page($status, $message);
    exit;
}

/** The engine's own page for a refusal: its number and one sentence, then $more, markup of the engine's own, when there is some. */
function qs_sb_page(int $status, string $message, string $more = ''): string {
    $safe = htmlspecialchars($message, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return "<!doctype html><html lang=\"en\"><head><meta charset=\"utf-8\">"
       . "<title>{$status}</title></head><body style=\"font-family:system-ui,sans-serif;"
       . "max-width:32rem;margin:15vh auto;text-align:center;color:#333\">"
       . "<h1 style=\"font-size:3rem;margin:0\">{$status}</h1><p>{$safe}</p>{$more}</body></html>";
}
