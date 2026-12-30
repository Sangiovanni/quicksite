<?php
/**
 * securityLog.php — the installation-wide security trail.
 *
 * WHAT THIS IS FOR, AND WHY IT IS NOT THE COMMAND LOG.
 *
 * Signing in, failing to sign in, signing out, creating an account, changing a
 * password and deleting an account are events the command log does not record,
 * because none of them is a command: each is an operation of the user interface,
 * answered at the account door (/management/account/<name>). Accepting or
 * declining an invitation and leaving a project are commands, whose lines a
 * project's people never see, and they say who can reach a project: they are
 * recorded here too. So is a project that is gone, whoever deleted it: its own
 * history goes with it. And so is each step by which a program comes to call for
 * a person, and ceases to: its connection made, asked for, confirmed or refused,
 * its token given, its end.
 *
 * The implementation that answers writes the line: the shipped example does,
 * through qs_security_log(). A deployer's own implementation writes what it
 * chooses, here or in a record of its own. The line of a project that is gone is
 * the engine's (projectDeletion.php), whichever implementation there is.
 *
 * They belong to
 * an ACCOUNT and an INSTALLATION, not to a project, so the per-project trail has
 * no bucket for them that anyone can read — and folding them into `_global`
 * would give one file two audiences and two retention policies.
 *
 * WHAT READS IT: nothing, deliberately, in this release. The operator reads the
 * file on the server; filesystem access IS the credential, the same reasoning
 * that makes session-sweep a script rather than a command — clearing or reading
 * an installation-wide store is not something a per-project role could authorise,
 * and QuickSite has no tier above a project owner. The operator's `log-prune`
 * removes its days past an age (QS_SECURITY_LOG_PRUNE_DAYS by default).
 *
 *   <secure>/logs/_security/security_<YYYY-MM-DD>.jsonl
 *
 * One entry per line, appended by the command log's writer (qs_log_append()),
 * which never reads the day's file to write it.
 *
 * The `_` prefix marks it as not a project bucket, matching `_global`; a project
 * can never be named either, because is_valid_project_name requires a leading
 * letter.
 *
 * THREE RULES THIS FILE MUST NEVER BREAK
 *
 *   - **No credential is ever written.** Not a password, not a token, not a
 *     session id. Every detail payload goes through the same deny-by-default
 *     redaction the command log uses (qs_log_redact_secrets), so a caller that
 *     hands this function a body containing a password gets `[redacted]` rather
 *     than a leak. A failed sign-in records neither what was tried nor the
 *     username it was tried with: the implementation that records it hands
 *     over a keyed digest of that username, which it alone can make again. The
 *     username is half of a credential, and whatever was typed into its field
 *     — sometimes a password — is to be treated as one.
 *   - **Nobody is named.** An entry says whose account it is about by its user id
 *     alone, never by a display name; and, when an agent called for that person,
 *     which one by its id alone.
 *   - **A logging failure never breaks authentication.** Every path returns a
 *     bool and none throws. If the disk is full, the sign-in still succeeds or
 *     fails on its own merits.
 */

require_once __DIR__ . '/LoggingManagement.php'; // qs_log_append, qs_log_redact_secrets, generateLogId

/** The bucket, beside `_global` and the `p/` project tree. */
const QS_SECURITY_LOG_BUCKET = '_security';

/**
 * How many days of the trail the operator's `log-prune` keeps when no --security-days
 * is given: longer than the command log's, as a trail is read after the fact, when
 * something is found. Its day files are pruned by the command log's rules
 * (LoggingManagement.php, qs_log_day_of() and the margin around today).
 */
const QS_SECURITY_LOG_PRUNE_DAYS = 365;

/**
 * Event names. A closed vocabulary, so a reader can grep one string and a probe
 * can assert every emitting site uses a name that exists.
 */
const QS_SEC_SIGNIN_SUCCESS   = 'auth.signin_success';
const QS_SEC_SIGNIN_FAILURE   = 'auth.signin_failure';
const QS_SEC_SIGNOUT          = 'auth.signout';
const QS_SEC_UNAUTHENTICATED  = 'auth.unauthenticated_request';
const QS_SEC_ACCOUNT_CREATED  = 'account.created';
const QS_SEC_PASSWORD_CHANGED = 'account.password_changed';
const QS_SEC_ACCOUNT_DELETED  = 'account.deleted';
const QS_SEC_MEMBERSHIP       = 'membership.changed';
/** What became of an agent, a program that calls for a person: `detail.agent`, its id, and `detail.action`, what a person did about it or the program about its connection (AgentOperations, in the shipped example). */
const QS_SEC_AGENT            = 'agent.changed';
/** A project is gone (`detail.project`), its actor who deleted it, or null when an implementation of the user interface did for nobody recognized (projectDeletion.php). */
const QS_SEC_PROJECT_DELETED  = 'project.deleted';
/** A throttle's store (`detail.store`: login or registration) could not be read or written: an attempt waited instead. */
const QS_SEC_THROTTLE_UNAVAILABLE = 'auth.throttle_unavailable';

/** Every event name this file defines. Used by the probe's non-vacuity control. */
function qs_security_events(): array {
    return [
        QS_SEC_SIGNIN_SUCCESS, QS_SEC_SIGNIN_FAILURE, QS_SEC_SIGNOUT,
        QS_SEC_UNAUTHENTICATED, QS_SEC_ACCOUNT_CREATED, QS_SEC_PASSWORD_CHANGED,
        QS_SEC_ACCOUNT_DELETED, QS_SEC_MEMBERSHIP, QS_SEC_AGENT, QS_SEC_PROJECT_DELETED, QS_SEC_THROTTLE_UNAVAILABLE,
    ];
}

/** Today's security file. */
function qs_security_log_path(?string $date = null): string {
    $date = $date ?? date('Y-m-d');
    return LOGS_PATH . '/' . QS_SECURITY_LOG_BUCKET . '/security_' . $date . QS_LOG_DAY_EXT;
}

/**
 * The request's origin, as far as it can be trusted.
 *
 * ⚠ REMOTE_ADDR ONLY. `X-Forwarded-For` and friends are caller-supplied headers:
 * behind a proxy they are the useful value, and directly exposed they are a
 * field an attacker writes. Recording the forwarded value unconditionally would
 * let anyone forge their own audit trail, so this records what the web server
 * observed. An operator behind a reverse proxy reads their proxy's own log for
 * the client address.
 */
function qs_security_source(): array {
    $ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
    return [
        'ip' => (string)($_SERVER['REMOTE_ADDR'] ?? ''),
        // Bounded: a user agent is caller-controlled and unbounded in principle.
        'user_agent' => $ua === '' ? null : mb_substr($ua, 0, 256),
    ];
}

/**
 * The agent an event's line names beside its account: the one that calls for the person
 * whose account it is, by its id. Nothing for a person's own request, for an event about
 * somebody else than the caller, and where no request was asked about (a tool, a script).
 *
 * @return array{agent?: array{id: string}}
 */
function qs_security_actor_agent(?string $userId): array {
    $agent = function_exists('qs_caller_agent') ? qs_caller_agent() : null;
    return $agent === null || $userId !== qs_caller_id() ? [] : ['agent' => ['id' => $agent['id']]];
}

/**
 * Record one security event.
 *
 * @param string      $event  One of the QS_SEC_* names.
 * @param array       $detail Event-specific fields. Redacted before writing, so
 *                            it is safe to pass a request body straight in.
 * @param string|null $userId The account the event is about, when known. Null
 *                            for a failed sign-in, where no account is resolved.
 * @return bool               True when the entry was written. Never throws. An
 *                            entry not written leaves one line in PHP's error log.
 */
function qs_security_log(
    string $event,
    array $detail = [],
    ?string $userId = null
): bool {
    try {
        $entry = [
            'id'        => generateLogId(),
            'timestamp' => date('c'),
            'event'     => $event,
            'actor'     => [
                'user_id' => $userId,
            ] + qs_security_actor_agent($userId),
            'source'    => qs_security_source(),
            'detail'    => qs_log_redact_secrets($detail),
        ];

        return qs_log_append(qs_security_log_path(), $entry);
    } catch (Throwable $e) {
        // A security record is worth having and never worth a 500. The operator
        // finds out from the PHP error log that the trail has a hole in it.
        error_log('QuickSite securityLog: could not record ' . $event . ' (' . $e->getMessage() . ')');
        return false;
    }
}
