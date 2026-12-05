<?php
/**
 * Authentication & CORS Management Functions
 *
 * Handles caller authentication, role-based permissions, and CORS headers.
 * Credentials are username + password (users.php `password_hash`); the login
 * establishes a PHP session (SessionManagement.php) and per-request auth is
 * that session's cookie plus, for HTTP API callers, the per-session token it
 * carries in `Authorization: Bearer`. The username is PRIVATE (login-only);
 * public identity is the display `name` + the opaque user id — there is no
 * email field.
 */

require_once __DIR__ . '/SessionManagement.php';
require_once __DIR__ . '/opcacheHygiene.php';
require_once __DIR__ . '/setupToken.php';

/**
 * Load authentication configuration
 *
 * @return array Auth configuration
 */
function loadAuthConfig(): array {
    $configPath = SECURE_FOLDER_PATH . '/management/config/auth.php';

    if (!file_exists($configPath)) {
        // Return default restrictive config if file missing
        return [
            'authentication' => [
                'session'      => [],
                'registration' => ['allow_self_registration' => false],
            ],
            'cors' => ['enabled' => false]
        ];
    }
    
    // Invalidate opcode cache if available (needed for dynamic config changes)
    qs_opcache_invalidate($configPath);
    
    return require $configPath;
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
 * Load the user registry (token identities).
 *
 * @return array ['users' => [ userId => record ]]
 */
function loadUsersConfig(): array {
    $configPath = SECURE_FOLDER_PATH . '/management/config/users.php';

    if (!file_exists($configPath)) {
        return ['users' => []];
    }

    // Invalidate opcode cache if available (config changes must be seen live)
    qs_opcache_invalidate($configPath);

    return require $configPath;
}

/**
 * One account's record by its id, or null when no account has it.
 *
 * For the people files alone (this file and the panel's account functions):
 * the record holds the password's hash and the private username, so no
 * command, template or entry file is handed one. They hold a user id, and
 * ask a function of these files what they need to know of the account.
 *
 * Read from the accounts file at each call, never kept: a function that
 * calls it while it holds the accounts' lock reads what the lock holds.
 */
function qs_user_record(string $userId): ?array {
    if ($userId === '') {
        return null;
    }
    $user = loadUsersConfig()['users'][$userId] ?? null;
    return is_array($user) ? $user : null;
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
 * A user's authoritative role on a project (members.json, never the users.php
 * cache).
 *
 * @return string|null role name, or null if the user is not a member
 */
function getUserRoleForProject(string $userId, string $project): ?string {
    $members = loadProjectMembers($project);
    return $members['members'][$userId]['role'] ?? null;
}

/**
 * Does this users.php `projects` cache entry describe a REAL membership?
 * The status mirror: entries carry `status` (pending_invite | pending_request
 * | member | refused | removed | deleted). Only 'member' entries may feed the
 * membership iterators below; a missing status means a legacy entry, which is
 * by definition a membership (readers default missing keys). This is a cheap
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
 * users.php writer — the single mirror-write path for the membership commands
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
 * members.json cannot be read keeps whatever entry the account holds for it. One users.php write,
 * only when something differs; selected_project and every other field are left alone.
 *
 * @param int|null $now the clock (the date of a new entry); time() when null
 * @return bool|null true when the cache was written, false when it already agreed, null when the
 *                   account has no entry, its cache is not a map, or the write failed
 */
function qs_membership_sync_account(string $userId, ?int $now = null): ?bool {
    $today = date('Y-m-d', $now ?? time());
    // The authority, read outside the users.php lock, as reconcileMemberships reads it: for each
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
 * The reconcile of ONE project, applied to a users.php array: every account's entry for $project
 * brought to what its roster gives it ($desired, qs_membership_desired_statuses()), by the one rule
 * (qs_membership_reconciled_entry()): an engaged status gets its mirror entry (added or healed), a
 * notice is kept, an entry the roster contradicts is pruned. The rule of reconcileMemberships and of
 * the operator's `reconcile-memberships`, which calls it for every project.
 *
 * @param array $cfg the users.php array, changed in place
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
 * Reconcile every account's entry for ONE project against its roster, in one users.php write (the
 * write is made even when nothing differs, as the command always made it). A roster that cannot be
 * read is never reconciled against: pruning every membership off a failed read would be the defect.
 * With $dryRun, users.php is read and nothing is written.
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
 * kept as it is. One users.php write, only when something is marked; with $dryRun, none.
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
 * their users.php `projects` cache VERIFIED against members.json (a stale cache entry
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
 * Expand a role's granted CATEGORIES to its full PROJECT command list.
 * Replaces the old flat roles.php['commands'] lookup; stable interface (callers
 * still receive a command array or null). Global commands (any-auth + the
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
 * A user's session GENERATION — the kill switch. Every session stamps the value
 * it saw at login; a session whose stamp no longer matches the record is dead.
 * Bumping the counter therefore ends every existing session of that user at
 * once, with no session index to maintain and nothing to clean up. Absent field
 * = generation 0, so an account minted before the field existed is valid.
 */
function qs_user_generation(?array $user): int {
    return (int)(($user['session_generation'] ?? 0));
}

/**
 * Bump a user's session generation: every session of theirs stops being
 * accepted on its next request. This is what "log out everywhere" does, and
 * what the account password change uses for containment (it then re-stamps the session that
 * performed the change, so only the OTHERS die).
 *
 * @return int|null the new generation, or null when the write failed
 */
function qs_user_bump_generation(string $userId): ?int {
    $next = null;
    $ok = qs_users_mutate(function (array &$cfg) use ($userId, &$next) {
        if (!isset($cfg['users'][$userId])) {
            return false;
        }
        $next = qs_user_generation($cfg['users'][$userId]) + 1;
        $cfg['users'][$userId]['session_generation'] = $next;
        return true;
    });
    return ($ok === true) ? $next : null;
}

/**
 * Resolve the CALLER'S SESSION to a user — the cookie half of authentication.
 *
 * The session cookie names the session; the session names the user. The user
 * must still exist, must not be disabled, and the generation stamped into
 * the session at login must still match the record (the kill switch). A session
 * idle longer than `idle_ttl` is refused and its idle window is otherwise slid
 * forward as the caller works.
 *
 * A request a browser makes to the API must NOT be recognized by this alone —
 * a cookie travels on cross-site requests. validateBearerToken adds the
 * per-session token the caller can only know by having read a page of this
 * session. This function alone is right where no such request exists: a panel
 * page, and a preview answering a plain iframe navigation that carries no
 * header at all.
 *
 * The example implementation of the user interface is its one caller
 * (identify(), for a page; through validateBearerToken for the API). The
 * answer names the account and never holds its record.
 *
 * @return array ['valid'=>bool, 'userId'=>string|null, 'token'=>string|null,
 *                'error'=>string|null, 'code'=>string|null,
 *                'endsIn'=>int|null      seconds left before the session idles out,
 *                'remember'=>bool        the sign-in asked to be remembered,
 *                'renewed'=>bool         this call pushed the idle limit back,
 *                'sessionId'=>string|null the session's id, the cookie's value]
 */
function qs_session_auth(): array {
    $refuse = 'qs_session_refusal';

    $session = qs_session_snapshot();
    if ($session === null) {
        return $refuse('Not signed in');
    }

    $knobs = qs_session_config();
    $idle  = time() - $session['seen'];
    if ($session['seen'] > 0 && $idle > $knobs['idle_ttl']) {
        return $refuse('Session expired');
    }

    $userId = $session['uid'];
    $user   = loadUsersConfig()['users'][$userId] ?? null;
    if ($user === null) {
        return $refuse('Session does not resolve to a user');
    }
    // Disabled user — every request of theirs is refused, on every
    // session, from the moment the status changes. Note this SUSPENDS rather
    // than REVOKES: the session file is refused, not destroyed, so flipping the
    // status back to 'active' lets a session that has not idled out resume.
    // Revoking is qs_user_bump_generation()'s job (below), and an operator who
    // disables an account because they suspect it is compromised wants both —
    // which is what users.php.example tells them.
    if (($user['status'] ?? 'active') === 'disabled') {
        return $refuse('User account is disabled', $userId);
    }
    // The kill switch: a stale stamp means the account revoked its sessions.
    if ($session['gen'] !== qs_user_generation($user)) {
        return $refuse('Session has been revoked', $userId);
    }

    // Slide the idle window, lazily — an ordinary request stays a lock-free
    // read, and a session in active use never expires under its user.
    $renewed = false;
    if ($idle > (int)($knobs['idle_ttl'] / 10)) {
        $renewed = qs_session_touch();
    }

    return ['valid' => true, 'userId' => $userId,
            'token' => $session['token'], 'error' => null, 'code' => null,
            'endsIn' => $renewed ? $knobs['idle_ttl'] : max(0, $knobs['idle_ttl'] - $idle),
            'remember' => $session['remember'], 'renewed' => $renewed, 'sessionId' => (string) session_id()];
}

/**
 * The answer of a session that is not accepted: the one shape qs_session_auth()
 * and validateBearerToken() refuse with.
 */
function qs_session_refusal(string $error, ?string $userId = null): array {
    return ['valid' => false, 'userId' => $userId, 'token' => null,
            'error' => $error, 'code' => 'auth.unauthorized',
            'endsIn' => null, 'remember' => false, 'renewed' => false, 'sessionId' => null];
}

/**
 * Authenticate an HTTP API caller: the session cookie AND the per-session token
 * presented as `Authorization: Bearer <token>`.
 *
 * BOTH halves are required, and that is the point. The cookie alone would let
 * any page on the internet drive this API through a visitor's browser — it is
 * sent automatically on cross-site requests. The token alone grants nothing: it
 * is meaningless without the session it belongs to. Together they say "this
 * request was made by something that could read a page of this session", which
 * a foreign origin cannot do (it cannot read the page, and it cannot set an
 * Authorization header cross-origin without a preflight this install refuses).
 *
 * A non-browser client works the same way: `login` returns the token and sets
 * the cookie, so curl needs a cookie jar plus the header.
 *
 * @param string|null $authHeader The Authorization header value
 * @return array qs_session_auth()'s answer
 */
function validateBearerToken(?string $authHeader): array {
    $refuse = 'qs_session_refusal';

    // No header provided
    if (empty($authHeader)) {
        return $refuse('Authorization header required');
    }

    // Check Bearer format
    if (!preg_match('/^Bearer\s+(.+)$/iD', $authHeader, $matches)) {
        return $refuse('Invalid Authorization header format. Use: Bearer <token>');
    }

    $auth = qs_session_auth();
    if (!$auth['valid']) {
        return $auth;
    }

    // Constant-time compare — the token is a secret the caller either has or
    // does not, and a length-leaking comparison is free to avoid.
    if (!hash_equals((string)$auth['token'], trim($matches[1]))) {
        return $refuse('Invalid session token', $auth['userId']);
    }
    return $auth;
}

/**
 * Username shape rule: 3–32 chars, lowercase a-z / 0-9 / '_' / '-'.
 * The username is the PRIVATE login identifier (the email field was dropped —
 * a mailer-less system cannot verify or use one): it is never shown to other
 * users. Public identity = the display `name` + the opaque user id.
 */
function qs_valid_username(string $username): bool {
    return preg_match('/^[a-z0-9_-]{3,32}$/D', $username) === 1;
}

/**
 * A username for a new account. Two callers use it two ways: the first-run page
 * OFFERS it in an editable field (the operator may keep it or type their own),
 * and self-registration ASSIGNS it (qs_auth_attempt_register) — nobody registering
 * chooses a username at all.
 *
 * FULLY RANDOM, DELIBERATELY NOT DERIVED FROM THE DISPLAY NAME. The username is
 * the PRIVATE login identifier (see qs_valid_username above): nobody else is
 * shown it, and qs_user_create refuses a username equal to the display name for
 * exactly that reason. A suggestion built out of the name would hand back the
 * property the field exists to have — anyone who knows "Alice Martin" would know
 * to try `alice-martin` — so the generator is told nothing about the person.
 *
 * SHAPE: two lowercase letters, an underscore, six digits (`qk_483927`).
 * Nine characters, inside the 3–32 rule, and made only of characters the rule
 * allows, so what it returns always validates. Letters-then-digits reads as a
 * name rather than a hash, which matters because a human has to be able to see
 * it on one screen and type it on another. ~676 million combinations — not a
 * secret (the password is the secret), just not guessable from a display name.
 *
 * random_int(), not rand(): this is trivially cheap here and choosing the weaker
 * generator for an identifier is a habit worth not having. It can throw only if
 * the platform has no CSPRNG at all, which would already have broken session and
 * token minting; the caller gets the exception rather than a silent weak value.
 */
function qs_suggest_username(): string {
    $letters = 'abcdefghijklmnopqrstuvwxyz';
    $prefix  = $letters[random_int(0, 25)] . $letters[random_int(0, 25)];
    return $prefix . '_' . str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
}

/**
 * Find a user by USERNAME (the private login identifier).
 * Case-insensitive; users without a username (externally managed ones) are
 * simply never matched. The returned record has its 'id' attached.
 *
 * @return array|null
 */
function findUserByUsername(string $username): ?array {
    $needle = strtolower(trim($username));
    if ($needle === '') {
        return null;
    }
    foreach (loadUsersConfig()['users'] ?? [] as $userId => $user) {
        $candidate = $user['username'] ?? null;
        if (is_string($candidate) && strtolower(trim($candidate)) === $needle) {
            $user['id'] = (string)$userId;
            return $user;
        }
    }
    return null;
}

/**
 * The bcrypt cost of every password hash this install writes: 12, PHP 8.4's own
 * default. A convention, not a setting.
 *
 * WHY A NAMED COST. The login gate answers an unknown username by verifying
 * against a dummy hash, so that a real username and an unknown one take the same
 * time. That holds only while the dummy and the stored hashes share one cost,
 * and PASSWORD_DEFAULT promises none: PHP 8.4 raised its bcrypt cost from 10 to
 * 12. At 12 against 10, a real username is refused about 130 ms slower — one
 * request tells them apart. So the cost is named here, every hash is made at it
 * (qs_password_hash), the dummy is built from it (qs_password_dummy_hash), and a
 * hash made at any other cost converges on it at its account's next sign-in
 * (qs_password_needs_rehash).
 */
const QS_PASSWORD_BCRYPT_COST = 12;

/** Hash a password at the install's algorithm and cost. */
function qs_password_hash(string $password): string {
    return password_hash($password, PASSWORD_BCRYPT, ['cost' => QS_PASSWORD_BCRYPT_COST]);
}

/**
 * Was this stored hash made at anything but the install's algorithm and cost —
 * an older cost, another algorithm, a hash an operator generated by hand?
 */
function qs_password_needs_rehash(string $hash): bool {
    return password_needs_rehash($hash, PASSWORD_BCRYPT, ['cost' => QS_PASSWORD_BCRYPT_COST]);
}

/**
 * A hash no password matches, at the install's algorithm and cost — what the
 * login gate verifies against when there is no real hash to check.
 *
 * Built from the constant rather than written out, so it cannot drift from the
 * cost real hashes are made at. Verifying a bcrypt string costs 2^cost rounds
 * whatever its salt and digest say, and those two here are fixed text in
 * bcrypt's own alphabet: a 22-character salt, a 31-character digest.
 */
function qs_password_dummy_hash(): string {
    return sprintf('$2y$%02d$', QS_PASSWORD_BCRYPT_COST)
        . 'QuickSiteTimingDummy..'
        . 'NoPasswordEverVerifiesAgainstIt';
}

/**
 * Re-hash one account's password at the install's cost — called by the login
 * gate once a sign-in has proved the password, for a stored hash made at any
 * other cost or algorithm, so that account converges instead of staying
 * distinguishable by how long its refusals take.
 *
 * Written only while the stored hash is still the one just verified: a password
 * change that lands in between wins. Never fatal — if the new hash cannot be
 * made or written, the old one stays and the next sign-in tries again. Nothing
 * else on the record moves; the session generation in particular is untouched,
 * because nothing about the password changed.
 */
function qs_password_rehash(string $userId, string $verifiedHash, string $password): void {
    try {
        $newHash = qs_password_hash($password);
    } catch (Throwable $e) {
        return;
    }
    qs_users_mutate(function (array &$cfg) use ($userId, $verifiedHash, $newHash) {
        if (($cfg['users'][$userId]['password_hash'] ?? null) !== $verifiedHash) {
            return false;
        }
        $cfg['users'][$userId]['password_hash'] = $newHash;
        return true;
    });
}

/**
 * THE login gate — shared by the `login` command and the admin panel's form so
 * there is exactly ONE credential-check path.
 *
 * It checks credentials and nothing else: establishing the session is the
 * caller's job (qs_session_establish), because only the caller knows whether
 * "remember me" was asked for and only the caller can still send headers.
 *
 * Refusals are deliberately uniform ('invalid_credentials' for unknown
 * username, wrong password, passwordless/externally-managed account, disabled
 * user) — no account-existence oracle. Verification is timing-equalized with
 * a dummy hash at the same algorithm and cost when the user has no usable
 * password (qs_password_dummy_hash).
 *
 * The attempt is admitted and counted by the throttle before anything is
 * verified (qs_login_throttle_admit), so a refusal needs nothing more recorded;
 * a success clears the count. The refusal that starts a wait carries it as
 * retry_after, as the next attempt's 'throttled' would: the fifth failure, and
 * the first after each wait, are told at once.
 *
 * @return array {ok:true, user:array}   (user has 'id' attached)
 *             | {ok:false, error:'invalid_credentials'|'throttled', retry_after?:int}
 */
function qs_auth_attempt_login(string $username, string $password): array {
    $username = trim($username);
    if ($username === '' || $password === '') {
        return ['ok' => false, 'error' => 'invalid_credentials'];
    }

    $wait = qs_login_throttle_admit($username, $starts);
    if ($wait > 0) {
        return ['ok' => false, 'error' => 'throttled', 'retry_after' => $wait];
    }

    $user = findUserByUsername($username);
    $hash = is_array($user) ? ($user['password_hash'] ?? null) : null;

    if (is_string($hash) && $hash !== '') {
        $verified = password_verify($password, $hash);
    } else {
        // No such user / no local password: burn the same time as a real check.
        password_verify($password, qs_password_dummy_hash());
        $verified = false;
    }

    if (!$verified || ($user['status'] ?? 'active') === 'disabled') {
        return $starts > 0
            ? ['ok' => false, 'error' => 'invalid_credentials', 'retry_after' => $starts]
            : ['ok' => false, 'error' => 'invalid_credentials'];
    }

    qs_login_throttle_clear($username);
    if (qs_password_needs_rehash($hash)) {
        qs_password_rehash((string)$user['id'], $hash, $password);
    }
    return ['ok' => true, 'user' => $user];
}

/**
 * Serialized read-modify-write on users.php — THE single users-registry writer
 * — createProject, register, the account password change, and the panel's own
 * selected-project write (secure/admin/functions/panelState.php) all come
 * through here. flock sidecar (temp+rename alone would let two simultaneous
 * writers lose an update) + temp + rename
 * (atomic swap for lock-free readers) + opcache_invalidate (readers must see
 * the new file immediately).
 *
 * @param callable $fn function(array &$cfg): mixed — receives the full
 *                     users.php array by reference. Return false to abort
 *                     WITHOUT writing; any other value is passed through
 *                     after a successful write.
 * @return mixed the callback's return value, or false on abort/lock/write failure
 */
function qs_users_mutate(callable $fn) {
    $path = SECURE_FOLDER_PATH . '/management/config/users.php';
    $lock = @fopen($path . '.lock', 'c');
    if ($lock === false) {
        return false;
    }
    flock($lock, LOCK_EX);
    try {
        $cfg = loadUsersConfig(); // opcache-invalidated fresh read
        $result = $fn($cfg);
        if ($result === false) {
            return false;
        }
        $content = "<?php\n/**\n * User Registry — stable userId => identity.\n * Engine plumbing (PHP). Atomic write (temp+rename).\n */\n\nreturn " . var_export($cfg, true) . ";\n";
        $tmp = $path . '.tmp' . getmypid();
        if (file_put_contents($tmp, $content, LOCK_EX) === false) {
            @unlink($tmp);
            return false;
        }
        if (!@rename($tmp, $path)) {
            // Windows: a transient sharing violation (AV scan) can fail the swap once.
            usleep(50000);
            if (!@rename($tmp, $path)) {
                @unlink($tmp);
                return false;
            }
        }
        qs_opcache_invalidate($path);
        return $result;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/**
 * Mint a NEW user account — THE single identity-creation path (the identity
 * mirror of the login gate): the registration gate (the public `register`
 * command and the admin register page) and the first-run page all come through
 * here. Username uniqueness and the account cap are checked INSIDE the users.php
 * write lock (no TOCTOU) — which is what lets registration draw a username and
 * simply draw again when the one it drew is taken.
 *
 * The bcrypt hash (qs_password_hash) is computed BEFORE the lock: at
 * QS_PASSWORD_BCRYPT_COST it takes a fifth of a second or so, and the write lock
 * must not be held that long.
 *
 * THE FIRST ACCOUNT NEEDS A SETUP TOKEN. While the registry is EMPTY,
 * creating a user requires the install's first-run token (setupToken.php) —
 * proof that the caller can read a file under secure/. Enforced HERE, at the
 * single mint path, for the same reason name_equals_username is: every creation
 * route inherits it, so the public `register` command, an internal call, or any
 * future caller is gated identically and cannot bypass the first-run page.
 * $setupToken defaults to null so a caller that knows nothing about tokens
 * FAILS CLOSED on an empty registry rather than quietly minting an account.
 * The check runs INSIDE the users.php write lock, in the same critical section
 * as the creation, so two concurrent bootstrap attempts cannot both succeed.
 *
 * @param string|null $password   null/'' = externally managed (password_hash null)
 * @param int         $maxUsers   0 = unlimited; refused as 'full' under the lock
 * @param string|null $setupToken required while the registry is empty; must be
 *                                null once an account exists (bootstrap is over)
 * @return array {ok:true, userId:string, username:string} — username as stored
 *             | {ok:false, error:'invalid_username'|'name_equals_username'
 *                |'duplicate'|'full'|'store'|'setup_token'|'setup_complete'}
 */
function qs_user_create(string $name, string $username, ?string $password, int $maxUsers = 0, ?string $setupToken = null): array {
    $username = strtolower(trim($username));
    if (!qs_valid_username($username)) {
        return ['ok' => false, 'error' => 'invalid_username'];
    }
    // Display name: cap at 200 characters + control-strip.
    $name = preg_replace('/[\x00-\x1F\x7F]/', '', mb_substr(trim($name), 0, 200));
    // Privacy: the username is the PRIVATE login identifier; the public display
    // name is shown to other users. Forbid them being equal (case-insensitive)
    // so the public surface can never directly reveal a valid login identifier.
    // Enforced HERE at the single mint path so every creation route inherits it.
    // For registration this is the only check — the gate draws another username
    // when it fires. For the first-run page it backstops the gate's own check
    // against a control-char evasion: the name is compared AFTER control-strip.
    if (strtolower($name) === $username) {
        return ['ok' => false, 'error' => 'name_equals_username'];
    }
    $hash = ($password !== null && $password !== '') ? qs_password_hash($password) : null;
    $userId = 'usr_' . bin2hex(random_bytes(16));

    $error = null;
    $bootstrap = false;
    $result = qs_users_mutate(function (array &$cfg) use ($name, $username, $hash, $userId, $maxUsers, $setupToken, &$error, &$bootstrap) {
        // THE BOOTSTRAP GATE — both conditions read under the write lock.
        $bootstrap = ($cfg['users'] ?? []) === [];
        if ($bootstrap) {
            // No account exists: the ONLY authorisation is the first-run token.
            // Absent, wrong, malformed and already-consumed all land here — the
            // caller must report them identically (no oracle on which it was).
            if ($setupToken === null || !qs_setup_token_verify($setupToken)) {
                $error = 'setup_token';
                return false;
            }
        } elseif ($setupToken !== null) {
            // An account already exists, so bootstrap is over. Refusing a token
            // here is what makes a lingering token file inert AND closes the
            // race where two concurrent first-run submissions both pass.
            $error = 'setup_complete';
            return false;
        }
        if ($maxUsers > 0 && count($cfg['users'] ?? []) >= $maxUsers) {
            $error = 'full';
            return false;
        }
        foreach (($cfg['users'] ?? []) as $existing) {
            $candidate = $existing['username'] ?? null;
            if (is_string($candidate) && strtolower(trim($candidate)) === $username) {
                $error = 'duplicate';
                return false;
            }
        }
        $cfg['users'][$userId] = [
            'name'               => $name,
            'username'           => $username,
            'status'             => 'active',
            'password_hash'      => $hash,
            'session_generation' => 0, // the kill switch's starting stamp
            'selected_project'   => null,
            'projects'           => [],
        ];
        return true;
    });

    if ($result === true) {
        // Consumed only AFTER users.php is on disk. Burning it inside the
        // callback would strand the deployer permanently if the write then
        // failed: token gone, still no account. The window this leaves is
        // harmless — the registry is no longer empty, so the token is already
        // refused by the 'setup_complete' branch above.
        if ($bootstrap) {
            qs_setup_token_consume();
        }
        return ['ok' => true, 'userId' => $userId, 'username' => $username];
    }
    return ['ok' => false, 'error' => $error ?? 'store'];
}

/**
 * THE FIRST-RUN GATE — the bootstrap sibling of qs_auth_attempt_login /
 * qs_auth_attempt_register, so the first-run page holds no rules of its own.
 *
 * Reached ONLY while the user registry is empty. Authorisation is the install's
 * setup token, which the deployer obtains by reading a file under secure/ —
 * see setupToken.php. This gate does the throttling and the friendly
 * validation; qs_user_create() re-verifies the token under the write lock as
 * the authoritative check (the same gate-then-mint-path pattern the project
 * already uses for name_equals_username).
 *
 * Order matters. An incomplete form is answered first and costs no budget — it
 * guessed nothing. The token is then checked AFTER the throttle has admitted and
 * counted the attempt, so guessing costs budget, and BEFORE the password policy,
 * so someone guessing tokens learns nothing about the install's rules. A token
 * that verifies clears the count: the caller has proved what the throttle
 * guards, so nothing refused after that point — a username that does not fit, a
 * password too short, a creation that lost a race — was a guess. A wrong token
 * whose refusal starts a wait carries it as retry_after.
 *
 * Public self-registration is NOT consulted here. Creating the first account is
 * an installation step, not self-registration, and it must work on a default
 * install where allow_self_registration is false.
 *
 * @return array {ok:true, userId:string}
 *             | {ok:false, error:'setup_complete'|'throttled'|'missing_fields'
 *                |'invalid_token'|'invalid_username'|'name_equals_username'
 *                |'password_too_short'|'server',
 *                retry_after?:int, min_length?:int}
 */
function qs_auth_attempt_setup(string $name, string $username, string $password, string $token): array {
    if ((loadUsersConfig()['users'] ?? []) !== []) {
        return ['ok' => false, 'error' => 'setup_complete'];
    }

    $name = trim($name);
    $username = strtolower(trim($username));
    if ($name === '' || $username === '' || $password === '' || trim($token) === '') {
        return ['ok' => false, 'error' => 'missing_fields'];
    }

    // Keyed per CALLER, not per install: a single throttle key would let any
    // stranger lock the deployer out of their own first-run page. Brute force is
    // not the defence here (256 bits of entropy is) — this is a noise damper. The
    // caller is its address as every per-address limit counts it (an IPv6 one by
    // its first 64 bits), and the attempt joins that address's sign-in count too.
    $throttleKey = 'setup:' . qs_client_address_key();
    $wait = qs_login_throttle_admit($throttleKey, $starts);
    if ($wait > 0) {
        return ['ok' => false, 'error' => 'throttled', 'retry_after' => $wait];
    }

    if (!qs_setup_token_verify($token)) {
        // Counted when admitted. The refusal that starts a wait carries it, as the
        // next attempt's 'throttled' would: it depends on the caller's count alone.
        return $starts > 0
            ? ['ok' => false, 'error' => 'invalid_token', 'retry_after' => $starts]
            : ['ok' => false, 'error' => 'invalid_token'];
    }
    qs_login_throttle_clear($throttleKey);

    $cfg = qs_registration_config();
    if (!qs_valid_username($username)) {
        return ['ok' => false, 'error' => 'invalid_username'];
    }
    // The public display name must differ from the private login identifier
    // (see qs_user_create — the mint path re-checks after control-strip).
    if (strtolower($name) === $username) {
        return ['ok' => false, 'error' => 'name_equals_username'];
    }
    if (mb_strlen($password) < $cfg['min_password_length']) {
        return ['ok' => false, 'error' => 'password_too_short', 'min_length' => $cfg['min_password_length']];
    }

    $created = qs_user_create($name, $username, $password, $cfg['max_users'], $token);
    if ($created['ok']) {
        // FIRST RUN, and the only moment it can happen: give this account the
        // projects QuickSite shipped (nobody owns them yet — see firstRun.php)
        // and name it in the operator list. Deliberately AFTER the account is on
        // disk and deliberately non-fatal: the account must stay usable even if
        // a directory refuses a write, because the panel is where the deployer
        // would fix that.
        require_once __DIR__ . '/firstRun.php';
        qs_first_run_bootstrap($created['userId']);
        return ['ok' => true, 'userId' => $created['userId']];
    }
    switch ($created['error']) {
        case 'setup_token':
            // Lost a race with a concurrent consumer, or the file vanished
            // between this gate and the lock. Same uniform answer.
            return ['ok' => false, 'error' => 'invalid_token'];
        case 'setup_complete':
            // Someone else finished the bootstrap first.
            return ['ok' => false, 'error' => 'setup_complete'];
        case 'name_equals_username':
            return ['ok' => false, 'error' => $created['error']];
        default:
            return ['ok' => false, 'error' => 'server'];
    }
}

/**
 * How many usernames one registration may draw before it gives up. A convention,
 * not a setting: qs_suggest_username() has ~676 million names, so even a second
 * draw is rare, and the bound exists so the loop provably ends. Reaching it fails
 * closed — nothing is created.
 */
const QS_REGISTER_USERNAME_DRAWS = 5;

/**
 * THE registration gate — shared by the public `register` command and the admin
 * register page (the qs_auth_attempt_login pattern): ONE flag-check +
 * flood-control + creation path.
 *
 * NOBODY CHOOSES THE USERNAME. This gate draws one (qs_suggest_username) and
 * mints the account through qs_user_create(), which checks that it is free under
 * the users.php write lock. A drawn name that is taken — or that happens to
 * equal the display name — is drawn again, up to QS_REGISTER_USERNAME_DRAWS
 * times; running out fails closed as 'server'. So a caller supplies no
 * identifier to probe, and a collision happens on a name the caller never sees:
 * there is no taken username to report, or to hide. A taken name costs one more
 * bcrypt (qs_user_create hashes before it takes its lock), so a collision shows
 * as time — which says only that some name nobody asked for was taken.
 *
 * The stored username comes back in the result, because the person registering
 * needs it to sign in and has no other way to learn it. It is the PRIVATE login
 * identifier: a caller hands it to that person — the command's response, the
 * panel's own pre-sign-in session — and to nothing else: never a URL, a log, or
 * a cookie of its own.
 *
 * Flood control counts the REGISTRATION, not the draws, and is admitted before
 * anything is drawn (qs_registration_throttle_admit): one attempt against the
 * caller's IP whatever happens next, and a place in the install-wide hourly cap
 * that only a real creation keeps — every other ending hands it back.
 *
 * Self-registration NEVER bootstraps an install. It passes no setup token, so on
 * an EMPTY registry the mint path refuses it and this gate reports
 * 'setup_required' (while self-registration is off, 'registration_disabled'
 * answers first) — the first account is created only through the first-run
 * page, whose authorisation is a file under secure/. That keeps
 * allow_self_registration meaning exactly what it says ("the public register
 * endpoint is open") and leaves ONE unauthenticated account-creating surface
 * during bootstrap instead of two.
 *
 * @return array {ok:true, userId:string, username:string}
 *             | {ok:false, error:'registration_disabled'|'registration_closed'
 *                |'setup_required'|'missing_fields'|'password_too_short'
 *                |'throttled'|'server', retry_after?:int, min_length?:int}
 */
function qs_auth_attempt_register(string $name, string $password): array {
    $cfg = qs_registration_config();
    if (!$cfg['allow_self_registration']) {
        return ['ok' => false, 'error' => 'registration_disabled'];
    }
    $name = trim($name);
    if ($name === '' || $password === '') {
        return ['ok' => false, 'error' => 'missing_fields'];
    }
    if (mb_strlen($password) < $cfg['min_password_length']) {
        return ['ok' => false, 'error' => 'password_too_short', 'min_length' => $cfg['min_password_length']];
    }

    $hour = null;
    $wait = qs_registration_throttle_admit($cfg, $hour); // once per registration, however many draws
    if ($wait > 0) {
        return ['ok' => false, 'error' => 'throttled', 'retry_after' => $wait];
    }

    // The hourly place just reserved is kept only by a real creation; every
    // other way out of this block hands it back, an exception included.
    $created = null;
    try {
        for ($draw = 0; $draw < QS_REGISTER_USERNAME_DRAWS; $draw++) {
            $created = qs_user_create($name, qs_suggest_username(), $password, $cfg['max_users']);
            if ($created['ok']) {
                return ['ok' => true, 'userId' => $created['userId'], 'username' => $created['username']];
            }
            if ($created['error'] === 'duplicate' || $created['error'] === 'name_equals_username') {
                continue; // this name cannot be the new account's — draw another
            }
            if ($created['error'] === 'full') {
                return ['ok' => false, 'error' => 'registration_closed'];
            }
            if ($created['error'] === 'setup_token') {
                // Empty registry: this install has not been bootstrapped yet, and
                // registration is not the way to do it (see the note above).
                return ['ok' => false, 'error' => 'setup_required'];
            }
            return ['ok' => false, 'error' => 'server'];
        }
        return ['ok' => false, 'error' => 'server'];
    } finally {
        if (!($created['ok'] ?? false)) {
            qs_registration_throttle_release($hour);
        }
    }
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
    $config = loadAuthConfig();
    $corsConfig = $config['cors'] ?? [];
    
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
    } else {
        http_response_code(403);
        header('Content-Type: application/json');
        echo json_encode([
            'status' => 403,
            'code' => 'cors.origin_not_allowed',
            'message' => 'Origin not allowed by CORS policy'
        ]);
        exit;
    }
}

/**
 * Send 401 Unauthorized response.
 *
 * ⚠ BUILT BY ApiResponse, not by hand. Both refusal helpers below used to
 * compose their own array and `echo json_encode(...)`, which cost three things:
 * the response bypassed `qs_scrub_path_string()`, so any path that reached a
 * refusal message would have travelled out unrewritten; it bypassed the
 * envelope's own rules (a missing message became a silent empty string rather
 * than a reported 500); and it bypassed `ApiResponse`'s beforeSend callback, so
 * no refusal could ever be logged no matter what the logging gate said.
 *
 * The hint travels under `data`, where every other command puts one. There is
 * no top-level `hint` field on the envelope any more.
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

    header('WWW-Authenticate: Bearer realm="Template Vitrine Management API"');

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
 * note on sendUnauthorizedResponse for why these are no longer hand-composed.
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
