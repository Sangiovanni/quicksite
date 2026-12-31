<?php
/**
 * The user interface, its optional part: operation(), which answers at the
 * account door whatever is about a person alone.
 */

declare(strict_types=1);

namespace QuickSite;

/**
 * What an implementation of the user interface may answer at the account door: operation(), handed each name of the operations it offers, such as signing in, and any other a client sends.
 *
 * Optional: an implementation that recognizes people elsewhere, behind a
 * sign-in service for example, doesn't implement it, and offers no operation.
 * The operations, their fields and their refusals are the implementation's,
 * and the engine reads none of them but one. Where listAgentTokens is offered,
 * the panel asks it by itself, for somebody signed in, once for each page and
 * before its first byte, and reads of its data what COMMAND_API.md says
 * (Connecting an agent). Three members of its `allows` may be left out: ranks,
 * a number for each role, one doing no more than one of a higher number;
 * reads_only, the roles offered that let an agent change nothing; and projects,
 * how many one agent may be given. The panel says of a role, and of that limit,
 * only what they say. A refusal, a fault or another shape is no list there,
 * and stops no page; a slow answer holds each of them. The cookies its answer
 * asks for are sent with the page; one it clears ends no preview's pass there,
 * as one cleared at the account door does.
 */
interface UserAccounts
{
    /** A message of operation()'s answer or of one of its errors: never empty, nor white space alone. */
    public const OPERATION_MESSAGE = ['type' => 'string', 'pattern' => '[^ \t\n\r\x00\x0B]'];

    /**
     * The schema of operation()'s answer: status, code and message always; data, errors, cookies and retry_after when it has any.
     *
     * status is an integer from 200 to 299 or from 400 to 599, but 204 and
     * 205, which hold no body: JSON alone, so no redirect; a wrong one is a
     * wrong answer, which a schema can't say. code is `<area>.<what>`, in
     * lowercase snake case. data is an object's members, any JSON values,
     * numbers with a fraction included, since the engine doesn't read them.
     * errors are each {field, code, message}. cookies are what an answer of
     * identify() may ask for, sent after identify()'s. retry_after is a whole
     * number of seconds, from 1. Nothing else: an answer sets no header.
     */
    public const OPERATION = [
        'type' => 'object',
        'required' => ['status', 'code', 'message'],
        'properties' => [
            'status' => ['type' => 'integer', 'minimum' => 200, 'maximum' => 599],
            'code' => ['type' => 'string', 'pattern' => People::ANSWER_CODE],
            'message' => self::OPERATION_MESSAGE,
            'data' => ['type' => ['object', 'array']],
            'errors' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'required' => ['field', 'code', 'message'],
                    'properties' => [
                        'field' => ['type' => 'string'],
                        'code' => ['type' => 'string', 'pattern' => People::ANSWER_CODE],
                        'message' => self::OPERATION_MESSAGE,
                    ],
                    'additionalProperties' => false,
                ],
            ],
            'cookies' => UserRecognition::COOKIES,
            'retry_after' => ['type' => 'integer', 'minimum' => 1],
        ],
        'additionalProperties' => false,
    ];

    /**
     * Answers an operation at the account door, whole, as OPERATION says: a person's own business, which the engine hands on and doesn't read.
     *
     * The name has OPERATION_NAME's shape, and may be one the implementation
     * doesn't know or doesn't offer: answering it is the implementation's, the
     * engine checking no list. Eight names never come here, being the engine's
     * to answer: whoAmI, accountOptions, allowance, selectProject, starProject,
     * setPreference, disconnect and guide. fields are what the request sent, as the request
     * holds them: unchecked, their shape is the implementation's to check.
     * userId is who identify() answered for this request, or null for nobody;
     * never anything the client sent.
     *
     * It is never handed a request that came with an agent (UserAgentAccess):
     * what is answered here is the person's own, and the door refuses it to an
     * agent before, whatever the name. So an operation that makes, lists or ends
     * the credentials of a person's agents is out of the reach of every one.
     *
     * A PERSON DELETED. Their account, and which projects are theirs, are the
     * implementation's; the engine keeps the projects' files, and a few things
     * of the person's outside any project. Three functions of the engine's
     * settle it, which an implementation calls from here, for the person who
     * asks, or for another application of the same people that asks for them,
     * at an operation of its own that it authenticates itself:
     *
     *   Can they go?  Nothing changes, whoever asks and however often:
     *
     *     $kept = qs_person_kept($userId);   // ['snippets', 'rates']: what will go with them
     *
     *   with what the implementation alone knows: the projects they own, and
     *   who else is in each. The words may grow with what QuickSite does: one
     *   you do not know is something kept.
     *
     *   Delete.  A look again first: what was answered to the question is old by
     *   now, somebody may have come into one of the projects, and another
     *   application may have taken minutes to answer. Then the projects, then
     *   the person, so that no project is ever left to nobody, and what stops
     *   in the middle is asked for again:
     *
     *     // under what keeps anybody from coming into these projects, or from being given one:
     *     // what they own now, and who else is in each. Not what was agreed to? Answer that, and stop.
     *     $done = qs_projects_delete($theirs);
     *     if ($done['outcome'] !== 'deleted' || $done['unknown'] !== []) {
     *         // The person stays, and it is asked for again. `busy`: none is deleted. `failed`:
     *         // those in $done['deleted'] alone are. `refused`: $done['project'] is no project's id.
     *         // $done['unknown']: ids no folder has here; projectDeleted() was told of them too.
     *     }
     *     // the implementation forgets the person, and then
     *     $left = qs_person_gone($userId);   // []: nothing of theirs is left here
     *
     * Asking again does no harm: what is gone already is no fault, and what is
     * left goes. qs_projects_delete() is in
     * <secure>/src/functions/projectDeletion.php, which says all it answers;
     * the other two are in <secure>/src/functions/userInterface.php. What stays
     * is said there: the lines of the history and of the security trail, with
     * the user id.
     *
     * @param array<array-key, mixed> $fields
     * @return array<string, mixed>
     */
    public function operation(string $name, #[\SensitiveParameter] array $fields, ?string $userId, #[\SensitiveParameter] UserRequest $request): array;
}
