<?php
/**
 * The example's second part: which commands a person may run, their
 * projects, who belongs to each, the one they selected, the ones they starred,
 * and what they chose of the panel.
 */

declare(strict_types=1);

namespace QuickSite\UserExamples;

use Closure;
use QuickSite\UserAccess;
use QuickSite\UserMemberships;
use QuickSite\UserPreferences;
use QuickSite\UserStars;
use RuntimeException;

/**
 * Answers which commands a person may run from the role they hold in a project and the categories that role grants, and which projects they belong to; answers the member commands (MembershipAnswers); keeps the project they selected, their stars and their preferences.
 *
 * What each role grants is read from the roles' files (Roles), once per
 * request. Who belongs to a project, with which role, is read from that
 * project's roster, and a person's projects from their own file (Memberships),
 * which keeps what is theirs alone beside them: the project they selected, the
 * projects they starred, and their preferences, short text under a short name.
 * None of these grants anything, and none is read by allowed().
 * A command that concerns no project is asked of no role: the files say what
 * everyone signed in may run.
 *
 * It is built with the memberships; two functions that tell whether a user id is
 * an account's, one from what the request read already and one read again; one
 * that keeps an account there while a project is made its own; one that says the
 * accounts' display names; one that says a project's name and one that deletes
 * projects, which are the engine's to do; and one that writes in the
 * installation's journal. Building it reads no file.
 */
final class RolesAndMemberships implements UserAccess, UserStars, UserPreferences, UserMemberships
{
    /** The category of the commands that say who waits in a project and answer them, in the roles' files: a role that grants it is told how many wait. */
    private const WHO_WAITS = 'project.members';

    /** The command that deletes a project, with its category in the roles' files: what is asked of this part when nobody else is there to say whether a person may. */
    private const DELETES = ['deleteProject' => 'project.delete'];

    private readonly Memberships $memberships;

    private readonly Closure $isAccount;

    private readonly Closure $isAccountNow;

    private readonly Closure $names;

    private readonly Closure $projectName;

    private readonly Closure $trail;

    private readonly Closure $whileAccount;

    private readonly Closure $deleteProjects;

    private readonly Closure $mayDelete;

    private readonly string $shippedRoles;

    private readonly string $deployerRoles;

    /** The roles and what each grants, read once per request. */
    private ?Roles $roles = null;

    /**
     * @param Memberships|null $memberships who belongs to each project: the example's data folder's by default
     * @param (Closure(string): bool)|null $isAccount tells whether a user id is an account's: the example's own accounts by default
     * @param (Closure(string): bool)|null $isAccountNow tells the same, the accounts read again: the example's own by default
     * @param (Closure(list<string>): array<array-key, string>)|null $names the display names of the accounts among user ids, by id: the example's own by default
     * @param (Closure(string): string)|null $projectName a project's name, by its id: the id itself by default
     * @param (Closure(string, array<string, mixed>, ?string): void)|null $trail writes an event in the installation's journal, from its name, its detail and whose it is: nothing by default
     * @param string|null $secure the secure folder: the installation's by default
     * @param string|null $shippedRoles the shipped roles file: the example's own by default
     * @param string|null $deployerRoles the deployer's roles file: <secure>/user/settings/roles.php by default
     * @param (Closure(string, Closure): bool)|null $whileAccount runs a piece of work while an account can't be deleted, and tells whether there was one: by default it only looks first
     * @param (Closure(list<string>, string, Closure): array{outcome: string, project: string|null, deleted: array<string, list<string>>, aside?: list<string>})|null $deleteProjects deletes projects for a person, calling the piece of work given, with whether every one is gone, once the last is told and before any file goes: `outcome` is deleted, busy or failed, `project` the one that stopped it, `deleted` those that went, each with the files the disk kept, `aside` those that could not be put back under their names. By default it deletes none
     * @param (Closure(string, string): bool)|null $mayDelete tells whether a person may delete a project, from their user id and its id: what the installation answers for the command, which may be more than this part's own answer, the default
     */
    public function __construct(
        ?Memberships $memberships = null,
        ?Closure $isAccount = null,
        ?Closure $isAccountNow = null,
        ?Closure $names = null,
        ?Closure $projectName = null,
        ?Closure $trail = null,
        ?string $secure = null,
        ?string $shippedRoles = null,
        ?string $deployerRoles = null,
        ?Closure $whileAccount = null,
        ?Closure $deleteProjects = null,
        ?Closure $mayDelete = null,
    ) {
        $secure = rtrim(str_replace('\\', '/', $secure ?? dirname(__DIR__, 2)), '/');
        Files::within($secure);
        $this->memberships = $memberships ?? Memberships::at($secure . '/data/user-examples');
        $accounts = static fn (): Accounts => Accounts::at($secure . '/data/user-examples');
        $this->isAccount = $isAccount ?? static fn (string $userId): bool => $accounts()->find($userId) !== null;
        $this->isAccountNow = $isAccountNow ?? static fn (string $userId): bool => in_array($userId, array_column($accounts()->fresh(), 'user_id'), true);
        $this->names = $names ?? static fn (array $userIds): array => array_intersect_key(array_column($accounts()->all(), 'display_name', 'user_id'), array_flip($userIds));
        $this->projectName = $projectName ?? static fn (string $project): string => $project;
        $this->trail = $trail ?? static function (string $event, array $detail, ?string $userId): void {
        };
        $this->whileAccount = $whileAccount ?? function (string $userId, Closure $work): bool {
            if (!($this->isAccountNow)($userId)) {
                return false;
            }
            $work();
            return true;
        };
        $this->deleteProjects = $deleteProjects ?? static fn (array $projects, string $userId, Closure $then): array => ['outcome' => 'busy', 'project' => $projects[0] ?? null, 'deleted' => []];
        $this->mayDelete = $mayDelete ?? fn (string $userId, string $project): bool => $this->allowed($userId, $project, self::DELETES) !== [];
        $this->shippedRoles = $shippedRoles ?? dirname(__DIR__) . '/' . Roles::SHIPPED;
        $this->deployerRoles = $deployerRoles ?? $secure . '/user/' . Roles::DEPLOYER;
    }

    /**
     * Returns which of the commands named a person may run: in a project, those of the categories their role there grants; with none, those of the categories everyone signed in is given, for an id an account holds.
     *
     * Asked about one command that concerns no project, alone, whose category
     * is given to nobody, it writes one line in PHP's error log, for whoever
     * runs the server: nobody can run that command. Asked about several, as a
     * page that lists them does, it writes nothing. The line holds nothing of
     * the caller. In a project no category is given to nobody: its owner has
     * them all.
     *
     * In a project whose roster is wrong nobody may run anything, its owner
     * included, as in a project that isn't there: what it says of anybody can't
     * be trusted, and a fault here would stop every page that also asks about
     * another project, and tell a stranger that this one exists. PHP's error
     * log names the file.
     *
     * @param array<string, string> $commands each command's name, with its category's name
     * @return list<string>
     * @throws RuntimeException when a roles file is wrong or can't be read, or the accounts can't be read
     */
    public function allowed(string $userId, ?string $project, array $commands): array
    {
        $roles = $this->roles();
        $allowed = [];
        if ($project === null) {
            $isAccount = ($this->isAccount)($userId);
            foreach ($commands as $command => $category) {
                if ($isAccount && $roles->signedIn($category)) {
                    $allowed[] = (string) $command;
                }
            }
            if (count($commands) === 1 && !$roles->signedIn(reset($commands))) {
                Files::say('the category ' . reset($commands) . ' is given to nobody by the roles\' files (the key ' . Roles::SIGNED_IN . '): nobody can run ' . key($commands) . '.');
            }
            return $allowed;
        }
        try {
            $role = $this->counted($userId, $project, $this->memberships->role($userId, $project));
        } catch (MembershipsFault) {
            $role = null;
        }
        if ($role !== null) {
            foreach ($commands as $command => $category) {
                if ($roles->grants($role, $category)) {
                    $allowed[] = (string) $command;
                }
            }
        }
        return $allowed;
    }

    /**
     * Returns which of the commands named an agent of a role may run for its person: in a project, those of the categories the role grants that an agent may be given at all; with none, those of the categories an agent may be given, whatever its role, which says nothing outside a project.
     *
     * What the person may do is not looked at: the engine asks it beside this
     * one, and keeps the lower.
     *
     * @param array<string, string> $commands each command's name, with its category's name
     * @return list<string>
     * @throws RuntimeException when a roles file is wrong or can't be read
     */
    public function agentAllowed(string $role, bool $inProject, array $commands): array
    {
        $roles = $this->roles();
        return array_map(strval(...), array_keys(array_filter(
            $commands,
            static fn (string $category): bool => $roles->agents($category) && (!$inProject || $roles->grants($role, $category))
        )));
    }

    /**
     * Answers a member command: who belongs to a project, what changes it, and what a person does about their own memberships (MembershipAnswers). Joining a project by an invitation, declining one and leaving are written in the installation's journal.
     *
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     * @throws RuntimeException when the project's roster is wrong, or a file can't be read
     */
    public function membership(string $name, array $fields, string $userId, ?string $project): array
    {
        return (new MembershipAnswers(
            $this->memberships,
            $this->counted(...),
            $this->isAccountNow,
            $this->names,
            fn (string $role): bool => $this->roles()->grants($role, self::WHO_WAITS),
            $this->whileAccount,
            fn (string $action, string $project, string $userId) => ($this->trail)('membership.changed', ['action' => $action, 'project' => $project], $userId),
        ))->answer($name, $fields, $userId, $project);
    }

    /**
     * Returns the role a person's request counts with in a project, from the one they hold there, or null when it counts with none.
     *
     * It is the role they hold: every answer about what somebody may do in a
     * project, and which projects are theirs, goes through here and is the
     * person's own. What an agent that calls for them may do is asked beside it
     * (QuickSite\UserAgentAccess), and never counted here.
     */
    private function counted(string $userId, string $project, ?string $role): ?string
    {
        return $role;
    }

    /**
     * Reads the roles' files, once per request: a wrong one stops the call here, whatever is asked next.
     *
     * @throws RuntimeException when a file is wrong or can't be read
     */
    public function roles(): Roles
    {
        return $this->roles ??= Roles::read($this->shippedRoles, $this->deployerRoles);
    }

    /**
     * Writes one line in PHP's error log when the deployer's roles file names what is no category of the engine's: it grants nothing, and no request stops for it. An update can rename a category, and a role that file lists then loses it with no other sign; a misspelled name is lost as silently.
     *
     * One line for the whole file, of the first ten names, each cut to sixty characters. None can start a line of its own: a file with a name of another shape than a category's stops every request (Roles).
     *
     * @param list<string> $categories every category the engine has
     */
    public function tellUnknown(array $categories): void
    {
        $unknown = $this->roles()->unknown($categories);
        if ($unknown !== []) {
            $each = array_map(static fn (string $name, array $keys): string => (strlen($name) > 60 ? substr($name, 0, 60) . '...' : $name) . ' (' . implode(', ', $keys) . ')'
                . (isset(Roles::RENAMED[$name]) ? ', now ' . Roles::RENAMED[$name] : ''), array_keys($unknown), $unknown);
            $more = count($each) - 10;
            Files::say('the roles file ' . Files::name($this->deployerRoles) . ' names what is no category of commands, and grants nothing by it: ' . implode('; ', array_slice($each, 0, 10)) . ($more > 0 ? "; and $more more" : '') . '. The file ' . Files::name(dirname($this->shippedRoles, 3) . '/management/config/categories.php') . ' lists the categories.');
        }
    }

    /**
     * Makes the roster of a project just created, its creator the owner and the one member; stops the call on a project that has one already, and on one whose creator's account went meanwhile.
     *
     * The account can't be deleted while it is made: one that is gone would
     * leave a project nobody owns.
     *
     * @throws RuntimeException when it has one, when it can't be made, or when its creator is nobody any more
     */
    public function projectCreated(string $project, string $userId): void
    {
        if (!($this->whileAccount)($userId, fn () => $this->memberships->create($project, $userId))) {
            Files::stop('a project was created by a person whose account was deleted meanwhile: nobody would own it, so it is not kept.');
        }
    }

    /**
     * Forgets a project that is gone: its roster, and the project in the file of everybody it concerned, each left a notice but who deleted it.
     *
     * The notices say its name, which membership('deleteProject') handed over
     * when somebody deletes it. When nobody recognized does, it is asked for
     * here: the engine still holds the project's folder then.
     *
     * @throws RuntimeException when it could not be forgotten: nothing was changed
     */
    public function projectDeleted(string $project): void
    {
        if (!$this->memberships->isClosing($project)) {
            $this->memberships->closing($project, ($this->projectName)($project), null);
        }
        $this->memberships->forget($project);
    }

    /**
     * Returns the projects a person belongs to, whatever their role, and the one they selected while it is among them: from their own file, no roster read.
     *
     * @throws RuntimeException when their file is wrong or can't be read
     */
    public function projects(string $userId): array
    {
        $person = $this->memberships->person($userId);
        $ids = array_values(array_filter(
            $this->memberships->belongsTo($userId),
            fn (string $project): bool => $this->counted($userId, $project, $person['projects'][$project]['role'] ?? null) !== null
        ));
        return ['projects' => $ids, 'selected' => in_array($person['selected'], $ids, true) ? $person['selected'] : null];
    }

    /**
     * Keeps the project a person selects, which the engine has found among theirs.
     *
     * @throws RuntimeException when it can't be written
     */
    public function selectProject(string $userId, string $project): void
    {
        $this->memberships->mine($userId, static fn (array $person): array => [array_replace($person, ['selected' => $project]), null]);
    }

    /**
     * Returns the projects a person starred, from their own file: a project they left or that is gone may be among them, which the engine drops.
     *
     * @throws RuntimeException when their file is wrong or can't be read
     */
    public function stars(string $userId): array
    {
        return $this->memberships->person($userId)['stars'];
    }

    /**
     * Stars one of a person's projects, last among their stars, or takes the star back; a star given twice is kept once.
     *
     * Every write keeps the stars of the projects they belong to alone: a star on a project they left goes then, so that it
     * does not come back with them if they are let in again.
     *
     * @throws RuntimeException when their file is wrong, or could not be written
     */
    public function starProject(string $userId, string $project, bool $starred): void
    {
        $this->memberships->mine($userId, static function (array $person) use ($project, $starred): array {
            $theirs = [];
            foreach ($person['projects'] as $id => $standing) {
                if (($standing['status'] ?? null) === 'member') {
                    $theirs[] = (string) $id;
                }
            }
            $stars = array_values(array_filter($person['stars'], static fn (string $id): bool => $id !== $project && in_array($id, $theirs, true)));
            if ($starred) {
                $stars[] = $project;
            }
            return [array_replace($person, ['stars' => $stars]), null];
        });
    }

    /**
     * Returns what a person chose, from their own file; a value kept under a name that is no preference's shape, a file edited by hand, is left out.
     *
     * @throws RuntimeException when their file is wrong or can't be read
     */
    public function preferences(string $userId): array
    {
        $chosen = [];
        foreach ($this->memberships->person($userId)['preferences'] as $name => $value) {
            $name = (string) $name;
            if (preg_match('/' . UserPreferences::NAME['pattern'] . '/', $name) === 1 && is_string($value)
                && preg_match('//u', $value) === 1 && mb_strlen($value, 'UTF-8') <= UserPreferences::VALUE['maxLength']) {
                $chosen[] = ['name' => $name, 'value' => $value];
            }
        }
        return $chosen;
    }

    /**
     * Keeps one value under a name for a person, in place of the one before.
     *
     * @throws RuntimeException when their file is wrong, or could not be written
     */
    public function setPreference(string $userId, string $name, string $value): void
    {
        $this->memberships->mine($userId, static fn (array $person): array => [
            array_replace($person, ['preferences' => [$name => $value] + $person['preferences']]),
            null,
        ]);
    }

    /**
     * Returns a project's owner, or null while nobody is known to be: a project with no roster, or whose roster is wrong, which PHP's error log names.
     */
    public function ownerOf(string $project): ?string
    {
        try {
            return $this->memberships->roster($project)['owner'] ?? null;
        } catch (MembershipsFault) {
            return null;
        }
    }

    /**
     * Returns the ids of the projects a person owns, sorted, from their own file, no roster read: whose bytes are charged to them.
     *
     * @return list<string>
     * @throws RuntimeException when their file is wrong or can't be read
     */
    public function ownedIds(string $userId): array
    {
        $person = $this->memberships->person($userId);
        $owned = array_values(array_filter(
            $this->memberships->belongsTo($userId),
            static fn (string $project): bool => ($person['projects'][$project]['role'] ?? null) === Roles::OWNER
        ));
        sort($owned, SORT_STRING);
        return $owned;
    }

    /**
     * Returns the projects a person owns, each with its id and its name, how many members it has, how many people wait in it, and why it can't go with their account, or null when it can: what they are shown before their account is deleted.
     *
     * A project has one owner, and only its owner may transfer or delete it:
     * a project whose owner's account is gone could never be owned or deleted
     * again. So each goes before the account, or with it.
     *
     * One goes with it only while nobody else is in it (`members`), and while
     * this person may delete it at all, as the installation answers for the
     * command (`not_allowed`): the box they tick gives no right. Somebody who
     * waits, invited or asking to join, is not in it.
     *
     * Every roster is read, whatever the person's own file says, and read as
     * it stands: a change of one still being made is not waited for, so that
     * whoever holds the accounts' lock may ask.
     *
     * @return list<array{project: string, name: string, member_count: int, waiting_count: int, blocked: string|null}>
     * @throws RuntimeException when their file or one of these rosters is wrong or can't be read
     */
    public function owned(string $userId): array
    {
        // As they are now, whatever the request read before.
        $this->memberships->reset();
        $theirs = $this->memberships->namedNow($userId);
        $owners = $this->memberships->ownedNow($userId);
        $owned = [];
        // In the order of their own list, then what it lacks.
        foreach ([...array_intersect($theirs, $owners), ...array_diff($owners, $theirs)] as $project) {
            $roster = $this->memberships->roster($project);
            $owned[] = [
                'project' => $project,
                'name' => ($this->projectName)($project),
                'member_count' => count($roster['members']),
                'waiting_count' => count($roster['invitations'] ?? []),
                'blocked' => count($roster['members']) > 1 ? 'members' : (($this->mayDelete)($userId, $project) ? null : 'not_allowed'),
            ];
        }
        return $owned;
    }

    /**
     * Makes ready what the end of a person's account asks of the rosters, before the accounts' lock is taken: what a change cut short left about them is finished, and each roster that names them is waited for. Returns the first project whose roster is in use still, or null.
     *
     * @throws RuntimeException when their file is wrong or can't be read
     */
    public function inUse(string $userId): ?string
    {
        $this->memberships->reset();
        return $this->memberships->inUse($userId);
    }

    /**
     * Deletes every project a person owns, for the deletion of their account: only while these are the ones they were shown, with nobody else in any.
     *
     * The caller holds the accounts' lock, so that they are given no other
     * project meanwhile. The rosters of these are locked, all at once, before
     * that is looked at, and until each project is gone: nobody comes into one
     * between the look and the end. `$then` is what follows, the end of the
     * account when it receives true, when every project is gone; it is called
     * once no roster is held any more, and before the projects' files go, which
     * may take a while.
     *
     * `outcome` says what came of it. `deleted`: they are gone, and `$then`
     * was called. `changed`: they are not the ones shown, and nothing was
     * deleted. `busy`: a file or a roster is in use, `project` naming it, and
     * nothing was deleted. `failed`: it stopped, `deleted` holding those that
     * went before, none as a rule. `aside` holds those that could not be put
     * back under their names when it stopped: whole, and out of reach.
     *
     * @param list<string> $shown the projects' ids, as the person was shown them
     * @param Closure(bool): void $then
     * @return array{outcome: string, project: string|null, deleted: list<array{project: string, name: string, survived?: list<string>}>, aside: list<array{project: string, name: string}>}
     * @throws RuntimeException when their own file is wrong or can't be read
     */
    public function deleteOwned(string $userId, array $shown, Closure $then): array
    {
        $stopped = static fn (string $outcome, ?string $project = null): array => ['outcome' => $outcome, 'project' => $project, 'deleted' => [], 'aside' => []];
        sort($shown, SORT_STRING);
        $at = null;
        $release = static function (): void {
        };
        try {
            $owned = $this->owned($userId);
            // Whatever of theirs the end of the account has to read is read first, their place in other people's projects too: what is
            // wrong stops it here, before anything is deleted.
            foreach ($this->memberships->namedNow($userId) as $project) {
                $this->memberships->roster($project);
            }
            $names = array_column($owned, 'name', 'project');
            $ids = array_map(strval(...), array_keys($names));
            sort($ids, SORT_STRING);
            if ($ids !== $shown || array_filter(array_column($owned, 'blocked')) !== []) {
                // No roster is locked for a list that is already another one.
                return $stopped('changed');
            }
            $release = $this->memberships->hold($shown, $at);
            // From here on none of them changes. A project they own besides is one they were not shown.
            if ($this->memberships->ownedNow($userId) !== $shown) {
                return $stopped('changed');
            }
            foreach ($shown as $project) {
                if (count($this->memberships->roster($project)['members']) > 1 || !($this->mayDelete)($userId, $project)) {
                    return $stopped('changed');
                }
            }
            $went = ($this->deleteProjects)($shown, $userId, static function (bool $all) use ($release, $then): void {
                $release();
                $then($all);
            });
        } catch (MembershipsFault $fault) {
            return match ($fault->kind) {
                MembershipsFault::MISSING => $stopped('changed'),
                MembershipsFault::LOCK => $stopped('busy', $at),
                default => $stopped('failed'),
            };
        } finally {
            $release();
        }
        $deleted = [];
        foreach ($went['deleted'] as $project => $survived) {
            $deleted[] = ['project' => $project, 'name' => $names[$project] ?? $project] + ($survived === [] ? [] : ['survived' => $survived]);
        }
        $aside = array_map(static fn (string $project): array => ['project' => $project, 'name' => $names[$project] ?? $project], $went['aside'] ?? []);
        return ['outcome' => $went['outcome'], 'project' => $went['project'], 'deleted' => $deleted, 'aside' => $aside];
    }

    /**
     * Takes a person out of every project's roster: their membership, an invitation addressed to them, their own request to join, a proposal about them; then forgets their own file. Returns how many of each went, and why the first roster that could not be changed was not, or null.
     *
     * Every roster is read: a proposal about a person is in no file of theirs.
     * What names them inside an entry about someone else, as the one who
     * invited or proposed, is left: removing it would destroy a third
     * person's pending invitation. Everything is read again, whatever the
     * request read before. It runs on both sides of an account's end.
     *
     * Before it, a roster of theirs that can't be changed stops the pass
     * there: an account half taken out is worse than a deletion refused and
     * tried again. One that is wrong and is not theirs doesn't.
     *
     * Once the account is gone, what a change left unfinished about them is
     * finished first, then each roster is looked at under its lock: a
     * change that found the account just before it went is waited for, and
     * what it wrote goes too; a later one finds no account. Nothing stops
     * that pass. PHP's error log names a project whose roster could not be
     * changed, and one that names the person its owner still, which only an
     * account taken out of the accounts' file by hand leaves: a roster has one
     * owner, and who else it should be is not this function's to say.
     *
     * @param bool $gone whether their account is gone already
     * @return array{failure: string|null, memberships: int, invitations: int}
     * @throws RuntimeException when their own file is wrong, or can't be removed
     */
    public function forget(string $userId, bool $gone = false): array
    {
        $failure = null;
        $memberships = 0;
        $invitations = 0;
        $this->memberships->reset();
        if ($gone) {
            // A project somebody else is deleting has no roster to look at any more, and its change is about to tell them: it is waited for.
            $this->memberships->person($userId);
        }
        $theirs = $this->memberships->namedNow($userId);
        foreach ($this->memberships->projects() as $project) {
            try {
                if (!$gone) {
                    $roster = $this->memberships->roster($project);
                    if (!isset($roster['members'][$userId]) && !isset($roster['invitations'][$userId])) {
                        continue;
                    }
                }
                $went = $this->memberships->change($project, static function (array $roster) use ($userId, $gone): array {
                    if ($gone && $roster['owner'] === $userId) {
                        return [null, [], null];
                    }
                    $went = [isset($roster['members'][$userId]) ? 1 : 0, isset($roster['invitations'][$userId]) ? 1 : 0];
                    unset($roster['members'][$userId], $roster['invitations'][$userId]);
                    return [$went === [0, 0] ? null : $roster, [], $went];
                });
            } catch (MembershipsFault $fault) {
                if ($fault->kind === MembershipsFault::MISSING || ($fault->kind === MembershipsFault::WRONG && !in_array($project, $theirs, true))) {
                    continue;
                }
                $failure ??= $fault->kind;
                if ($gone) {
                    Files::say('the project ' . $project . ' may still name a person whose account was just deleted: its roster could not be changed (' . $fault->kind . ').');
                    continue;
                }
                Files::say('a person could not be taken out of the project ' . $project . ' (' . $fault->kind . '): their account is not deleted.');
                return ['failure' => $failure, 'memberships' => $memberships, 'invitations' => $invitations];
            }
            if ($went === null) {
                Files::say('the project ' . $project . ' names as its owner a person whose account is gone. Name another of its members the owner, by hand, in its roster.');
                continue;
            }
            $memberships += $went[0];
            $invitations += $went[1];
        }
        $this->memberships->forgetPerson($userId);
        return ['failure' => $failure, 'memberships' => $memberships, 'invitations' => $invitations];
    }
}
