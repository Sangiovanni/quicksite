<?php
/**
 * The user interface, its optional part about memberships: membership(),
 * which answers what the member commands hand on.
 */

declare(strict_types=1);

namespace QuickSite;

/**
 * What an implementation of the user interface may answer of who belongs to a project: membership(), handed each member command somebody was allowed to run, and answering it whole.
 *
 * Most act on a project's people. The others are a person's own, about the
 * projects they belong to, are invited to or ask to join: anybody signed in may
 * run them, and the implementation is the one that looks at whose they are.
 *
 * Optional: an implementation that keeps no members doesn't implement it. Each
 * member command then answers one refusal of the engine's own, and the panel's
 * Members page says so. The roles, their order, who may give which, what a
 * person must agree to and what they are told are the implementation's; so are
 * its refusals. The engine applies none of them, and keeps nothing of an answer.
 */
interface UserMemberships
{
    /**
     * The schema of membership()'s answer: status, code and message always; data, errors and retry_after when it has any.
     *
     * They are what UserAccounts::OPERATION says of an operation's, but for
     * the cookies: a command's answer sets none. A status of 204, 205 or from
     * 300 to 399, and data that is a list, are wrong answers too, which a
     * schema can't say.
     */
    public const MEMBERSHIP = [
        'type' => 'object',
        'required' => UserAccounts::OPERATION['required'],
        'properties' => [
            'status' => UserAccounts::OPERATION['properties']['status'],
            'code' => UserAccounts::OPERATION['properties']['code'],
            'message' => UserAccounts::OPERATION['properties']['message'],
            'data' => UserAccounts::OPERATION['properties']['data'],
            'errors' => UserAccounts::OPERATION['properties']['errors'],
            'retry_after' => UserAccounts::OPERATION['properties']['retry_after'],
        ],
        'additionalProperties' => false,
    ];

    /**
     * Answers a member command, whole, as MEMBERSHIP says; the engine sends the answer as the command's own.
     *
     * The name is the command's. fields are the ones the command declares
     * (memberVerbs.php), each of its kind and there when it is required; a
     * word left empty is handed on empty. Nothing more is checked: whether a
     * role exists, how long a note may be, whether the person named is
     * anybody's account are the implementation's to refuse. userId is who
     * identify() answered: always somebody. project is the project the command
     * runs in, which exists, allowed() having named the command for that person
     * there; its name, as the engine holds it then, is in fields as
     * project_name, for what the implementation keeps to show somebody who
     * can't read it from the project.
     *
     * It is a person who asks, always: no member command is handed on for an
     * agent that calls for them (UserAgentAccess). userId alone would say the
     * person, and a rule of rank would act with their whole weight.
     *
     * project is null for a person's own command: allowed() was asked nothing,
     * since it is open to everybody signed in. The project it is about, when it
     * is about one, is in fields as project: an id of a project's shape, which
     * may be no project's. An answer that differs between an id no project has
     * and a project the person has nothing to do with tells them which ids exist.
     *
     * listMyMemberships is asked once for each page of the panel, which shows
     * the person's role and what waits for them from it: its data holds
     * memberships, a list whose rows say project and role, and counts, whole
     * numbers: invitations and notices, which wait for them, and to_decide, the
     * people who wait in the projects where they may read who does. A role or a
     * number that is not there is not shown. Of listMembers and getProjectRoster
     * the Members page reads roles and join_policy, to draw its sections. The
     * engine reads nothing else of any answer: the panel's scripts read the rest,
     * by the names help gives.
     *
     * deleteProject is handed on too, before the project goes, with
     * project_name alone: it is how the implementation learns a name to tell
     * the project's people, and who deletes it. Its answer changes nothing;
     * projectDeleted() follows. It is no member command, and an agent allowed to
     * delete a project comes here as its person, who is the one named as
     * deleting it. When nobody recognized deletes the project (the
     * implementation itself, for a request it authenticated: UserAccess,
     * projectDeleted()), it is not handed on: projectDeleted() comes alone.
     *
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    public function membership(string $name, array $fields, string $userId, ?string $project): array;
}
