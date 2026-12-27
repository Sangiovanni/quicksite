<?php
/**
 * The user interface, its optional part about storage: how much a person may
 * keep on the disk, how much of it is used, and whom a project's bytes are
 * charged to.
 */

declare(strict_types=1);

namespace QuickSite;

/**
 * What an implementation of the user interface may keep of a person's storage: storage(), answering their figure; mayGrow(), answering whether a write may add bytes; projectHolds() and personHolds(), told what a project and a person hold.
 *
 * Optional: an implementation that keeps no storage doesn't implement it.
 * There is then no limit: nothing is asked before a write and nothing told
 * after it, and the panel draws no total.
 *
 * The engine measures: it alone knows what a project takes on the disk. Whom
 * those bytes are charged to, how much that person may hold, and who may read
 * their figure are the implementation's alone: the engine asks, follows the
 * answer, and learns nothing of an owner.
 *
 * An implementation may keep the figures it is told, or keep none and ask:
 * qs_project_size($project) and qs_personal_snippets_space($userId), functions
 * of the engine's (<secure>/src/functions/spaceUsage.php), answer what a project
 * and a person's own snippets hold now, and tell nothing back. One that keeps
 * them asks for a project it was never told of: put in place where projects are
 * there already, it has been told of none.
 *
 * What the engine cannot read it tells nothing of, rather than a size without
 * it: a figure told before stands until the next. Asked, qs_project_size()
 * then answers the last size known, and qs_personal_snippets_space() null.
 *
 * The limit is soft: nothing is held between the answer and the write, and two
 * writes at once may both pass.
 *
 * A project handed to somebody else is asked about by no method here: whoever
 * answers membership() decides whether its new owner may hold it. The shipped
 * implementation doesn't look.
 *
 * A person whose account is gone: the engine keeps their own snippets, outside
 * every project, until it is told, by qs_person_gone(). The bytes of a project
 * they owned go with the project. UserAccounts::operation() says how a person
 * is deleted.
 */
interface UserStorage
{
    /** A number of bytes: an integer from 0. */
    public const BYTES = ['type' => 'integer', 'minimum' => 0];

    /**
     * The schema of a person's figure: total, how many bytes they may hold, or null for no limit; used, what counts against it, one entry an app, each with its label and its amount.
     *
     * The first entry is this installation's own, and is always there; the
     * others are what else counts against the same total, none where nothing
     * else does. A label is the implementation's word for the app, shown as it
     * is. What is left is the total less every amount: the engine computes it
     * and never keeps it.
     */
    public const FIGURE = [
        'type' => 'object',
        'required' => ['total', 'used'],
        'properties' => [
            'total' => ['type' => ['integer', 'null'], 'minimum' => 0],
            'used' => ['type' => 'array', 'items' => [
                'type' => 'object',
                'required' => ['label', 'amount'],
                'properties' => ['label' => ['type' => 'string', 'maxLength' => 64], 'amount' => self::BYTES],
                'additionalProperties' => false,
            ]],
        ],
        'additionalProperties' => false,
    ];

    /**
     * The schema of storage()'s answer: a person's figure, and charged, the projects of this installation whose bytes are charged to them.
     *
     * A project the engine doesn't hold is no wrong answer, one deleted makes
     * it so, and neither is an id named twice: the engine drops them.
     */
    public const STORAGE = [
        'type' => 'object',
        'required' => ['total', 'used', 'charged'],
        'properties' => self::FIGURE['properties'] + ['charged' => ['type' => 'array', 'items' => UserAccess::PROJECT]],
        'additionalProperties' => false,
    ];

    /**
     * The schema of mayGrow()'s answer: allowed, whether the write goes on; figure, the figure of the person charged while the implementation lets this caller read it, otherwise null.
     *
     * The engine reads the figure of a refusal alone, to say it: an
     * implementation may leave it null with a yes.
     */
    public const GROWTH = [
        'type' => 'object',
        'required' => ['allowed', 'figure'],
        'properties' => ['allowed' => ['type' => 'boolean'], 'figure' => ['type' => ['object', 'null']] + self::FIGURE],
        'additionalProperties' => false,
    ];

    /**
     * Returns a person's figure and the projects charged to them, as STORAGE says. It spends nothing.
     *
     * The engine asks it as a page that shows the figure is drawn, and for the
     * account door's allowance. It draws a row for each project charged, which
     * it measures itself. A figure may be old: what other apps use comes from
     * elsewhere.
     *
     * @return array{total: int|null, used: non-empty-list<array{label: string, amount: int}>, charged: list<string>}
     */
    public function storage(string $userId): array;

    /**
     * Returns whether a write may add bytes, as GROWTH says: to the project given; or with null to what the caller holds outside any project, or to a project they are about to make, whose bytes are theirs until projectCreated() is told.
     *
     * The person asked about is the caller, whatever they call with: what an
     * agent writes for them is asked about as theirs. They are never named as
     * the one charged: whom the project's bytes are charged to is this method's
     * to find, and figure is what the caller may know of them. A project it was
     * told nothing of is one the caller is making. The bytes are the
     * net growth, what the write brings in less what it frees. Zero asks only
     * whether the person charged is over their total: it is what the engine
     * asks before a small write, whose size it doesn't weigh, before a project
     * is made, and of a build already on the disk, which projectHolds() was
     * told of just before. Nothing is told before any other question: where
     * bytes are brought in, qs_project_size() answers the project as it is on
     * the disk at that moment, and measures it only when it is asked.
     *
     * It is asked before almost every write, most often by a command that holds
     * its project meanwhile, so it must be local and quick: a request that
     * changes the same project here would wait for its own answer.
     * Answer from the last figure known. But a no from an old figure may be
     * wrong for good, since what an edit takes off is told at a project's
     * next measure alone: before it refuses a question of zero bytes, an
     * implementation that keeps figures asks qs_project_size() again for the
     * projects it counts.
     *
     * @return array{allowed: bool, figure: array{total: int|null, used: non-empty-list<array{label: string, amount: int}>}|null}
     */
    public function mayGrow(string $userId, ?string $project, int $bytes): array;

    /**
     * Tells what a project holds now: its whole size and never a change, so that a notice lost or told twice is put right by the next.
     *
     * The engine tells it once a command that added, freed or moved bytes has
     * ended, whether it succeeded or not; as a page that shows the sizes measures the
     * project again; and just before it asks about a build, whose bytes are on
     * the disk already. The size is measured, but after an upload, an edit or a
     * file moved: it is then the last measure and what was written since, while
     * that measure is a few minutes old at most. What an edit takes
     * off comes with the next measure, which corrects whatever was told. A
     * project deleted is told by projectDeleted() alone. What this throws
     * changes no answer: PHP's error log says it.
     *
     * Requests that end together tell the last figure last: one that finds a
     * later figure once it has told its own tells that one after it, so the
     * same size may come twice. An older one stays the last, until the
     * project's next notice, in three cases: a request killed outright before
     * it told what it wrote; an installation whose cache folder the engine
     * can't write; a hundred writes that overtake one and the same notice.
     */
    public function projectHolds(string $project, int $bytes): void;

    /**
     * Tells what a person holds outside any project, their own snippets: the whole size and never a change, once a command has changed it. What this throws changes no answer: PHP's error log says it.
     */
    public function personHolds(string $userId, int $bytes): void;
}
