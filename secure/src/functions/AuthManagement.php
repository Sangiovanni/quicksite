<?php
/**
 * Roles, memberships, permissions and CORS: the engine's own people functions.
 *
 * Who calls is the user interface's to say (userInterface.php). The accounts,
 * their passwords and their sessions are an implementation's, the shipped
 * example's by default (<secure>/user-examples/). What stays here is what the
 * engine still decides and keeps itself: the roles and what each grants, each
 * project's roster and its copy beside each account, the permission check, and
 * the CORS headers of the management API.
 */

require_once __DIR__ . '/opcacheHygiene.php';
// The user interface's contract, which the implementation's classes are written against: loaded here so that a
// script that requires this file alone (a command-line tool) can still read an account's record.
require_once __DIR__ . '/userInterface.php';
// What these functions read and change of an account: loadUsersConfig(),
// qs_user_record() and qs_users_mutate(), which hand a record over without a
// username or a password's hash.
require_once dirname(__DIR__, 2) . '/user-examples/engineAccess.php';

/**
 * The CORS settings of the management API: <secure>/management/config/cors.php,
 * made from its .example on a first request (public/init.php).
 *
 * While the file is missing, or says `enabled` false, no CORS header is sent and
 * no origin is refused here: a browser then lets no page of another origin read
 * an answer, and a command still needs the session's token, which such a page
 * cannot hold.
 *
 * @return array enabled, allowed_origins, allowed_methods, allowed_headers,
 *               max_age, and the optional keys handleCors() reads
 */
function qs_cors_config(): array {
    $configPath = SECURE_FOLDER_PATH . '/management/config/cors.php';
    if (!file_exists($configPath)) {
        return ['enabled' => false];
    }
    // Past the opcode cache, so an edit is seen by the next request.
    qs_opcache_invalidate($configPath);
    $config = require $configPath;
    return is_array($config) ? $config : ['enabled' => false];
}

/**
 * Load the roles configuration (roles.php: each role's rank and the categories it holds).
 *
 * Read once per request and kept for the rest of it, as loadCategoriesConfig() is: the
 * permission check, isValidRole() and the role lists ask for it many times in one
 * request, and it is the same file throughout. Each request reads it afresh, past
 * OPcache, so an edit to roles.php is seen by the next request. A missing file is not
 * kept: init.php makes it from its .example on a first request, after a `/p/` request's
 * gate may already have run.
 *
 * @return array Role definitions
 */
function loadRolesConfig(): array {
    static $roles = null;
    if ($roles !== null) {
        return $roles;
    }
    $configPath = SECURE_FOLDER_PATH . '/management/config/roles.php';

    if (!file_exists($configPath)) {
        return [];
    }

    // Past the opcode cache, so the request reads the file as it is now.
    qs_opcache_invalidate($configPath);

    $roles = require $configPath;
    return $roles;
}

/**
 * The ONLY global `access` values that GRANT. A global category declaring anything
 * else is denied by hasPermission — deliberately, so no future category can opt
 * into a target-independent global grant. ('none' is the explicit spelling of that
 * deny — a legal declaration that never grants. No category declares it today: the
 * `disabled` category that did was deleted with the three role
 * commands it held. The deny is not a branch, it is this allowlist's fail-closed
 * default, so it still covers any category that declares a value by mistake.)
 *
 * RETIRED — 'owner'. It resolved as resolveEffectiveRole($user) === 'owner',
 * which returns the role on the user's selected project or else the first cached
 * project where their membership is real — i.e. "owns ANY project anywhere",
 * TARGET-INDEPENDENT. Since `projects.create` is access 'any', any account minted
 * that ownership in a single call — a privilege escalation. Authority in this
 * model is per-project only (no superadmin, no global tier), so a global category
 * can only sanely be "any authenticated user" or "nobody"; anything
 * installation-wide (applying an update, the served-project pointer) is
 * operator/CLI-side — a shell on
 * the server is that side, and has no HTTP surface to gate. Do not reintroduce a
 * value here without a global authority PRINCIPAL to gate on — there isn't one.
 */
const QS_GLOBAL_ACCESS_GRANTING = ['any'];

/**
 * Load the command CATEGORY map (categories.php — the trust-coherent authz map).
 * category => ['scope'=>'project'|'global', 'access'?=>'any'|'none', 'commands'=>[]].
 *
 * Read once per request and kept for the rest of it: the permission check, the role
 * lists, help and the dispatcher ask for it many times in one request (an editor load
 * asks about every command), and it is the same file throughout. Each request reads it
 * afresh, past OPcache, so an edit to categories.php is seen by the next request. A
 * long-running process (a setup tool, a CLI script) that changes categories.php while
 * it runs is not a case this serves: it keeps the map it read first.
 *
 * @return array
 */
function loadCategoriesConfig(): array {
    static $categories = null;
    if ($categories !== null) {
        return $categories;
    }
    $configPath = SECURE_FOLDER_PATH . '/management/config/categories.php';

    if (!file_exists($configPath)) {
        return [];
    }

    // Past the opcode cache, so the request reads the file as it is now.
    qs_opcache_invalidate($configPath);

    $categories = require $configPath;
    return $categories;
}

/**
 * Load a project's members.json (AUTHORITATIVE for access).
 * Defensive single-segment guard on $project; empty on anything unsafe.
 *
 * @return array ['owner'=>?string,'members'=>[uid=>['role'=>..]]]
 */
function loadProjectMembers(string $project): array {
    if ($project === '' || strpbrk($project, "/\\") !== false || strpos($project, '..') !== false) {
        return ['members' => []];
    }
    $path = SECURE_FOLDER_PATH . '/projects/' . $project . '/config/members.json';
    if (!is_file($path)) {
        return ['members' => []];
    }
    $data = json_decode(file_get_contents($path), true);
    return is_array($data) ? $data : ['members' => []];
}

/**
 * A user's authoritative role on a project (members.json, never the account's
 * `projects` cache).
 *
 * @return string|null role name, or null if the user is not a member
 */
function getUserRoleForProject(string $userId, string $project): ?string {
    $members = loadProjectMembers($project);
    return $members['members'][$userId]['role'] ?? null;
}

/**
 * Does this entry of an account's `projects` cache describe a REAL membership?
 * The status mirror: entries carry `status` (pending_invite | pending_request
 * | member | refused | removed | deleted). Only 'member' entries may feed the
 * membership iterators below; an entry with no status is by definition a
 * membership (readers default missing keys). This is a cheap
 * pre-filter only — the AUTHORITATIVE members.json check stays the real gate.
 */
function qs_cache_entry_is_member($entry): bool {
    return !is_array($entry) || (($entry['status'] ?? 'member') === 'member');
}

// A project's name and how it is shown (qs_project_display_name, qs_project_label):
// read from the project's own name file whenever it is shown, never cached here.
require_once __DIR__ . '/projectIdentity.php';

/**
 * THE canonical members.json birth-write — mint a fresh trust file for a
 * just-created project directory with $ownerId as the SOLE owner: no other
 * members, no pending invitations, join_policy closed (via
 * reader default). This is the SINGLE birth-write path shared by createProject,
 * cloneProject and importProject, so a cloned/imported project can NEVER inherit
 * or accept a foreign members.json (a clone hijack): whatever roster
 * an archive or source folder carried is discarded — the CALLER owns the copy.
 *
 * Distinct from qs_members_mutate: this CREATES the file (mutate aborts on a
 * missing file). Byte format is identical to mutate's swap (JSON_PRETTY_PRINT |
 * JSON_UNESCAPED_SLASHES + trailing \n) so the invariant backstop accepts every
 * later mutation. A null/empty owner cannot satisfy the single-owner invariant —
 * the write is refused (the caller surfaces a 500 rather than mint an ownerless,
 * inaccessible project).
 *
 * @param string      $projectPath absolute path to the project dir (…/projects/<id>)
 * @param string|null $ownerId     the caller's user id — the sole owner
 * @return bool true on write, false on empty owner / mkdir / write failure
 */
function qs_project_birth_write_members(string $projectPath, ?string $ownerId): bool {
    if ($ownerId === null || $ownerId === '') {
        return false;
    }
    $configDir = $projectPath . '/config';
    if (!is_dir($configDir) && !mkdir($configDir, 0755, true) && !is_dir($configDir)) {
        return false;
    }
    $membersData = [
        'owner'   => $ownerId,
        'members' => [$ownerId => ['role' => 'owner']],
    ];
    // Encode checked before the write, same rule as qs_members_mutate. The
    // owner id is session-derived here, so nothing unrepresentable can reach
    // this today — it is checked anyway because a birth-write that silently
    // produced a one-byte roster would mint an inaccessible project, and two
    // boundaries making the same decision differently is where the next defect
    // grows.
    $json = json_encode($membersData, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        error_log('qs_project_birth_write_members: refusing to mint an unencodable roster for '
            . $projectPath . ' (' . json_last_error_msg() . ')');
        return false;
    }
    $bytes = file_put_contents($configDir . '/members.json', $json . "\n", LOCK_EX);
    if ($bytes === false) {
        return false;
    }
    // A roster was born: every account's dashboard repair scans again (qs_membership_repair_account()).
    qs_membership_token_bump();
    return true;
}

/**
 * The PUBLIC reference for a user in shared output: `{user_id, name}` — and
 * NOTHING else. Every membership response that names a user builds the
 * reference through here, so the PRIVATE username structurally cannot leak
 * into output visible to other users (the privacy rule).
 * Unresolvable id (deleted account) → name null.
 *
 * @param array|null $usersCfg optional preloaded loadUsersConfig() (loop callers)
 */
function qs_public_user_ref(?string $userId, ?array $usersCfg = null): array {
    $ref = ['user_id' => $userId, 'name' => null];
    if ($userId === null || $userId === '') {
        return $ref;
    }
    $users = $usersCfg ?? loadUsersConfig();
    $name = $users['users'][$userId]['name'] ?? null;
    if (is_string($name) && $name !== '') {
        $ref['name'] = $name;
    }
    return $ref;
}

/**
 * Is this raw note something JSON cannot store?
 *
 * members.json is JSON, and json_encode() returns false on invalid UTF-8. The
 * writer now refuses such a roster outright, but a 400 naming the offending
 * FIELD is a far better answer than a generic refusal from the storage layer —
 * so the note-carrying commands check here first and the writer stays a
 * backstop.
 *
 * Deliberately a separate predicate rather than folding the condition into
 * qs_clean_note: that function returns null for "absent", and conflating
 * "you sent nothing" with "you sent something unstorable" would answer
 * 'Required field' for a field that WAS supplied (mandatory-note commands) or
 * silently drop it (optional-note commands). Both are worse than a specific
 * error. A non-string is NOT "invalid" here — that is simply an absent note,
 * which qs_clean_note already handles.
 */
function qs_note_encoding_invalid($note): bool {
    return is_string($note) && $note !== '' && !mb_check_encoding($note, 'UTF-8');
}

/**
 * Membership notes (invitation note, removal reason, …): trim, strip control
 * bytes (same rule as display names — byte-wise strip is UTF-8-safe), cap at
 * 500 chars. Empty → null (callers omit the key entirely).
 *
 * NEVER RETURNS INVALID UTF-8. Callers should refuse such a note
 * earlier via qs_note_encoding_invalid() so the caller learns which field was
 * at fault; this fails closed for any that do not, so the value cannot reach
 * json_encode. The control-strip alone was not enough: it removes bytes
 * 0x00-0x1F and 0x7F, and every invalid UTF-8 sequence is made of bytes at or
 * above 0x80. Nor is mb_substr the guard: it substitutes such bytes, which
 * would keep the note, altered, instead of refusing it.
 */
function qs_clean_note($note): ?string {
    if (!is_string($note)) {
        return null;
    }
    if ($note !== '' && !mb_check_encoding($note, 'UTF-8')) {
        return null;
    }
    $note = preg_replace('/[\x00-\x1F\x7F]/', '', mb_substr(trim($note), 0, 500));
    return ($note === '' || $note === null) ? null : $note;
}

/**
 * The members.json INVARIANT BACKSTOP — the conditions that must hold
 * before qs_members_mutate is allowed to write. members.json IS access control;
 * a buggy caller must abort loudly rather than corrupt it.
 *
 * @return string|null a human-readable violation, or null when the data is sound
 */
function qs_members_invariant_violation(array $data): ?string {
    $owner = $data['owner'] ?? null;
    if (!is_string($owner) || $owner === '') {
        return 'owner must be a non-empty string';
    }
    $members = $data['members'] ?? null;
    if (!is_array($members)) {
        return 'members must be a map';
    }
    if (($members[$owner]['role'] ?? null) !== 'owner') {
        return "the owner field must reference a member holding role 'owner'";
    }
    $ownerCount = 0;
    foreach ($members as $uid => $entry) {
        $role = is_array($entry) ? ($entry['role'] ?? null) : null;
        if (!is_string($role) || !isValidRole($role)) {
            return "member '{$uid}' has an invalid role";
        }
        if ($role === 'owner') {
            $ownerCount++;
        }
    }
    if ($ownerCount !== 1) {
        return "exactly one member must hold role 'owner' (found {$ownerCount})";
    }
    // Nothing reads `visibility`: a roster that holds one is still held to its two values.
    $visibility = $data['visibility'] ?? 'private';
    if (!in_array($visibility, ['private', 'public'], true)) {
        return 'visibility must be private|public';
    }
    // join_policy gates the self-service request lane. Absent = closed
    // (readers default); when present it must be a valid enum value.
    $joinPolicy = $data['join_policy'] ?? 'closed';
    if (!in_array($joinPolicy, ['closed', 'open'], true)) {
        return 'join_policy must be closed|open';
    }
    $invitations = $data['invitations'] ?? [];
    if (!is_array($invitations)) {
        return 'invitations must be a map';
    }
    foreach ($invitations as $uid => $inv) {
        if (isset($members[$uid])) {
            return "invitation for '{$uid}' collides with an existing member (pending must never grant)";
        }
        $role = is_array($inv) ? ($inv['role'] ?? null) : null;
        if (!is_string($role) || !isValidRole($role) || roleRank($role) >= 6) {
            return "invitation for '{$uid}' has an invalid role";
        }
        if (!in_array($inv['direction'] ?? null, ['invite', 'request'], true)) {
            return "invitation for '{$uid}' has an invalid direction";
        }
        $by = $inv['by'] ?? null;
        if (!is_string($by) || $by === '') {
            return "invitation for '{$uid}' lacks its sponsor";
        }
        // The mandatory-note rule is STRUCTURAL for the request
        // direction — a join-request or member proposal always carries its
        // reason/vouch (by design: a join-request carries a mandatory note).
        if (($inv['direction'] ?? null) === 'request') {
            $note = $inv['note'] ?? null;
            if (!is_string($note) || $note === '') {
                return "request entry for '{$uid}' lacks its mandatory note";
            }
        }
    }
    return null;
}

/**
 * Serialized read-modify-write on a project's members.json — THE members.json
 * writer (the membership mirror of qs_users_mutate). createProject's
 * birth-write stays inline (file CREATION in a just-minted dir — different
 * contract); every LATER mutation comes through here.
 *
 * Contract:
 *  - Single-segment guard on $project (self-defending primitive).
 *  - Per-project flock sidecar `members.json.lock`, fresh in-lock read.
 *  - ABORTS on missing/corrupt file — never conjures or clobbers the authority
 *    file (a broken members.json surfaces as an error, not a silent rebuild).
 *  - Callback returns false → abort, nothing written ($failure stays null so
 *    the caller can tell its own abort from an infrastructure failure).
 *  - INVARIANT BACKSTOP before write (qs_members_invariant_violation) —
 *    violation = abort + error_log, never a silent repair.
 *  - ENCODE CHECK before write — an unrepresentable roster aborts rather than
 *    truncating the authority file (see the check itself).
 *  - temp + rename atomic swap; byte format identical to createProject's
 *    birth-write (JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES + trailing \n).
 *  - After a write, every account's dashboard repair is dropped
 *    (qs_membership_token_bump()), as after a birth-write.
 *
 * @param callable    $fn      function(array &$data): mixed — full decoded
 *                             members.json by reference; false aborts.
 * @param string|null $failure OUT: null | 'invalid_project' | 'missing' |
 *                             'lock' | 'corrupt' | 'invariant' | 'encode' |
 *                             'write'
 * @return mixed the callback's return value, or false on abort/failure
 */
function qs_members_mutate(string $project, callable $fn, ?string &$failure = null) {
    $failure = null;
    if ($project === '' || strpbrk($project, "/\\") !== false || strpos($project, '..') !== false) {
        $failure = 'invalid_project';
        return false;
    }
    $path = SECURE_FOLDER_PATH . '/projects/' . $project . '/config/members.json';
    if (!is_file($path)) {
        $failure = 'missing';
        return false;
    }
    $lock = @fopen($path . '.lock', 'c');
    if ($lock === false) {
        $failure = 'lock';
        return false;
    }
    flock($lock, LOCK_EX);
    try {
        $raw = @file_get_contents($path); // fresh in-lock read
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($data) || !is_array($data['members'] ?? null)) {
            $failure = 'corrupt';
            return false;
        }
        $result = $fn($data);
        if ($result === false) {
            return false;
        }
        $violation = qs_members_invariant_violation($data);
        if ($violation !== null) {
            error_log("qs_members_mutate: refusing to write members.json for '{$project}' — {$violation}");
            $failure = 'invariant';
            return false;
        }
        // The encode MUST be checked before anything is written. json_encode
        // returns false on a value it cannot represent (invalid UTF-8, or a
        // structure past the depth limit), and `false . "\n"` is the single
        // byte "\n" — which file_put_contents writes happily and reports as a
        // SUCCESS of 1 byte, so a `=== false` check on the write alone does not
        // catch it. The rename then commits, this function returns the
        // callback's value, and the caller reports success while members.json —
        // which IS access control — has been replaced by a newline. Every later
        // mutation then fails 'corrupt', so the roster cannot even be repaired
        // through the API. (The sessions writer above has the same check.)
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            error_log("qs_members_mutate: refusing to write members.json for '{$project}' — "
                . 'the roster could not be encoded (' . json_last_error_msg() . ')');
            $failure = 'encode';
            return false;
        }
        $content = $json . "\n";
        $tmp = $path . '.tmp' . getmypid();
        if (file_put_contents($tmp, $content, LOCK_EX) === false) {
            @unlink($tmp);
            $failure = 'write';
            return false;
        }
        if (!@rename($tmp, $path)) {
            // Windows: a transient sharing violation (AV scan) can fail the swap once.
            usleep(50000);
            if (!@rename($tmp, $path)) {
                @unlink($tmp);
                $failure = 'write';
                return false;
            }
        }
        // A roster changed: every account's dashboard repair scans again (qs_membership_repair_account()).
        qs_membership_token_bump();
        return $result;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/**
 * Map a qs_members_mutate infrastructure $failure to an HTTP triple
 * [status, code, message]. Marker-scoped commands use it directly
 * (the dispatcher already proved the project exists — a missing/corrupt file
 * there is an integrity fault). Self-service commands must translate
 * 'missing' to their UNIFORM not-found response BEFORE calling this (a
 * nonexistent project must be indistinguishable from "no invitation").
 */
function qs_members_failure_http(?string $failure): array {
    if ($failure === 'invalid_project') {
        return [400, 'project.invalid', 'Invalid project identifier'];
    }
    if ($failure === 'missing' || $failure === 'corrupt' || $failure === 'invariant') {
        return [500, 'members.integrity', 'The project membership file is missing or unsound; refusing to operate on it'];
    }
    if ($failure === 'encode') {
        // Caused by request DATA, not by a broken install: a field carried
        // something JSON cannot represent. 400 so the caller can fix the input
        // — qs_clean_note refuses these at the boundary, so reaching here means
        // an unvalidated field found a new way in, and the roster is intact.
        return [400, 'validation.unencodable', 'A submitted value could not be stored; check the text encoding'];
    }
    return [500, 'server.file_write_failed', 'Failed to persist the membership change'];
}

/**
 * One entry of a user's `projects` cache for a live membership state: 'member', 'pending_invite'
 * or 'pending_request'. It carries no project name — a name is read from the project when it is
 * shown, so a rename reaches every list at once. A terminal notice ('refused', 'removed',
 * 'deleted') is built by its writer and keeps the name the person saw when it happened: a record
 * of the event, and for a deleted project the only copy left.
 */
function qs_membership_mirror_entry(string $status, string $date): array {
    return $status === 'member'
        ? ['created' => $date, 'status' => 'member']
        : ['status' => $status, 'at' => $date];
}

/**
 * The notice a member entry carries when the person's own join request was approved: the one
 * notice that is good news. It is not terminal: dismissing it takes the mark off and leaves the
 * membership as it is.
 */
const QS_MEMBERSHIP_APPROVED = 'approved';

/** The member entry an approved join request writes: a member entry with the approved notice on it. */
function qs_membership_approved_entry(string $date): array {
    return qs_membership_mirror_entry('member', $date) + ['notice' => QS_MEMBERSHIP_APPROVED];
}

/** Does this cache entry carry the approved notice (a member entry marked by approveJoinRequest)? */
function qs_membership_has_approved_notice($entry): bool {
    return is_array($entry) && qs_cache_entry_is_member($entry) && ($entry['notice'] ?? null) === QS_MEMBERSHIP_APPROVED;
}

/**
 * The notice a member entry carries when someone else changed the person's role in the project
 * (changeMemberRole, and transferOwnership for the new owner). It is the entry's `role_change` field:
 * `from` the role the person was last told of, `to` the role the latest change gave, `by` the account
 * that made the latest change, `at` its date. Like the approved notice it is a mark on a live member
 * entry, and the two can wait side by side; dismissing it takes the mark off and leaves the membership
 * as it is. members.json keeps no record of it, so no repair ever adds one.
 */
const QS_MEMBERSHIP_ROLE_CHANGED = 'role_changed';

/** The role notice a cache entry carries (a member entry with a sound `role_change`), or null. */
function qs_membership_role_change($entry): ?array {
    if (!is_array($entry) || !qs_cache_entry_is_member($entry) || !is_array($entry['role_change'] ?? null)) {
        return null;
    }
    $c = $entry['role_change'];
    foreach (['from', 'to', 'by', 'at'] as $field) {
        if (!is_string($c[$field] ?? null) || $c[$field] === '') {
            return null;
        }
    }
    if (!isValidRole($c['from']) || !isValidRole($c['to']) || $c['from'] === $c['to']) {
        return null;
    }
    return ['from' => $c['from'], 'to' => $c['to'], 'by' => $c['by'], 'at' => $c['at']];
}

/**
 * Tell a member that their role in a project changed: the role notice on their own cache entry. The
 * notice says what changed since the person was last told: a second change before they dismiss it
 * keeps the first `from` and takes the latest `to`, `by` and date, and a change back to that first
 * role takes the notice away. A change the person made themselves ($by null: the departing owner of
 * a transfer) tells them nothing, and takes away a role notice still waiting, since they chose the
 * role they hold. An entry that is no member entry while the roster lists the person as a member
 * becomes one (the repair's rule).
 *
 * Secondary, like every mirror write: members.json has already changed, and a failure is the
 * caller's to log.
 *
 * @param string|null $by the account that made the change; null when the person made it themselves
 * @return bool false only when the write failed; true when it was written or there was nothing to write
 */
function qs_membership_note_role_change(string $userId, string $project, string $from, string $to, ?string $by): bool {
    $today = date('Y-m-d');
    $nothing = false;
    $written = qs_users_mutate(function (array &$cfg) use ($userId, $project, $from, $to, $by, $today, &$nothing) {
        if (!isset($cfg['users'][$userId])) {
            $nothing = true; // an account the registry no longer has: nobody to tell
            return false;
        }
        $current = $cfg['users'][$userId]['projects'][$project] ?? null;
        $isMember = is_array($current) && ($current['status'] ?? 'member') === 'member';
        if ($by === null) {
            if (!$isMember || !array_key_exists('role_change', $current)) {
                $nothing = true;
                return false;
            }
            unset($cfg['users'][$userId]['projects'][$project]['role_change']);
            return true;
        }
        $entry = $isMember ? $current : qs_membership_mirror_entry('member', $today);
        $earlier = qs_membership_role_change($entry);
        $first = $earlier !== null ? $earlier['from'] : $from;
        unset($entry['role_change']);
        if ($first !== $to) {
            $entry['role_change'] = ['from' => $first, 'to' => $to, 'by' => $by, 'at' => $today];
        }
        if ($entry === $current) {
            $nothing = true;
            return false;
        }
        $cfg['users'][$userId]['projects'][$project] = $entry;
        return true;
    });
    return $written === true || $nothing;
}

/**
 * Write ONE entry of a user's `projects` cache (the status mirror) through the
 * qs_users_mutate() — the single mirror-write path for the membership commands
 * $entry null = remove the entry. Mirror writes are SECONDARY: the failure
 * mode, by design, is silent success + error_log at the caller (access stays
 * correct by construction — members.json already committed;
 * reconcileMemberships heals).
 *
 * @return bool true when the cache write committed
 */
function qs_membership_cache_set(string $userId, string $project, ?array $entry): bool {
    $result = qs_users_mutate(function (array &$cfg) use ($userId, $project, $entry) {
        if (!isset($cfg['users'][$userId])) {
            return false;
        }
        if ($entry === null) {
            unset($cfg['users'][$userId]['projects'][$project]);
        } else {
            $cfg['users'][$userId]['projects'][$project] = $entry;
        }
        return true;
    });
    return $result === true;
}

/**
 * The statuses of a terminal notice in a user's `projects` cache: a refusal, a removal, a deleted
 * project. members.json keeps no record of them, so no repair rebuilds or prunes one. The approved
 * notice and the role notice are not among them: each is a mark on a live member entry
 * (QS_MEMBERSHIP_APPROVED, QS_MEMBERSHIP_ROLE_CHANGED).
 */
const QS_MEMBERSHIP_NOTICES = ['refused', 'removed', 'deleted'];

/**
 * Can a repair trust this roster (loadProjectMembers())? A sound members.json always has an owner
 * and a members map that is not empty (qs_members_invariant_violation()); anything else is a file
 * that is missing, corrupt or unreadable, and a repair never prunes a membership off a failed read.
 */
function qs_membership_roster_readable(array $members): bool {
    return is_array($members['members'] ?? null) && $members['members'] !== [] && !empty($members['owner']);
}

/**
 * The status each user's cache entry mirrors for one project, from its roster: 'member' for each
 * member, 'pending_invite' for an invitation, 'pending_request' for the user's own join request. A
 * sponsored proposal (a request someone else made for the user) was never theirs to see: no status,
 * as for a user the roster does not list.
 *
 * @param array $members a readable roster (qs_membership_roster_readable())
 * @return array<string, string> user id => status
 */
function qs_membership_desired_statuses(array $members): array {
    $desired = [];
    foreach ($members['members'] as $uid => $entry) {
        $desired[(string)$uid] = 'member';
    }
    $invitations = $members['invitations'] ?? [];
    foreach (is_array($invitations) ? $invitations : [] as $uid => $inv) {
        $uid = (string)$uid;
        if (isset($desired[$uid])) {
            continue; // a member already; invitation ∩ member is a backstop violation anyway
        }
        $direction = is_array($inv) ? ($inv['direction'] ?? 'invite') : 'invite';
        if ($direction === 'invite') {
            $desired[$uid] = 'pending_invite';
        } elseif ($direction === 'request' && is_array($inv) && ($inv['by'] ?? null) === $uid) {
            $desired[$uid] = 'pending_request';
        }
    }
    return $desired;
}

/**
 * The cache entry a user holds for one project once repaired, from the entry they hold ($current,
 * null when none) and the status their roster gives them ($status, null when it lists them in no
 * engaged state). An engaged status gets its mirror entry, keeping the date the current entry
 * carries (`created` on a member entry, `at` on a pending one); a member keeps the approved notice
 * and the role notice the entry carries, and no repair ever adds one (members.json keeps no record
 * of either); with no status a terminal notice is kept, and anything else, a member or pending entry
 * the roster contradicts, is dropped (null), its notices with it. The one rule of
 * reconcileMemberships (per project), qs_membership_sync_account() (per account), a switch of the
 * edited project (qs_admin_set_selected_project()) and the inbox (qs_membership_list_invitations()).
 */
function qs_membership_reconciled_entry($current, ?string $status, string $today): ?array {
    if ($status !== null) {
        $want = qs_membership_mirror_entry($status, $today);
        $dateKey = $status === 'member' ? 'created' : 'at';
        if (is_array($current) && isset($current[$dateKey]) && is_string($current[$dateKey])) {
            $want[$dateKey] = $current[$dateKey];
        }
        if ($status === 'member' && qs_membership_has_approved_notice($current)) {
            $want['notice'] = QS_MEMBERSHIP_APPROVED;
        }
        if ($status === 'member' && ($change = qs_membership_role_change($current)) !== null) {
            $want['role_change'] = $change;
        }
        return $want;
    }
    $currentStatus = is_array($current) ? ($current['status'] ?? 'member') : 'member';
    return in_array($currentStatus, QS_MEMBERSHIP_NOTICES, true) ? $current : null;
}

/**
 * Repair ONE account's `projects` cache from every project's members.json: the rule above, per
 * account. The header's project menu reads this cache (getUserProjectIds()), so a membership whose
 * mirror write was lost, a roster edited by hand or a cascade that failed would otherwise keep a
 * project out of the menu.
 *
 * Every project folder is read. A roster that lists the account in an engaged state gets its
 * mirror entry (its date kept); an entry a readable roster contradicts is dropped, and so is a member
 * or pending entry of a project whose folder is gone; a notice is always kept. A project whose
 * members.json cannot be read keeps whatever entry the account holds for it. One qs_users_mutate() write,
 * only when something differs; selected_project and every other field are left alone.
 *
 * @param int|null $now the clock (the date of a new entry); time() when null
 * @return bool|null true when the cache was written, false when it already agreed, null when the
 *                   account has no entry, its cache is not a map, or the write failed
 */
function qs_membership_sync_account(string $userId, ?int $now = null): ?bool {
    $today = date('Y-m-d', $now ?? time());
    // The authority, read outside the accounts' lock, as reconcileMemberships reads it: for each
    // readable roster, the account's status there (null when it lists the account in none).
    $readable = [];
    foreach (glob(SECURE_FOLDER_PATH . '/projects/*', GLOB_ONLYDIR) ?: [] as $dir) {
        $project = basename($dir);
        $members = loadProjectMembers($project);
        if (qs_membership_roster_readable($members)) {
            $readable[$project] = qs_membership_desired_statuses($members)[$userId] ?? null;
        }
    }
    $agreed = false;
    $written = qs_users_mutate(function (array &$cfg) use ($userId, $readable, $today, &$agreed) {
        if (!isset($cfg['users'][$userId])) {
            return false;
        }
        $copy = $cfg['users'][$userId]['projects'] ?? [];
        if (!is_array($copy)) {
            return false; // not a map: nothing a repair can merge into
        }
        $next = [];
        foreach ($copy as $project => $current) {
            $project = (string)$project;
            if (array_key_exists($project, $readable)) {
                $want = qs_membership_reconciled_entry($current, $readable[$project], $today);
            } elseif (qs_membership_project_gone($project)) {
                // The folder is gone, and the roster with it.
                $want = qs_membership_reconciled_entry($current, null, $today);
            } else {
                $want = $current; // a roster that cannot be read, or a key that is no folder name: left alone
            }
            if ($want !== null) {
                $next[$project] = $want;
            }
        }
        foreach ($readable as $project => $status) {
            if ($status !== null && !array_key_exists((string)$project, $next)) {
                $next[(string)$project] = qs_membership_reconciled_entry(null, $status, $today);
            }
        }
        if ($next === $copy) {
            $agreed = true;
            return false;
        }
        $cfg['users'][$userId]['projects'] = $next;
        return true;
    });
    if ($agreed) {
        return false;
    }
    return $written === true ? true : null;
}

/**
 * Whether a key of an account's `projects` cache names a project folder that is gone: a folder name
 * (one segment, no `..`) with no folder of that name. A key that is no folder name is not judged.
 */
function qs_membership_project_gone(string $project): bool {
    return $project !== '' && strpbrk($project, "/\\") === false && strpos($project, '..') === false
        && !is_dir(SECURE_FOLDER_PATH . '/projects/' . $project);
}

/**
 * The reconcile of ONE project, applied to the accounts' records: every account's entry for $project
 * brought to what its roster gives it ($desired, qs_membership_desired_statuses()), by the one rule
 * (qs_membership_reconciled_entry()): an engaged status gets its mirror entry (added or healed), a
 * notice is kept, an entry the roster contradicts is pruned. The rule of reconcileMemberships and of
 * the operator's `reconcile-memberships`, which calls it for every project.
 *
 * @param array $cfg the records as qs_users_mutate() hands them, changed in place
 * @return array{counts: array<string, int>, changes: array<int, array{account: string, project: string, from: ?string, to: ?string, before: mixed, after: ?array}>}
 *         each change: the entry's status before and after (null: no entry), and the entries themselves
 */
function qs_membership_reconcile_users(array &$cfg, string $project, array $desired, string $today): array {
    $counts = [
        'members'               => 0,
        'pending_invites'       => 0,
        'pending_requests'      => 0,
        'added'                 => 0,
        'healed'                => 0,
        'pruned_stale'          => 0,
        'preserved_tombstones'  => 0,
    ];
    $changes = [];
    foreach ($cfg['users'] as $uid => &$u) {
        $uid = (string)$uid;
        $has = isset($u['projects'][$project]);
        $current = $has ? $u['projects'][$project] : null;
        $from = $has ? (is_array($current) ? (string)($current['status'] ?? 'member') : 'member') : null;
        // The one rule: an engaged status gets its mirror entry with the entry's informational date
        // kept (`created`, `at`) and any name an older entry carried dropped; with no status a
        // notice is preserved and a stale positive is pruned (null).
        $want = qs_membership_reconciled_entry($current, $desired[$uid] ?? null, $today);

        if (isset($desired[$uid])) {
            // The roster lists this user in an engaged state: the cache must match it (heal the
            // status; add if missing).
            if ($current !== $want) {
                if (!$has) {
                    $counts['added']++;
                } else {
                    $counts['healed']++;
                }
                $u['projects'][$project] = $want;
                $changes[] = ['account' => $uid, 'project' => $project, 'from' => $from, 'to' => $want['status'], 'before' => $current, 'after' => $want];
            }
            if ($want['status'] === 'member')          { $counts['members']++; }
            elseif ($want['status'] === 'pending_invite') { $counts['pending_invites']++; }
            elseif ($want['status'] === 'pending_request'){ $counts['pending_requests']++; }
            continue;
        }

        // The roster does not list this user for this project.
        if (!$has) {
            continue;
        }
        if ($want !== null) {
            // A notice no roster can rebuild: preserved.
            $counts['preserved_tombstones']++;
        } else {
            // A stale positive (member or pending the roster contradicts): pruned.
            unset($u['projects'][$project]);
            $counts['pruned_stale']++;
            $changes[] = ['account' => $uid, 'project' => $project, 'from' => $from, 'to' => null, 'before' => $current, 'after' => null];
        }
    }
    unset($u);
    return ['counts' => $counts, 'changes' => $changes];
}

/**
 * Reconcile every account's entry for ONE project against its roster, in one qs_users_mutate() write
 * (the write is made even when nothing differs). A roster that cannot be
 * read is never reconciled against: pruning every membership off a failed read would be the defect.
 * With $dryRun, the records are read (loadUsersConfig()) and nothing is written.
 *
 * @return array{ok: bool, error?: string, counts?: array<string, int>, changes?: array}
 *         `error` is `members.unreadable` or `write_failed`
 */
function qs_membership_reconcile_project(string $project, bool $dryRun = false, ?string $today = null): array {
    $members = loadProjectMembers($project);
    if (!qs_membership_roster_readable($members)) {
        return ['ok' => false, 'error' => 'members.unreadable'];
    }
    $today = $today ?? date('Y-m-d');
    $desired = qs_membership_desired_statuses($members);
    if ($dryRun) {
        $cfg = loadUsersConfig();
        return ['ok' => true] + qs_membership_reconcile_users($cfg, $project, $desired, $today);
    }
    $result = null;
    $written = qs_users_mutate(function (array &$cfg) use ($project, $desired, $today, &$result) {
        $result = qs_membership_reconcile_users($cfg, $project, $desired, $today);
        return true;
    });
    if ($written !== true || $result === null) {
        return ['ok' => false, 'error' => 'write_failed'];
    }
    return ['ok' => true] + $result;
}

/**
 * Mark, in every account, the entry of a project whose folder is gone (qs_membership_project_gone())
 * as deleteProject's cascade marks it: a member or pending entry becomes the `deleted` notice, dated
 * today. The cascade names the project by its display name, which went with the folder; the id
 * stands in for it, as the cascade's own does for an account that only asked to join. A notice is
 * kept as it is. One qs_users_mutate() write, only when something is marked; with $dryRun, none.
 *
 * @return array{ok: bool, error?: string, changes: array<int, array{account: string, project: string, from: string, to: string, before: mixed, after: array}>}
 */
function qs_membership_mark_vanished(bool $dryRun = false, ?string $today = null): array {
    $today = $today ?? date('Y-m-d');
    $mark = static function (array &$cfg) use ($today): array {
        $changes = [];
        foreach ($cfg['users'] ?? [] as $uid => $user) {
            $entries = is_array($user) ? ($user['projects'] ?? null) : null;
            if (!is_array($entries)) {
                continue;
            }
            foreach ($entries as $project => $entry) {
                $project = (string)$project;
                if (!qs_membership_project_gone($project)) {
                    continue;
                }
                $status = is_array($entry) ? (string)($entry['status'] ?? 'member') : 'member';
                if (!in_array($status, ['member', 'pending_invite', 'pending_request'], true)) {
                    continue;
                }
                $after = ['name' => $project, 'status' => 'deleted', 'at' => $today];
                $cfg['users'][$uid]['projects'][$project] = $after;
                $changes[] = ['account' => (string)$uid, 'project' => $project, 'from' => $status, 'to' => 'deleted', 'before' => $entry, 'after' => $after];
            }
        }
        return $changes;
    };
    if ($dryRun) {
        $cfg = loadUsersConfig();
        return ['ok' => true, 'changes' => $mark($cfg)];
    }
    $changes = [];
    $written = qs_users_mutate(function (array &$cfg) use ($mark, &$changes) {
        $changes = $mark($cfg);
        return $changes !== [];
    });
    if ($changes === []) {
        return ['ok' => true, 'changes' => []];
    }
    return $written === true ? ['ok' => true, 'changes' => $changes] : ['ok' => false, 'error' => 'write_failed', 'changes' => $changes];
}

/** How long one dashboard repair of an account's cache stands, in seconds, while no membership changes. */
const QS_MEMBERSHIP_REPAIR_TTL = 300;

/** The repair's own cache: one small file per account (named by a hash of its id) and the token. */
function qs_membership_repair_dir(): string {
    return SECURE_FOLDER_PATH . '/cache/membership';
}

/** The token every membership change rewrites; null while there is none. */
function qs_membership_token(): ?string {
    $raw = @file_get_contents(qs_membership_repair_dir() . '/token');
    return is_string($raw) && $raw !== '' ? $raw : null;
}

/**
 * Rewrite the token, which drops every account's repair: each one's next dashboard load scans
 * again. Called after every roster write (qs_members_mutate(), qs_project_birth_write_members())
 * and by deleteProject once the project's folder is gone. Best-effort: a token that cannot be
 * rewritten is removed, so that no account trusts its repair, and the failure is logged.
 *
 * @return string|null the new token, or null when it could not be written
 */
function qs_membership_token_bump(): ?string {
    $dir = qs_membership_repair_dir();
    $path = $dir . '/token';
    try {
        $token = bin2hex(random_bytes(8));
    } catch (Throwable $e) {
        $token = uniqid('', true);
    }
    if (is_dir($dir) || @mkdir($dir, 0755, true) || is_dir($dir)) {
        $tmp = $path . '.tmp' . getmypid();
        if (@file_put_contents($tmp, $token) !== false && @rename($tmp, $path)) {
            return $token;
        }
        @unlink($tmp);
    }
    @unlink($path);
    error_log('membership: the repair token could not be rewritten; every dashboard load scans until it can');
    return null;
}

/**
 * The dashboard's repair of the account's cache (qs_membership_sync_account()), at most once per
 * QS_MEMBERSHIP_REPAIR_TTL for each account unless a membership changes anywhere (the token): a
 * reload spree costs one scan, and one's own join or leave shows on the next load. The file kept
 * for the account holds when it was last repaired and the token it saw. Best-effort: when the cache
 * cannot be read or written, every load scans.
 *
 * @param int|null $now the clock; time() when null
 * @return array{scanned: bool, written: bool}
 */
function qs_membership_repair_account(string $userId, ?int $now = null): array {
    $now = $now ?? time();
    $token = qs_membership_token() ?? qs_membership_token_bump();
    $file = qs_membership_repair_dir() . '/' . hash('sha256', $userId) . '.json';
    if ($token !== null) {
        $seen = json_decode((string)@file_get_contents($file), true);
        if (is_array($seen) && ($seen['token'] ?? null) === $token && is_int($seen['at'] ?? null)
            && $seen['at'] <= $now && $now - $seen['at'] < QS_MEMBERSHIP_REPAIR_TTL) {
            return ['scanned' => false, 'written' => false];
        }
    }
    $written = qs_membership_sync_account($userId, $now);
    // Only a repair that went through is remembered: a failed one is tried again on the next load.
    if ($token !== null && $written !== null) {
        $tmp = $file . '.tmp' . getmypid();
        if (@file_put_contents($tmp, json_encode(['at' => $now, 'token' => $token])) === false || !@rename($tmp, $file)) {
            @unlink($tmp);
        }
    }
    return ['scanned' => true, 'written' => $written === true];
}

/** Whether a name in the repair's cache is an account's file (the hash of its id and `.json`); the `token` never is. */
function qs_membership_repair_file_is_ours(string $name): bool {
    return (bool) preg_match('/^[0-9a-f]{64}\.json$/D', $name);
}

/**
 * Whether the repair no longer trusts an account's file (qs_membership_repair_account()), so the
 * operator's `cache-prune` may remove it: its repair was made QS_MEMBERSHIP_REPAIR_TTL or more
 * seconds ago. Null for a file this cache never wrote, which is not judged.
 */
function qs_membership_repair_file_stale(string $content, int $now): ?bool {
    $seen = json_decode($content, true);
    if (!is_array($seen) || !is_int($seen['at'] ?? null)) {
        return null;
    }
    return $seen['at'] <= $now && $now - $seen['at'] >= QS_MEMBERSHIP_REPAIR_TTL;
}

/**
 * Resolve a user's EFFECTIVE role: their role on
 * the selected project, or — if that pointer is stale (project deleted / no longer
 * a member) — a graceful fallback to any project they are genuinely a member of.
 * Never lets a stale selected_project brick access (design requirement). Returns
 * null only when the user has no real membership anywhere. Role always comes from
 * the AUTHORITATIVE members.json. Authorization uses the per-request project,
 * not this.
 *
 * @return string|null role name, or null if the user has no membership
 */
function resolveEffectiveRole(string $userId): ?string {
    $user = qs_user_record($userId);
    if ($user === null) {
        return null;
    }
    // Prefer the selected project, but only when that membership is real
    $selected = $user['selected_project'] ?? null;
    if ($selected !== null && $selected !== '') {
        $role = getUserRoleForProject($userId, (string)$selected);
        if ($role !== null) {
            return $role;
        }
    }
    // Fallback: first cached project where the membership actually exists
    foreach (($user['projects'] ?? []) as $project => $entry) {
        if (!qs_cache_entry_is_member($entry)) {
            continue; // status mirror: pending/terminal entries are not memberships
        }
        $role = getUserRoleForProject($userId, (string)$project);
        if ($role !== null) {
            return $role;
        }
    }
    return null;
}

/**
 * Resolve a user's UX-DEFAULT project NAME — their selected_project when that
 * membership is still real, else the first cached project they are genuinely a
 * member of, else null. This is used ONLY to give GLOBAL commands a benign working
 * PROJECT_PATH context (never authz — global authz does not depend on a project,
 * and project-scoped authz uses the per-request URL project). Mirrors
 * resolveEffectiveRole's selection but returns the project id instead of the role.
 *
 * @return string|null project id, or null if the user has no real membership
 */
function resolveDefaultProject(string $userId): ?string {
    $user = qs_user_record($userId);
    if ($user === null) {
        return null;
    }
    $selected = $user['selected_project'] ?? null;
    if ($selected !== null && $selected !== '' && getUserRoleForProject($userId, (string)$selected) !== null) {
        return (string)$selected;
    }
    foreach (($user['projects'] ?? []) as $project => $entry) {
        if (!qs_cache_entry_is_member($entry)) {
            continue; // status mirror: pending/terminal entries are not memberships
        }
        if (getUserRoleForProject($userId, (string)$project) !== null) {
            return (string)$project;
        }
    }
    return null;
}

/**
 * The project ids the user is genuinely a member of (authoritative members.json):
 * their account's `projects` cache VERIFIED against members.json (a stale cache entry
 * never lists a project they can't access), plus selected_project. For the "my projects"
 * editing picker. Sorted, deduped. Informational only — never an authz decision.
 *
 * @return string[] project ids
 */
function getUserProjectIds(string $userId): array {
    $user = qs_user_record($userId);
    if ($user === null) {
        return [];
    }
    $ids = [];
    foreach (($user['projects'] ?? []) as $project => $entry) {
        if (!qs_cache_entry_is_member($entry)) {
            continue; // status mirror: pending/terminal entries are not memberships
        }
        if (getUserRoleForProject($userId, (string)$project) !== null) {
            $ids[(string)$project] = true;
        }
    }
    $selected = $user['selected_project'] ?? null;
    if ($selected !== null && $selected !== '' && getUserRoleForProject($userId, (string)$selected) !== null) {
        $ids[(string)$selected] = true;
    }
    $out = array_keys($ids);
    sort($out);
    return $out;
}

/**
 * Get the master list of all commands from routes.php
 *
 * @return array List of all command names
 */
function getAllCommands(): array {
    $routesPath = SECURE_FOLDER_PATH . '/management/routes.php';
    
    if (!file_exists($routesPath)) {
        return [];
    }
    
    return require $routesPath;
}

/**
 * Reverse index: command name -> its category (from categories.php).
 * Unmapped command -> null (hasPermission treats that as DENY, fail-closed).
 * Built once per request, from the map loadCategoriesConfig() keeps for it.
 *
 * @param string $command
 * @return string|null category name, or null if unmapped
 */
function getCommandCategory(string $command): ?string {
    static $index = null;
    if ($index === null) {
        $index = [];
        foreach (loadCategoriesConfig() as $cat => $def) {
            foreach (($def['commands'] ?? []) as $cmd) {
                $index[$cmd] = $cat;
            }
        }
    }
    return $index[$command] ?? null;
}

/**
 * The set of GLOBAL-scoped command names (categories.php scope === 'global').
 *
 * The admin client uses this to choose transport: a global command is called at
 * '/management/<cmd>'; every OTHER (project-scoped) command must carry the
 * '/management/p/<projectId>/<cmd>' marker. Emitting the set from THIS source
 * (categories.php) keeps client + server in agreement by construction, mirroring
 * the server's own default — hasPermission treats an unmapped command as 'project'
 * ('scope' ?? 'project') — so the client rule is: global IFF listed here, else project.
 *
 * @return string[] global command names (may contain duplicates only if categories.php does; it does not — 1:1)
 */
function getGlobalCommands(): array {
    $globals = [];
    foreach (loadCategoriesConfig() as $def) {
        if (($def['scope'] ?? 'project') === 'global') {
            foreach (($def['commands'] ?? []) as $cmd) {
                $globals[] = $cmd;
            }
        }
    }
    return $globals;
}

/**
 * Expand a role's granted CATEGORIES to its full PROJECT command list: callers
 * receive a command array, or null. Global commands (any-auth + the
 * owner-interim system.admin set) are layered on by getTokenPermissions, not here.
 *
 * @param string $roleName The role name
 * @return array|null Array of command names, or null if role doesn't exist
 */
function getRoleCommands(string $roleName): ?array {
    $roles = loadRolesConfig();

    if (!isset($roles[$roleName])) {
        return null;
    }

    $categories = loadCategoriesConfig();
    $commands = [];
    foreach (($roles[$roleName]['categories'] ?? []) as $cat) {
        foreach (($categories[$cat]['commands'] ?? []) as $cmd) {
            $commands[$cmd] = true; // dedupe via keys
        }
    }
    return array_keys($commands);
}

/**
 * A role's numeric rank (viewer 1 … owner 6) from roles.php.
 * Drives the manages-below hierarchy + the self-escalation guard.
 *
 * @param string|null $roleName
 * @return int rank, or 0 for an unknown / invalid / null role
 */
function roleRank(?string $roleName): int {
    if ($roleName === null || $roleName === '') {
        return 0;
    }
    $roles = loadRolesConfig();
    return (int)($roles[$roleName]['rank'] ?? 0);
}

/**
 * May an actor holding $actorRole grant/assign/manage a member at $targetRole?
 * Self-escalation guard: the target must be STRICTLY below the actor's own
 * rank — you can never grant or act on a role at or above your own.
 *
 * This is the rank primitive only. The membership commands that consume it
 * MUST ALSO require the actor to hold the relevant capability
 * (project.members = admin/owner; project.ownership = owner) via hasPermission —
 * so e.g. a developer (rank 4) manages no one despite rank alone allowing 1–3.
 *
 * @param string $actorRole
 * @param string $targetRole
 * @return bool
 */
function canManageRole(string $actorRole, string $targetRole): bool {
    $a = roleRank($actorRole);
    $t = roleRank($targetRole);
    return $a > 0 && $t > 0 && $a > $t;
}

/**
 * Check if a role name is valid (exists in roles.php)
 * 
 * @param string $roleName The role name to validate
 * @return bool
 */
function isValidRole(string $roleName): bool {
    // No superadmin / no '*' role. A role is valid iff it exists in roles.php.
    $roles = loadRolesConfig();
    return isset($roles[$roleName]);
}

/**
 * Check if a role is a builtin role (cannot be deleted)
 * 
 * @param string $roleName The role name
 * @return bool
 */
function isBuiltinRole(string $roleName): bool {
    $roles = loadRolesConfig();
    return ($roles[$roleName]['builtin'] ?? false) === true;
}

/**
 * Check whether a USER may run a command — per-project category RBAC.
 *
 *   command -> category (categories.php) -> scope:
 *     global         → granted iff the category's access rule is in
 *                      QS_GLOBAL_ACCESS_GRANTING (today: 'any' = any
 *                      authenticated user). Every other value DENIES.
 *     project        → the user's role ON THE PER-REQUEST PROJECT must grant that
 *                      category (owner short-circuits — owner is the top)
 *   unmapped command → DENY (fail-closed). NO superadmin, NO '*'.
 *
 * The PROJECT-scoped decision keys off $requestedProject (the projectId
 * peeled from the request URL, already validated + membership-checked by the
 * dispatcher), NOT the user's selected_project. selected_project is a UX default
 * ONLY and is never consulted here — that closes the "selected_project is never
 * authz" rule for actions. The role always comes from the AUTHORITATIVE
 * members.json. GLOBAL scope has no owner-gated rule: a global access:'owner'
 * would resolve target-independently as "owns ANY project anywhere" (see
 * QS_GLOBAL_ACCESS_GRANTING). A disabled account is refused before this runs,
 * when the request's caller is identified.
 *
 * @param string      $userId           The caller's user id, as the user interface answered it;
 *                                       '' (nobody) is granted nothing, a global command included
 * @param string      $command          Command name being accessed
 * @param string|null $requestedProject Per-request projectId (required for a
 *                                       project-scoped command; ignored for global).
 *                                       Absent/empty on a project command → DENY.
 * @return bool
 */
function hasPermission(string $userId, string $command, ?string $requestedProject = null): bool {
    if ($userId === '') {
        return false;
    }
    $category = getCommandCategory($command);
    if ($category === null) {
        return false; // unmapped command → fail-closed
    }

    $categories = loadCategoriesConfig();
    $def = $categories[$category] ?? [];
    $scope = $def['scope'] ?? 'project';

    if ($scope === 'global') {
        // Global authz is project-INDEPENDENT, so the only sound grant is "any
        // authenticated (non-disabled) user". Every other declared value —
        // 'none', a typo, or a reintroduced 'owner' — falls through to deny.
        // See QS_GLOBAL_ACCESS_GRANTING for why 'owner' was retired.
        return in_array($def['access'] ?? '', QS_GLOBAL_ACCESS_GRANTING, true);
    }

    // project-scoped — role comes from the PER-REQUEST project, never
    // selected_project. No projectId ⇒ no project to authorize against ⇒ DENY.
    if ($requestedProject === null || $requestedProject === '') {
        return false;
    }
    $role = getUserRoleForProject($userId, $requestedProject);
    if ($role === null) {
        return false; // not a member of THIS project → 403
    }
    if ($role === 'owner') {
        return true; // owner-top
    }

    $roles = loadRolesConfig();
    $granted = $roles[$role]['categories'] ?? [];
    return in_array($category, $granted, true);
}

/**
 * Get a USER's effective role + full command list for their current project.
 * Feeds GET /admin/self/permissions (admin JS reads {role, commands} to gate the UI). Category
 * RBAC: any-auth globals ∪ the role's project commands. There is NO owner-only
 * global set to add — there is no global access:'owner'. Project source
 * = selected_project (a UX view; authorization itself uses the per-request URL project).
 *
 * @param string $userId The account's id
 * @return array ['role' => string|null, 'commands' => string[]]
 */
function getTokenPermissions(string $userId): array {
    $categories = loadCategoriesConfig();

    // Commands every authenticated user may run (global, a GRANTING access rule).
    $commands = [];
    foreach ($categories as $def) {
        if (($def['scope'] ?? '') === 'global'
            && in_array($def['access'] ?? '', QS_GLOBAL_ACCESS_GRANTING, true)) {
            foreach (($def['commands'] ?? []) as $cmd) {
                $commands[$cmd] = true;
            }
        }
    }

    $role = resolveEffectiveRole($userId);

    if ($role === null) {
        // No membership anywhere: only the any-auth globals.
        $list = array_keys($commands);
        sort($list);
        return ['role' => null, 'commands' => $list];
    }

    // Project commands granted by the role (owner grants all project categories).
    // NOTE: there is deliberately no owner-only GLOBAL set to union in — the
    // global access:'owner' rule was retired (see
    // QS_GLOBAL_ACCESS_GRANTING). Being an owner of some project confers nothing
    // installation-wide, so an owner's command list is exactly
    // "any-auth globals ∪ their role's project commands".
    foreach ((getRoleCommands($role) ?? []) as $cmd) {
        $commands[$cmd] = true;
    }

    $list = array_keys($commands);
    sort($list);
    return ['role' => $role, 'commands' => $list];
}

/**
 * Handle CORS preflight and headers
 * 
 * @param string|null $origin The Origin header from request
 * @return bool True if origin is allowed, false otherwise
 */
function handleCors(?string $origin): bool {
    $corsConfig = qs_cors_config();
    
    // CORS disabled
    if (!($corsConfig['enabled'] ?? false)) {
        return true; // Allow request but don't set CORS headers
    }
    
    // No origin = same-origin request, allow it
    if (empty($origin)) {
        return true;
    }
    
    // Same-origin check: if Origin matches the current host, it's not cross-origin.
    //
    // Built from the VALIDATED origin, not the raw Host header. Both sides
    // of this comparison used to come from the request, so a caller sending a
    // matching Host + Origin pair satisfied it and skipped the allowlist below.
    // Rated honestly, that was defence-in-depth rather than a live bypass — a
    // browser sets Host from the URL it navigated to, so only a non-browser
    // client controls both, and such a client has no CORS to evade. It is
    // repaired because two request-controlled values should never be compared
    // against each other, not because an exploit was demonstrated. Its scheme is
    // qs_request_is_https()'s, so behind a proxy ending HTTPS the browser's
    // `Origin: https://<host>` matches it when the server passes `HTTPS on` or the
    // deployment declares QS_HTTPS_ONLY; otherwise the panel's own calls are refused.
    require_once __DIR__ . '/projectContext.php';
    $selfOrigin = qs_request_origin();
    if (strcasecmp($origin, $selfOrigin) === 0) {
        return true; // Same-origin, no CORS headers needed
    }
    
    $isAllowed = false;
    
    // Development mode: allow any localhost
    if ($corsConfig['development_mode'] ?? false) {
        if (preg_match('/^https?:\/\/(localhost|127\.0\.0\.1)(:\d+)?$/D', $origin)) {
            $isAllowed = true;
        }
    }
    
    // Check allowed origins list
    if (!$isAllowed) {
        $allowedOrigins = $corsConfig['allowed_origins'] ?? [];
        // Support wildcard '*' to allow any origin
        $isAllowed = in_array('*', $allowedOrigins) || in_array($origin, $allowedOrigins);
    }
    
    if ($isAllowed) {
        // Set CORS headers
        header("Access-Control-Allow-Origin: {$origin}");
        header("Access-Control-Allow-Methods: " . implode(', ', $corsConfig['allowed_methods'] ?? ['GET', 'POST', 'OPTIONS']));
        header("Access-Control-Allow-Headers: " . implode(', ', $corsConfig['allowed_headers'] ?? ['Content-Type', 'Authorization']));
        header("Access-Control-Expose-Headers: " . implode(', ', $corsConfig['expose_headers'] ?? []));
        header("Access-Control-Max-Age: " . ($corsConfig['max_age'] ?? 86400));
        
        if ($corsConfig['allow_credentials'] ?? false) {
            header("Access-Control-Allow-Credentials: true");
        }
        
        return true;
    }
    
    return false;
}

/**
 * Handle OPTIONS preflight request
 * Sends appropriate headers and exits
 */
function handlePreflightRequest(): void {
    $origin = $_SERVER['HTTP_ORIGIN'] ?? null;

    if (handleCors($origin)) {
        http_response_code(204); // No Content
        exit;
    }
    qs_cors_refuse();
}

/**
 * Answer a request whose origin the CORS settings refuse, and end it: the
 * request itself (public/management/index.php) or its preflight.
 *
 * The API's one answer, built by ApiResponse like every other refusal. It
 * repeats nothing of the Origin header: what a client sent is not printed back,
 * and a header that is not valid UTF-8 could not be encoded at all. The hint
 * names the settings' file by its placeholder, the same on every installation,
 * because this answer goes out before anyone is recognized.
 */
function qs_cors_refuse(): never {
    require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';

    ApiResponse::create(403, 'cors.origin_not_allowed')
        ->withMessage('Origin not allowed by CORS policy')
        ->withData(['hint' => 'Add this origin to allowed_origins in <secure>/management/config/cors.php'])
        ->send();
    exit;
}

/**
 * Send 401 Unauthorized response.
 *
 * ⚠ BUILT BY ApiResponse, not by hand, as the refusal below is: an answer
 * composed with `echo json_encode(...)` would go round `qs_scrub_path_string()`,
 * so a path that reached its message would travel out unrewritten; round the
 * envelope's own rules (a missing message is a reported 500, never a silent
 * empty string); and round `ApiResponse`'s beforeSend callback, so it could
 * never be logged whatever the logging gate said.
 *
 * The hint travels under `data`, where every command puts one: the envelope has
 * no top-level `hint`. The challenge HTTP asks a 401 to carry names the scheme
 * alone, Bearer, how a client sends a session's token: no realm, so no name of
 * the product is there to go stale.
 *
 * The record goes to the SECURITY log, not the command log: an unauthenticated
 * caller has no user and no project, so the per-project trail has no bucket for
 * it that anyone can read.
 *
 * @param string $message Error message
 * @param string|null $hint Optional hint for fixing the error
 * @param string $code Response code — always 'auth.unauthorized' today: there
 *                     is nothing to refresh, so every refusal means sign in again
 * @param string|null $command The command that was asked for, when the URL named
 *                    one. Unvalidated — it is what the caller typed.
 */
function sendUnauthorizedResponse(
    string $message,
    ?string $hint = null,
    string $code = 'auth.unauthorized',
    ?string $command = null
): void {
    // Required here rather than at the top of the file: AuthManagement is loaded
    // very early on several paths (the CLI sweeper, admin templates) and these
    // two helpers are the only things in it that need either dependency.
    require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
    require_once __DIR__ . '/securityLog.php';

    qs_security_log(QS_SEC_UNAUTHENTICATED, [
        'command' => $command,
        'method'  => $_SERVER['REQUEST_METHOD'] ?? null,
        'reason'  => $code,
    ]);

    header('WWW-Authenticate: Bearer');

    $data = [];
    if ($hint) {
        $data['hint'] = $hint;
    }

    $response = ApiResponse::create(401, $code)->withMessage($message);
    if ($data !== []) {
        $response->withData($data);
    }
    $response->send();
}

/**
 * Send 403 Forbidden response (for permission denied).
 *
 * The denied command travels under `data`, like every other payload — see the
 * note on sendUnauthorizedResponse for why these are not hand-composed.
 *
 * This one is NOT logged here: it happens after the dispatcher has resolved the
 * caller and the project, so `ApiResponse`'s beforeSend callback records it in
 * that project's own command trail, which is where an admin or owner reads it.
 *
 * @param string $command The command that was denied
 */
function sendForbiddenResponse(string $command): void {
    require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';

    ApiResponse::create(403, 'auth.forbidden')
        ->withMessage('Insufficient permissions for this command')
        ->withData(['command' => $command])
        ->send();
}
