<?php
/**
 * Who belongs to each project, and each person's own side of it: the example's
 * files, the one writer of them, and how a change that reaches several files is
 * never left half made.
 */

declare(strict_types=1);

namespace QuickSite\UserExamples;

use Closure;
use QuickSite\People;
use QuickSite\Schema;
use QuickSite\UserAccess;
use QuickSite\UserRecognition;
use RuntimeException;
use Throwable;

/**
 * Keeps who belongs to each project, in a roster a project, and what each person sees of it, in a file a person; nothing else opens these files.
 *
 * In the example's data folder, memberships/ holds:
 *
 *   rosters/<project's id>.json      the project's roster: its owner, its
 *       members with their role and the day they joined, the invitations and
 *       the requests that wait, and whether anybody may ask to join. It
 *       decides: no other file says who may do what there.
 *   people/<hash>.json               one person, whose user id is inside and
 *       whose name is the id's SHA-256: the projects they belong to, are
 *       invited to or asked to join, the notices that wait for them, the
 *       project they selected, the projects they starred, their preferences.
 *   unfinished/<project's id>.json   a change of a roster that has not
 *       reached every person's file yet: there for a moment.
 *
 * Beside a roster and a person's file, a file of the same name ending in
 * .lock: whoever changes one holds it, and it goes with the file.
 *
 * A person's projects are drawn from the rosters, by one function, so that
 * their list is read from one small file however many projects there are. A
 * change of a roster writes first what it is about to do (unfinished/), takes
 * the project out of the file of whoever stops belonging to it, then writes
 * the roster, and the change has happened; then it brings the file of each
 * person it concerns in line, and removes the unfinished file. So nobody is
 * ever answered that they belong to a project whose roster does not hold them,
 * and a change stopped anywhere is finished by whoever meets it next: the next
 * change of that roster, or person(), which no reader goes round and which
 * reads the roster itself for what it can't finish.
 *
 * Locks are taken in one order, so that nobody ever waits for somebody who
 * waits for them: the accounts' (whoever makes a person the owner of a project
 * holds it, so that the account can't go meanwhile), then the rosters', then a
 * person's. Several rosters are held by hold() alone, in the order of their
 * ids; whoever holds one never asks for person(), which may wait for another.
 *
 * To repair by hand: correct the roster, then create unfinished/<project's
 * id>.json holding {}. It names nobody, which means everybody: the next
 * request brings every person's file in line with that roster.
 *
 * A roster that is wrong stops whatever reads it, with a line in PHP's error
 * log: it is never taken for an empty one.
 */
final class Memberships
{
    /** The folder, in the example's data folder. */
    public const FOLDER = 'memberships';

    /** The notices about a project the person does not belong to: each goes the moment they belong to it, are invited to it or ask to join it. */
    public const OUTSIDE = ['refused', 'removed', 'deleted'];

    /** The notice that a person's request to join was approved, with the role it gave: it goes with the membership. */
    public const APPROVED = 'approved';

    /** The notice that somebody else changed a person's role: it goes with the membership. */
    public const ROLE_CHANGED = 'role_changed';

    /** The notice that a proposal a person made was refused, with the reason: it goes with the membership. There is one for each person proposed, kept under the key refusedProposal() gives. */
    public const PROPOSAL_REFUSED = 'proposal_refused';

    /** Whether anybody may ask to join: the two answers. A roster that says nothing is closed. */
    public const JOIN_POLICIES = ['closed', 'open'];

    /** What every file holds at least: an object. Its members are checked by the function that reads it. */
    private const ANY_OBJECT = ['type' => ['object', 'array']];

    /** The shape of a person's file. */
    private const PERSON = [
        'type' => 'object',
        'required' => ['user_id'],
        'properties' => [
            'user_id' => UserRecognition::USER_ID,
            'projects' => self::ANY_OBJECT,
            'notices' => self::ANY_OBJECT,
            'selected' => ['type' => ['string', 'null']],
            'stars' => ['type' => 'array', 'items' => UserAccess::PROJECT],
            'preferences' => self::ANY_OBJECT,
        ],
    ];

    /** One reader per data folder and per request, so that every part sees the changes of the others. */
    private static array $shared = [];

    private readonly string $folder;

    private readonly Closure $clock;

    private readonly Closure $reached;

    /** @var array<string, array<string, mixed>|null> the rosters read in this request, null for a project that has none */
    private array $rosters = [];

    /** @var array<string, array<string, mixed>> the people's files read in this request */
    private array $people = [];

    /** @var array<string, array{name: string, by: string|null}> the projects about to be forgotten, each with its name and who deletes it */
    private array $closing = [];

    /** @var array<string, resource> the locks of the rosters this request holds for longer than one change, by project (hold()) */
    private array $holding = [];

    /**
     * @param string $dataFolder the example's data folder
     * @param (Closure(): int)|null $clock the time now, in whole seconds since 1970-01-01 UTC
     * @param (Closure(string): void)|null $reached called as a change reaches each of its steps, for a probe that stops there: announced, taken, written, told_one, told
     */
    public function __construct(string $dataFolder, ?Closure $clock = null, ?Closure $reached = null)
    {
        $this->folder = rtrim(str_replace('\\', '/', $dataFolder), '/') . '/' . self::FOLDER;
        $this->clock = $clock ?? time(...);
        $this->reached = $reached ?? static function (string $step): void {
        };
    }

    /**
     * Returns the memberships of a data folder: the same object however often it is asked for in a request.
     */
    public static function at(string $dataFolder): self
    {
        $dataFolder = rtrim(str_replace('\\', '/', $dataFolder), '/');
        return self::$shared[$dataFolder] ??= new self($dataFolder);
    }

    /**
     * Drops what was read: for a process that answers more than one request, each of which reads the files as they are then.
     */
    public function reset(): void
    {
        $this->rosters = [];
        $this->people = [];
    }

    // ---- A project's roster -------------------------------------------------------------------------------------------------

    /**
     * Returns a project's roster, read once for the request, or null when none is held for it.
     *
     * @return array<string, mixed>|null
     * @throws MembershipsFault when the roster is wrong or can't be read
     */
    public function roster(string $project): ?array
    {
        if (!self::isProject($project)) {
            return null;
        }
        return array_key_exists($project, $this->rosters) ? $this->rosters[$project] : $this->rosterNow($project);
    }

    /**
     * Returns the role a person holds in a project, or null when they don't belong to it: what every decision about them in that project rests on.
     * As the roster is now, not as this request read it before: the engine asks again after a wait, and somebody may have left the project meanwhile.
     *
     * @throws MembershipsFault when the roster is wrong or can't be read
     */
    public function role(string $userId, string $project): ?string
    {
        return self::isProject($project) ? $this->rosterNow($project)['members'][$userId]['role'] ?? null : null;
    }

    /**
     * Returns the id of every project a roster is held for, sorted: for what must go over all of them, which nothing a request does often needs.
     *
     * @return list<string>
     * @throws MembershipsFault when the folder can't be read
     */
    public function projects(): array
    {
        return $this->filesOf('rosters');
    }

    /**
     * Makes the roster of a project that was just created, its creator the owner and its one member; stops the call on a project that has one already.
     *
     * A project is created once. A roster left by a deletion that stopped
     * halfway must never give its people a new project.
     *
     * @throws MembershipsFault when the project has a roster, or it can't be made
     */
    public function create(string $project, string $userId): void
    {
        self::expect(self::isProject($project) && People::isUserId($userId));
        $this->folders();
        $this->held($project, function () use ($project, $userId): void {
            $left = $this->finish($project);
            if (Files::present($this->rosterFile($project))) {
                $this->fault(MembershipsFault::REFUSED, 'a project was created that has a roster already, ' . Files::name($this->rosterFile($project)) . ': nothing was changed.');
            }
            $this->write($project, null, [
                'owner' => $userId,
                'members' => [$userId => ['role' => Roles::OWNER]],
                'invitations' => [],
                'join_policy' => 'closed',
            ], [], $left);
        });
    }

    /**
     * Changes a project's roster, under its lock: the one writer of it.
     *
     * The rules receive the roster as it is then and return three things: the
     * roster to write, or null to write nothing; the notices the change leaves,
     * each person's by their user id and by kind, null in place of one to take
     * it away; and their own answer, which is returned. Whom the change concerns is found by comparing the two
     * rosters: the rules don't say. A member the rules add joins today.
     *
     * A person is kept one notice of a kind about a project, the last one; of a
     * refused proposal, one for each person they had proposed
     * (refusedProposal()).
     *
     * @template T
     * @param Closure(array<string, mixed>): array{0: ?array<string, mixed>, 1: array<array-key, array<string, array<string, mixed>|null>>, 2: T} $rules
     * @return T
     * @throws MembershipsFault when the change was not made: no roster, a wrong one, one the rules would leave unsound, a lock or a file
     */
    public function change(string $project, Closure $rules): mixed
    {
        // Looked at before the lock is opened, so that an id nobody's project has leaves no file.
        if (!self::isProject($project) || !Files::present($this->rosterFile($project))) {
            throw new MembershipsFault(MembershipsFault::MISSING, 'the project has no roster.');
        }
        return $this->held($project, function () use ($project, $rules): mixed {
            $left = $this->finish($project);
            $before = $this->rosterNow($project);
            if ($before === null) {
                throw new MembershipsFault(MembershipsFault::MISSING, 'the project has no roster.');
            }
            [$after, $notices, $answer] = $rules($before);
            if ($after !== null) {
                $this->write($project, $before, $after, $notices, $left);
            }
            return $answer;
        });
    }

    /**
     * Locks the rosters of several projects at once, for a decision about all of them that a change of one would undo; returns what lets them go, which may be called twice.
     *
     * They are locked in the order of their ids. A change of one of them that
     * this request makes meanwhile, change() or forget(), knows that it is
     * held and doesn't wait for it; any other request's waits. Nothing is held
     * when it stops.
     *
     * @param list<string> $projects
     * @param string|null $stopped the project whose roster could not be locked
     * @return Closure(): void
     * @throws MembershipsFault when one has no roster, or its lock can't be taken
     */
    public function hold(array $projects, ?string &$stopped = null): Closure
    {
        $projects = array_values(array_unique($projects));
        sort($projects, SORT_STRING);
        $release = function () use ($projects): void {
            foreach ($projects as $project) {
                if (isset($this->holding[$project])) {
                    $handle = $this->holding[$project];
                    unset($this->holding[$project]);
                    Files::unlock($handle);
                    $this->dropLock($project);
                }
            }
        };
        try {
            foreach ($projects as $project) {
                $stopped = $project;
                if (!self::isProject($project) || !Files::present($this->rosterFile($project))) {
                    throw new MembershipsFault(MembershipsFault::MISSING, 'the project has no roster.');
                }
                try {
                    $this->holding[$project] = Files::lock($this->rosterLock($project));
                } catch (RuntimeException $fault) {
                    throw new MembershipsFault(MembershipsFault::LOCK, $fault->getMessage(), $fault);
                }
            }
        } catch (RuntimeException $fault) {
            $release();
            throw $fault;
        }
        $stopped = null;
        return $release;
    }

    /**
     * Finishes what a change cut short left about a person, and waits for each roster that names them to be free: returns the first project whose roster is in use still, or null.
     *
     * For whoever is about to take them out of every project under a lock
     * that others wait for: what these would make them wait for is waited for
     * here, before that lock is taken. No roster is held once it returns. A
     * roster that is wrong is passed over: it is for whoever reads it to say.
     *
     * @throws RuntimeException when their file is wrong or can't be read
     */
    public function inUse(string $userId): ?string
    {
        $this->person($userId);
        foreach ($this->projects() as $project) {
            try {
                if (in_array($userId, self::idsIn($this->roster($project)), true)) {
                    $this->hold([$project])();
                }
            } catch (MembershipsFault $fault) {
                if ($fault->kind === MembershipsFault::LOCK) {
                    return $project;
                }
            }
        }
        return null;
    }

    /**
     * Returns the ids of the projects a person's own file names at this moment, whatever they are there: read again from the disk, nothing is finished and no lock is waited for.
     *
     * @return list<string>
     * @throws RuntimeException when their file is wrong or can't be read
     */
    public function namedNow(string $userId): array
    {
        return array_map(strval(...), array_keys(array_filter($this->personNow($userId)['projects'], is_array(...))));
    }

    /**
     * Returns the ids of the projects whose roster names a person the owner at this moment, sorted: every roster is read again from the disk, no lock is taken and nothing is finished, so that whoever holds rosters may ask.
     *
     * The rosters decide, and not the person's own file, which a repair by
     * hand may have left without one: a project nobody told them of would keep
     * an owner who is gone. A roster that is wrong names nobody; when the
     * person's own file says that they belong to its project, it stops the call.
     *
     * @return list<string>
     * @throws RuntimeException when a roster of theirs is wrong, or can't be read
     */
    public function ownedNow(string $userId): array
    {
        $theirs = $this->personNow($userId)['projects'];
        $owned = [];
        foreach ($this->projects() as $project) {
            try {
                if (($this->rosterNow($project)['owner'] ?? null) === $userId) {
                    $owned[] = $project;
                }
            } catch (MembershipsFault $fault) {
                if (($theirs[$project]['status'] ?? null) === 'member') {
                    throw $fault;
                }
            }
        }
        // As hold() orders them.
        sort($owned, SORT_STRING);
        return $owned;
    }

    /**
     * Says the name of a project about to be deleted, and who deletes it, for the notices forget() leaves: the name is not the example's to know, and is gone by then.
     */
    public function closing(string $project, string $name, ?string $userId): void
    {
        $this->closing[$project] = ['name' => $name, 'by' => $userId];
    }

    /**
     * Tells whether closing() said who deletes a project, in this request.
     */
    public function isClosing(string $project): bool
    {
        return isset($this->closing[$project]);
    }

    /**
     * Forgets a project that is deleted: its roster, and the project in the file of everybody it names, with their star and their selection of it; each person it concerned, but who deleted it, is left a notice.
     *
     * Somebody who had asked to join is told of the project by its id: they
     * never were shown its name. Somebody only proposed was told of nothing,
     * and still isn't. A project with no roster is forgotten already.
     *
     * @throws MembershipsFault when it could not be forgotten: nothing was changed
     */
    public function forget(string $project): void
    {
        if (!self::isProject($project) || (!Files::present($this->rosterFile($project)) && !Files::present($this->unfinishedFile($project)))) {
            return;
        }
        $this->held($project, function () use ($project): void {
            $left = $this->finish($project);
            $before = $this->rosterNow($project);
            if ($before === null) {
                return;
            }
            $closing = $this->closing[$project] ?? ['name' => $project, 'by' => null];
            $notices = [];
            foreach (self::idsIn($before) as $userId) {
                $standing = self::standing($before, $userId);
                if ($standing !== null && $userId !== $closing['by']) {
                    $notices[$userId]['deleted'] = ['name' => $standing['status'] === 'asked' ? $project : $closing['name'], 'at' => $this->today()];
                }
            }
            $this->write($project, $before, null, $notices, $left);
        });
    }

    /**
     * Returns the key a refused proposal's notice is kept under, in the place of a kind: the kind, with the id of the person proposed.
     */
    public static function refusedProposal(string $proposed): string
    {
        return self::PROPOSAL_REFUSED . ':' . $proposed;
    }

    /**
     * Returns whom a notice's key says was proposed, or null for a notice of any other kind.
     */
    public static function proposedIn(string $key): ?string
    {
        return str_starts_with($key, self::PROPOSAL_REFUSED . ':') ? substr($key, strlen(self::PROPOSAL_REFUSED) + 1) : null;
    }

    // ---- A person's side ----------------------------------------------------------------------------------------------------

    /**
     * Returns a person's side, read once for the request, after what an unfinished change holds about them is finished: `user_id`, `projects`, `notices`, `selected`, `stars` and `preferences`, each there.
     *
     * A change that can't be finished at this moment does not stop the
     * reader: this person's part of it is read from the roster itself, and a
     * project whose roster can't be read is left out of theirs.
     *
     * @return array{user_id: string, projects: array<array-key, array<string, mixed>>, notices: array<array-key, array<string, array<string, mixed>>>, selected: string|null, stars: list<string>, preferences: array<string, mixed>}
     * @throws RuntimeException when their file is wrong or can't be read
     */
    public function person(string $userId): array
    {
        if (isset($this->people[$userId])) {
            return $this->people[$userId];
        }
        $left = $this->finishFor($userId);
        $person = $this->personNow($userId);
        foreach ($left as $project) {
            try {
                $standing = self::standing($this->rosterNow($project), $userId);
            } catch (RuntimeException) {
                $standing = null;
            }
            $person['projects'][$project] = $standing;
        }
        $person['projects'] = array_filter($person['projects'], is_array(...));
        return $this->people[$userId] = $person;
    }

    /**
     * Returns the ids of the projects a person belongs to, as a member of any role: no roster is read.
     *
     * @return list<string>
     * @throws RuntimeException when their file is wrong or can't be read
     */
    public function belongsTo(string $userId): array
    {
        $ids = [];
        foreach ($this->person($userId)['projects'] as $project => $standing) {
            if (($standing['status'] ?? null) === 'member' && self::isProject((string) $project)) {
                $ids[] = (string) $project;
            }
        }
        return $ids;
    }

    /**
     * Changes what is a person's own on their side, under their lock: what they selected, starred or prefer, a notice they dismiss. Never `projects`, which the rosters alone decide.
     *
     * The change receives their side as it is then and returns the one to
     * write, or null to write nothing, with its own answer, which is returned.
     *
     * @template T
     * @param Closure(array<string, mixed>): array{0: ?array<string, mixed>, 1: T} $change
     * @return T
     * @throws RuntimeException when their file is wrong, or could not be written
     */
    public function mine(string $userId, Closure $change): mixed
    {
        self::expect(People::isUserId($userId));
        // A notice a change is about to leave is there before it can be dismissed.
        $this->finishFor($userId);
        return $this->personChanged($userId, static function (array $person) use ($change): array {
            [$after, $answer] = $change($person);
            return [$after === null ? null : array_replace($after, ['projects' => $person['projects']]), $answer];
        });
    }

    /**
     * Forgets a person whose account goes: their own side. Their memberships are taken out of each roster before, by change().
     *
     * @throws RuntimeException when their file could not be removed
     */
    public function forgetPerson(string $userId): void
    {
        $file = $this->personFile($userId);
        if (!Files::present($file)) {
            return;
        }
        $this->locked($this->personLock($userId), static function () use ($file): void {
            Files::remove($file);
        });
        unset($this->people[$userId]);
        @unlink($this->personLock($userId));
    }

    // ---- A change, step by step ---------------------------------------------------------------------------------------------

    /**
     * Makes a change of a roster, its lock held: checked, announced, the project taken from whoever stops belonging, the roster written or removed, then everybody told.
     *
     * Once the roster is written the change has happened: a person's file that
     * can't be written then is left to whoever meets the unfinished file next,
     * and PHP's error log has its line. Before that, what was begun is undone.
     *
     * @param array<string, mixed>|null $before the roster as it is, null for a project created
     * @param array<string, mixed>|null $after the roster to write, null for a project deleted
     * @param array<array-key, array<string, array<string, mixed>|null>> $notices each person's, by kind (change())
     * @param array<array-key, array<string, mixed>> $left whom an earlier change could not reach (finish()): they are announced again with this one, what they are owed apart from its own notices, since it is owed whether or not this one is made
     * @throws MembershipsFault when the change was not made
     */
    private function write(string $project, ?array $before, ?array $after, array $notices, array $left): void
    {
        $file = $this->rosterFile($project);
        if ($after !== null) {
            foreach (is_array($after['members'] ?? null) ? $after['members'] : [] as $userId => $member) {
                if (is_array($member) && !isset($member['since'])) {
                    $since = isset($before['members'][$userId]) ? $before['members'][$userId]['since'] ?? null : $this->today();
                    $after['members'][$userId] += $since === null ? [] : ['since' => $since];
                }
            }
            $wrong = self::unsound($after);
            if ($wrong !== null) {
                $this->fault(MembershipsFault::REFUSED, 'a change of ' . Files::name($file) . ' would leave it wrong: ' . $wrong . '. Nothing was changed.');
            }
            if ($before !== null && $notices === [] && $after === $before) {
                return;
            }
        }
        $version = ($before['version'] ?? 0) + 1;
        $people = $left;
        foreach (array_unique([...self::idsIn($before), ...self::idsIn($after)]) as $userId) {
            if (self::standing($before, $userId) !== self::standing($after, $userId)) {
                $people[$userId] ??= [];
            }
        }
        foreach ($notices as $userId => $owed) {
            $people[$userId] = ['notices' => $owed] + ($people[$userId] ?? []);
        }
        // Encoded before anything is written: a text JSON can't hold leaves every file as it was.
        $text = $after === null ? null : $this->encoded(self::rosterStored(['version' => $version] + $after));
        $announced = $this->encoded(($after === null ? ['gone' => true] : ['version' => $version]) + ['people' => (object) $people]);

        try {
            if ($people !== []) {
                $this->replace($this->unfinishedFile($project), $announced);
                ($this->reached)('announced');
                foreach (array_keys($people) as $userId) {
                    $userId = (string) $userId;
                    if (isset($before['members'][$userId]) && !isset($after['members'][$userId])) {
                        try {
                            $this->personChanged($userId, static function (array $person) use ($project): array {
                                unset($person['projects'][$project]);
                                return [$person, null];
                            });
                        } catch (RuntimeException) {
                            // Its line is in PHP's error log. A file that is wrong keeps nobody in a project: this person is
                            // announced, so person() answers them from the roster until their file can be written.
                        }
                    }
                }
                ($this->reached)('taken');
            }
            unset($this->rosters[$project]);
            if ($text === null) {
                Files::remove($file);
            } else {
                $this->replace($file, $text);
            }
        } catch (RuntimeException $failed) {
            // The roster is as it was: the same finishing puts back what was begun, or leaves it to the next request.
            $this->finishLater($project);
            throw $failed instanceof MembershipsFault ? $failed : new MembershipsFault(MembershipsFault::FILE, $failed->getMessage(), $failed);
        }
        ($this->reached)('written');
        $this->finishLater($project);
    }

    /**
     * Finishes an unfinished change of a project's roster, its lock held: brings each person it concerns in line with the roster as it is now, leaves them the change's notices if the change happened, then removes the unfinished file.
     *
     * Every step can be run again with the same result. One person's file that
     * is wrong, or can't be written, keeps nobody else waiting and no change
     * from being made: the unfinished file then names them alone, and what
     * they are owed is returned.
     *
     * The notices a change leaves are under `notices`, and count only once its
     * version is reached. Those of a change that was made are under `due` from
     * the moment they could not be left: a later change of the same project,
     * made or not, takes nothing from them. Those of a change that was not
     * made are owed to nobody.
     *
     * @return array<array-key, array<string, mixed>> those it could not reach, each with the notices they are due; nobody when it is finished
     * @throws RuntimeException when the roster or the unfinished file can't be read, or the latter can't be changed
     */
    private function finish(string $project): array
    {
        $unfinished = $this->unfinished($project, true);
        if ($unfinished === null) {
            return [];
        }
        $roster = $this->rosterNow($project);
        $happened = ($unfinished['gone'] ?? false) === true
            ? $roster === null
            : $roster !== null && is_int($unfinished['version'] ?? null) && ($roster['version'] ?? 0) >= $unfinished['version'];
        $left = [];
        foreach ($this->concerned($unfinished) ?? $this->everybody($roster) as $userId => $owed) {
            $userId = (string) $userId;
            if (!People::isUserId($userId)) {
                continue;
            }
            $earlier = is_array($owed['due'] ?? null) ? $owed['due'] : [];
            $due = ($happened && is_array($owed['notices'] ?? null) ? $owed['notices'] : []) + $earlier;
            if (is_array($due[self::ROLE_CHANGED] ?? null) && isset($earlier[self::ROLE_CHANGED]['from'])) {
                // Two changes of their role that reach them together are told as one, from the role they last knew.
                $due[self::ROLE_CHANGED]['from'] = $earlier[self::ROLE_CHANGED]['from'];
            }
            try {
                $this->personChanged($userId, function (array $person) use ($userId, $project, $roster, $due): array {
                    // The role their file gives them: a person's entry and their notices are written together, so a file that
                    // holds the role a notice tells of holds that notice too, or they dismissed it since.
                    $known = $person['projects'][$project]['role'] ?? null;
                    $person = self::inLine($person, $project, self::standing($roster, $userId));
                    if ($roster === null) {
                        $person['stars'] = array_values(array_diff($person['stars'], [$project]));
                        $person['selected'] = $person['selected'] === $project ? null : $person['selected'];
                    }
                    foreach ($due as $kind => $fields) {
                        if ($kind !== self::ROLE_CHANGED || $fields === null || $known !== ($fields['to'] ?? null)) {
                            $person = self::noted($person, $project, (string) $kind, is_array($fields) ? $fields : null);
                        }
                    }
                    return [$person, null];
                });
            } catch (RuntimeException) {
                // Its line is in PHP's error log.
                $left[$userId] = $due === [] ? [] : ['due' => $due];
            }
            ($this->reached)('told_one');
        }
        ($this->reached)('told');
        if ($left === []) {
            Files::remove($this->unfinishedFile($project));
        } elseif ($left !== ($unfinished['people'] ?? null)) {
            $this->replace($this->unfinishedFile($project), $this->encoded(['people' => (object) $left] + $unfinished));
        }
        return $left;
    }

    /**
     * Finishes an unfinished change, and goes on when it can't be finished now: the unfinished file stays, for whoever meets it next.
     */
    private function finishLater(string $project): void
    {
        try {
            $finished = $this->finish($project) === [];
        } catch (RuntimeException) {
            $finished = false;
        }
        if (!$finished) {
            Files::say('the change announced by ' . Files::name($this->unfinishedFile($project)) . ' could not be finished: the next request that meets it tries again.');
        }
    }

    /**
     * Finishes each unfinished change that concerns a person, waiting for the roster's lock when its writer is still at work; returns the projects of those that could not be finished for them.
     *
     * @return list<string>
     */
    private function finishFor(string $userId): array
    {
        $left = [];
        foreach ($this->filesOf('unfinished') as $project) {
            $unfinished = $this->unfinished($project, false);
            $concerned = $unfinished === null ? [] : $this->concerned($unfinished);
            if ($concerned !== null && !isset($concerned[$userId])) {
                continue;
            }
            try {
                $reached = !isset($this->held($project, fn (): array => $this->finish($project))[$userId]);
            } catch (RuntimeException) {
                // Its line is in PHP's error log.
                $reached = false;
            }
            if (!$reached) {
                $left[] = $project;
            }
        }
        return $left;
    }

    /**
     * Returns whom an unfinished change concerns, each with the notices it leaves them, or null when it names nobody, which means everybody.
     *
     * @param array<string, mixed> $unfinished
     * @return array<array-key, array<string, mixed>>|null
     */
    private function concerned(array $unfinished): ?array
    {
        $people = $unfinished['people'] ?? null;
        return is_array($people) ? array_map(static fn (mixed $owed): array => is_array($owed) ? $owed : [], $people) : null;
    }

    /**
     * Returns everybody a file is held for and everybody a roster names, each owed no notice: whom a repair made by hand concerns.
     *
     * @param array<string, mixed>|null $roster
     * @return array<array-key, array<string, mixed>>
     */
    private function everybody(?array $roster): array
    {
        $people = array_fill_keys(self::idsIn($roster), []);
        $folder = $this->folder . '/people';
        foreach (Files::present($folder) ? (@scandir($folder) ?: []) : [] as $name) {
            if (!str_ends_with($name, '.json')) {
                continue;
            }
            try {
                $people[$this->personIn($folder . '/' . $name)['user_id'] ?? ''] = [];
            } catch (RuntimeException) {
                // PHP's error log names the file: whoever it is about is stopped by it, and nobody else is.
            }
        }
        unset($people['']);
        return $people;
    }

    // ---- The rules every file follows ---------------------------------------------------------------------------------------

    /**
     * Returns what a person sees of a project, from its roster and from nothing else: a member, with their role and the day they joined; invited, with the role offered; or asked, for their own request to join. Null for everybody else: somebody proposed by a member is told nothing until the proposal is approved.
     *
     * @param array<string, mixed>|null $roster
     * @return array<string, string|null>|null
     */
    private static function standing(?array $roster, string $userId): ?array
    {
        if (isset($roster['members'][$userId])) {
            return ['status' => 'member', 'role' => $roster['members'][$userId]['role'], 'since' => $roster['members'][$userId]['since'] ?? null];
        }
        $waiting = $roster['invitations'][$userId] ?? null;
        if ($waiting === null) {
            return null;
        }
        if ($waiting['direction'] === 'invite') {
            return ['status' => 'invited', 'role' => $waiting['role'], 'at' => $waiting['at'] ?? null];
        }
        return $waiting['by'] === $userId ? ['status' => 'asked', 'at' => $waiting['at'] ?? null] : null;
    }

    /**
     * Returns a person's side once a project says what its roster does of them, with the notices that no longer hold taken away: those about a project they are outside of, when they are no longer; those of a member, when they are none.
     *
     * @param array<string, mixed> $person
     * @param array<string, string|null>|null $standing
     * @return array<string, mixed>
     */
    private static function inLine(array $person, string $project, ?array $standing): array
    {
        if ($standing === null) {
            unset($person['projects'][$project]);
        } else {
            $person['projects'][$project] = $standing;
        }
        $outside = $standing === null;
        $member = ($standing['status'] ?? null) === 'member';
        $person['notices'][$project] = array_filter(
            is_array($person['notices'][$project] ?? null) ? $person['notices'][$project] : [],
            static fn (int|string $kind): bool => in_array($kind, self::OUTSIDE, true) ? $outside : $member,
            ARRAY_FILTER_USE_KEY
        );
        if ($person['notices'][$project] === []) {
            unset($person['notices'][$project]);
        }
        return $person;
    }

    /**
     * Returns a person's side with a notice added about a project, where one of its kind has a place: about a project they are outside of, only while they are, and then in the place of any other; to a member, only while they are one. With null in its place, the notice of that kind is taken away.
     *
     * A change of role they were not told of yet is told once, from the role
     * they last knew to the one they hold; a change back to that role leaves
     * nothing to tell.
     *
     * @param array<string, mixed> $person
     * @param array<string, mixed>|null $fields
     * @return array<string, mixed>
     */
    private static function noted(array $person, string $project, string $kind, ?array $fields): array
    {
        if ($fields === null) {
            return self::unnoted($person, $project, $kind);
        }
        $status = $person['projects'][$project]['status'] ?? null;
        $outside = in_array($kind, self::OUTSIDE, true);
        if ($outside ? $status !== null : $status !== 'member') {
            return $person;
        }
        if ($outside) {
            $person['notices'][$project] = [$kind => $fields];
            return $person;
        }
        if ($kind === self::ROLE_CHANGED) {
            $fields['from'] = $person['notices'][$project][$kind]['from'] ?? $fields['from'] ?? null;
            if ($fields['from'] === ($fields['to'] ?? null)) {
                return self::unnoted($person, $project, $kind);
            }
        }
        $person['notices'][$project][$kind] = $fields;
        return $person;
    }

    /**
     * Returns a person's side without the notice of one kind about a project.
     *
     * @param array<string, mixed> $person
     * @return array<string, mixed>
     */
    private static function unnoted(array $person, string $project, string $kind): array
    {
        unset($person['notices'][$project][$kind]);
        if (($person['notices'][$project] ?? null) === []) {
            unset($person['notices'][$project]);
        }
        return $person;
    }

    /**
     * Returns what makes a roster unsound, in words that name no value of it, or null when it is sound.
     *
     * @param array<array-key, mixed> $roster
     */
    private static function unsound(array $roster): ?string
    {
        $owner = $roster['owner'] ?? null;
        $members = $roster['members'] ?? null;
        $invitations = $roster['invitations'] ?? [];
        if (!is_int($roster['version'] ?? 0)) {
            return 'its version is no whole number';
        }
        if (!is_string($owner) || $owner === '') {
            return 'it names no owner';
        }
        if (!is_array($members)) {
            return 'it has no members';
        }
        if (!is_array($invitations)) {
            return 'its invitations are no object';
        }
        if (($members[$owner]['role'] ?? null) !== Roles::OWNER) {
            return 'its owner is no member with the role ' . Roles::OWNER;
        }
        if (array_filter(self::idsIn($roster), static fn (string $userId): bool => !People::isUserId($userId)) !== []) {
            return 'it names somebody by what is no user id';
        }
        $owners = 0;
        foreach ($members as $member) {
            $role = is_array($member) ? $member['role'] ?? null : null;
            if (!is_string($role) || Roles::rank($role) === 0) {
                return 'a member has no role, or one that is none of the roles';
            }
            if (!is_string($member['since'] ?? '')) {
                return 'the day a member joined is no text';
            }
            $owners += $role === Roles::OWNER ? 1 : 0;
        }
        if ($owners !== 1) {
            return 'more than one member has the role ' . Roles::OWNER;
        }
        if (!in_array($roster['join_policy'] ?? 'closed', self::JOIN_POLICIES, true)) {
            return 'its join_policy is neither ' . implode(' nor ', self::JOIN_POLICIES);
        }
        foreach ($invitations as $userId => $waiting) {
            if (isset($members[$userId])) {
                return 'somebody is a member and waits in its invitations';
            }
            $role = is_array($waiting) ? $waiting['role'] ?? null : null;
            if (!is_string($role) || Roles::rank($role) === 0 || $role === Roles::OWNER) {
                return 'an invitation has no role that can be offered';
            }
            if (!in_array($waiting['direction'] ?? null, ['invite', 'request'], true)) {
                return 'an invitation has no direction, invite or request';
            }
            if (!is_string($waiting['by'] ?? null) || $waiting['by'] === '') {
                return 'an invitation names nobody as its author';
            }
            if (!is_string($waiting['at'] ?? '')) {
                return 'the day of an invitation is no text';
            }
            if ($waiting['direction'] === 'request' && (!is_string($waiting['note'] ?? null) || $waiting['note'] === '')) {
                return 'a request to join has no note';
            }
        }
        return null;
    }

    /**
     * Returns every user id a roster names as a member or as somebody who waits.
     *
     * @param array<string, mixed>|null $roster
     * @return list<string>
     */
    private static function idsIn(?array $roster): array
    {
        // An id of digits alone comes back from an array's key as an integer.
        return array_map(strval(...), array_keys(($roster['members'] ?? []) + ($roster['invitations'] ?? [])));
    }

    // ---- The files ------------------------------------------------------------------------------------------------------------

    /**
     * Returns a project's roster as its file holds it now, and keeps it for the request; null when there is none.
     *
     * An id is one spelling: where the disk doesn't tell capitals apart, the
     * file of another spelling is another project's, as it is where it does.
     *
     * @return array<string, mixed>|null
     * @throws MembershipsFault when the roster is wrong or can't be read
     */
    private function rosterNow(string $project): ?array
    {
        unset($this->rosters[$project]);
        $file = $this->rosterFile($project);
        try {
            $roster = Files::read($file, self::shape('a roster', self::ANY_OBJECT));
        } catch (RuntimeException $fault) {
            throw new MembershipsFault(MembershipsFault::WRONG, $fault->getMessage(), $fault);
        }
        $there = $roster === null ? false : realpath($file);
        if ($there !== false && basename($there) !== $project . '.json' && strcasecmp(basename($there), $project . '.json') === 0) {
            $roster = null;
        }
        $wrong = $roster === null ? null : self::unsound($roster);
        if ($wrong !== null) {
            $this->fault(MembershipsFault::WRONG, Files::name($file) . ' is wrong: ' . $wrong . '.');
        }
        return $this->rosters[$project] = $roster;
    }

    /**
     * Returns what an unfinished file says, or null when there is none; one that is no JSON object, as an empty one made by hand, names nobody.
     *
     * One that can't be read may be held for an instant by whoever writes it:
     * with no lock held it is taken to name nobody, which only has the caller
     * look again under the lock, where nobody writes it and it stops the call.
     *
     * @return array<string, mixed>|null
     * @throws RuntimeException when it can't be read under the lock, or whether it is there can't be told
     */
    private function unfinished(string $project, bool $underLock): ?array
    {
        $file = $this->unfinishedFile($project);
        if (!Files::present($file)) {
            return null;
        }
        $text = @file_get_contents($file);
        if ($text === false) {
            if ($underLock) {
                $this->fault(MembershipsFault::FILE, Files::name($file) . ' can\'t be read.');
            }
            return [];
        }
        $value = json_decode($text, true);
        return is_array($value) ? $value : [];
    }

    /**
     * Returns a person's side as their file holds it now, every part there: nothing of theirs while there is no file.
     *
     * @return array<string, mixed>
     * @throws RuntimeException when the file is wrong or can't be read
     */
    private function personNow(string $userId): array
    {
        $file = $this->personFile($userId);
        $person = $this->personIn($file) ?? ['user_id' => $userId];
        if ($person['user_id'] !== $userId) {
            Files::stop(Files::name($file) . ' is wrong: it is another person\'s.');
        }
        return $person + ['projects' => [], 'notices' => [], 'selected' => null, 'stars' => [], 'preferences' => []];
    }

    /**
     * Returns what a person's file holds, checked, or null when there is none.
     *
     * @return array<string, mixed>|null
     * @throws RuntimeException when the file is wrong or can't be read
     */
    private function personIn(string $file): ?array
    {
        return Files::read($file, self::shape('a person\'s file', self::PERSON));
    }

    /**
     * Changes a person's file under its lock, and writes nothing when nothing changed, so that nobody is given a file for nothing.
     *
     * @template T
     * @param Closure(array<string, mixed>): array{0: ?array<string, mixed>, 1: T} $change
     * @return T
     * @throws RuntimeException when the file is wrong, or could not be written
     */
    private function personChanged(string $userId, Closure $change): mixed
    {
        $this->folders();
        return $this->locked($this->personLock($userId), function () use ($userId, $change): mixed {
            unset($this->people[$userId]);
            $before = $this->personNow($userId);
            [$after, $answer] = $change($before);
            if ($after !== null && $after !== $before) {
                foreach (['projects', 'notices', 'preferences'] as $map) {
                    $after[$map] = (object) $after[$map];
                }
                $this->replace($this->personFile($userId), $this->encoded($after));
            }
            return $answer;
        });
    }

    /**
     * Returns the ids of the projects one of the folders holds a file for, sorted; none while there is no folder.
     *
     * @return list<string>
     */
    private function filesOf(string $folder): array
    {
        $folder = $this->folder . '/' . $folder;
        if (!Files::present($folder)) {
            return [];
        }
        $names = @scandir($folder);
        if ($names === false) {
            $this->fault(MembershipsFault::FILE, Files::name($folder) . ' can\'t be read.');
        }
        $projects = [];
        foreach ($names as $name) {
            if (str_ends_with($name, '.json') && self::isProject(substr($name, 0, -5))) {
                $projects[] = substr($name, 0, -5);
            }
        }
        return $projects;
    }

    /**
     * Runs a piece of work with a project's lock held, then removes the lock of a project no file is left for.
     *
     * Whoever was waiting on a lock removed so finds no roster, and stops. A
     * lock this request holds already (hold()) is neither waited for nor removed.
     *
     * @template T
     * @param Closure(): T $work
     * @return T
     * @throws MembershipsFault when the lock can't be taken, or the work throws it
     */
    private function held(string $project, Closure $work): mixed
    {
        if (isset($this->holding[$project])) {
            return $work();
        }
        try {
            return $this->locked($this->rosterLock($project), $work);
        } finally {
            $this->dropLock($project);
        }
    }

    /**
     * Removes the lock of a project no file is left for.
     */
    private function dropLock(string $project): void
    {
        if (!file_exists($this->rosterFile($project)) && !file_exists($this->unfinishedFile($project))) {
            @unlink($this->rosterLock($project));
        }
    }

    /**
     * Runs a piece of work under a lock, and tells a lock that can't be taken from what the work throws.
     *
     * @template T
     * @param Closure(): T $work
     * @return T
     */
    private function locked(string $lock, Closure $work): mixed
    {
        $taken = false;
        try {
            return Files::locked($lock, static function () use ($work, &$taken): mixed {
                $taken = true;
                return $work();
            });
        } catch (RuntimeException $fault) {
            throw $taken ? $fault : new MembershipsFault(MembershipsFault::LOCK, $fault->getMessage(), $fault);
        }
    }

    /**
     * Replaces a file's whole text.
     *
     * @throws MembershipsFault when it can't be written
     */
    private function replace(string $file, string $text): void
    {
        try {
            Files::replace($file, $text);
        } catch (RuntimeException $fault) {
            throw new MembershipsFault(MembershipsFault::FILE, $fault->getMessage(), $fault);
        }
    }

    /**
     * Returns a value as its file holds it, in JSON.
     *
     * @param array<string, mixed> $value
     * @throws MembershipsFault when a text of it is no UTF-8
     */
    private function encoded(array $value): string
    {
        try {
            return json_encode($value, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
        } catch (Throwable $failed) {
            throw new MembershipsFault(MembershipsFault::ENCODING, 'the change holds a text that can\'t be written as JSON.', $failed);
        }
    }

    /**
     * Returns a roster as its file holds it: its members and its invitations are objects, an empty one too, whatever the ids are.
     *
     * @param array<string, mixed> $roster
     * @return array<string, mixed>
     */
    private static function rosterStored(array $roster): array
    {
        return array_replace($roster, ['members' => (object) $roster['members'], 'invitations' => (object) ($roster['invitations'] ?? [])]);
    }

    /**
     * Creates the folders that are missing, each for its owner alone.
     *
     * @throws RuntimeException when one can't be created
     */
    private function folders(): void
    {
        foreach ([dirname($this->folder, 2), dirname($this->folder), $this->folder, $this->folder . '/rosters', $this->folder . '/people', $this->folder . '/unfinished'] as $folder) {
            Files::folder($folder);
        }
    }

    private function rosterFile(string $project): string
    {
        return $this->folder . '/rosters/' . $project . '.json';
    }

    private function rosterLock(string $project): string
    {
        return $this->folder . '/rosters/' . $project . '.lock';
    }

    private function unfinishedFile(string $project): string
    {
        return $this->folder . '/unfinished/' . $project . '.json';
    }

    private function personFile(string $userId): string
    {
        return $this->folder . '/people/' . hash('sha256', $userId) . '.json';
    }

    private function personLock(string $userId): string
    {
        return $this->folder . '/people/' . hash('sha256', $userId) . '.lock';
    }

    /**
     * Returns today's day, as every file here writes one.
     */
    public function today(): string
    {
        return date('Y-m-d', ($this->clock)());
    }

    /**
     * Tells whether a text is a project's id, as the contract shapes one: what is none never becomes a path.
     */
    private static function isProject(string $project): bool
    {
        return preg_match('/' . People::PROJECT_ID . '/', $project) === 1;
    }

    /**
     * @param array<string, mixed> $schema
     */
    private static function shape(string $name, array $schema): Schema
    {
        static $built = [];
        return $built[$name] ??= new Schema($schema, $name);
    }

    /**
     * Writes one line in PHP's error log, then stops the call with the fault it is.
     *
     * @throws MembershipsFault always
     */
    private function fault(string $kind, string $what): never
    {
        Files::say($what);
        throw new MembershipsFault($kind, $what);
    }

    /**
     * Stops on an id that has no right shape, which is a fault of the caller's own code.
     */
    private static function expect(bool $holds): void
    {
        if (!$holds) {
            Files::stop('the memberships were asked about an id that is no project\'s, or no person\'s.');
        }
    }
}
