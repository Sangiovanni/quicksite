<?php
/**
 * The example implementation of the user interface: its parts, put together.
 */

declare(strict_types=1);

namespace QuickSite\UserExamples;

use Closure;
use QuickSite\UserAccess;
use QuickSite\UserAccounts;
use QuickSite\UserAgentAccess;
use QuickSite\UserCapabilities;
use QuickSite\UserMemberships;
use QuickSite\UserPreferences;
use QuickSite\UserRecognition;
use QuickSite\UserRequest;
use QuickSite\UserStars;
use QuickSite\UserStorage;

/**
 * The implementation an installation runs as shipped: it keeps the three required interfaces, the account door's, the agents', the memberships, the stars, the preferences and the storage by handing each question to the part that answers it, and decides nothing itself.
 *
 * Three parts, each a class a deployer's entry can build alone:
 * AccountsAndSessions (what is offered, who calls, the display names, the
 * operations at the account door, the agents a person connected),
 * RolesAndMemberships (which commands a person may run, or an agent of a role,
 * their projects, who belongs to each, the one they selected, their stars and
 * their preferences) and Storage (whether a write may add bytes, and a
 * person's figure).
 *
 * Where a part needs another, or the installation, it is given a function
 * for it here and nothing else crosses: both write their events in the
 * installation's journal; accounts and sessions asks roles and memberships what
 * a person owns and whether a roster that names them is in use, and has it
 * delete those projects with their account and take the person out of every
 * other; it asks it too which projects are a person's, to choose an agent's
 * among them, and which roles let an agent change nothing, the engine saying
 * what counts as a change; roles and memberships asks accounts and
 * sessions whether a user id is an account's, to keep one there while a project
 * is made its own, and what the accounts' names are, and has the engine say a
 * project's name, whether a person may delete it here, and delete projects; accounts and sessions tells the engine of
 * a person whose account is gone, and what it kept of theirs goes, and of an agent
 * given a new code under its id, and the pages it had opened are closed; storage asks accounts and sessions
 * for the figure its settings give, roles and memberships who owns a project and
 * which ones a person owns, and the engine what each takes on the disk.
 */
final class Implementation implements UserCapabilities, UserRecognition, UserAccess, UserAccounts, UserStars, UserPreferences, UserMemberships, UserStorage, UserAgentAccess
{
    private readonly AccountsAndSessions $accounts;

    private readonly RolesAndMemberships $roles;

    private readonly Storage $storage;

    public function __construct()
    {
        $trail = static function (string $event, array $detail, ?string $userId): void {
            require_once dirname(__DIR__, 2) . '/src/functions/securityLog.php';
            \qs_security_log($event, $detail, $userId);
        };
        $this->roles = new RolesAndMemberships(
            isAccount: fn (string $userId): bool => $this->accounts->holds($userId),
            isAccountNow: fn (string $userId): bool => $this->accounts->holds($userId, true),
            names: fn (array $userIds): array => array_column($this->accounts->describe($userIds), 'display_name', 'user_id'),
            projectName: static function (string $project): string {
                require_once dirname(__DIR__, 2) . '/src/functions/projectIdentity.php';
                // One being deleted has its folder set aside, its name in it still.
                return \qs_project_name($project) ?? \qs_project_name_in(\qs_project_removing_path($project)) ?? $project;
            },
            trail: $trail,
            whileAccount: fn (string $userId, Closure $work): bool => $this->accounts->whileThere($userId, $work),
            deleteProjects: static function (array $projects, string $userId, Closure $then): array {
                require_once dirname(__DIR__, 2) . '/src/functions/projectDeletion.php';
                $done = \qs_projects_delete($projects, $userId, $then);
                // One no folder has any more is gone as the others are: it is in the list they were shown.
                return ['outcome' => $done['outcome'], 'project' => $done['project'], 'aside' => $done['aside'], 'deleted' => array_map(static fn (array $project): array => $project['survived'], $done['deleted'])
                    + ($done['outcome'] === 'deleted' ? array_fill_keys($done['unknown'], []) : [])];
            },
            mayDelete: static function (string $userId, string $project): bool {
                require_once dirname(__DIR__, 2) . '/src/functions/userInterface.php';
                require_once dirname(__DIR__, 2) . '/src/functions/AuthManagement.php';
                require_once dirname(__DIR__, 2) . '/src/functions/projectIdentity.php';
                if (!\is_valid_project_name($project)) {
                    // A roster put there by hand under what the engine takes for no project's id: it would delete none by it.
                    return false;
                }
                // Asked of the implementation this installation runs, as for the command: an entry of a deployer's that hands
                // everything on to this one may say no where the role says yes. What can't be answered is a no.
                try {
                    $question = ['name' => 'deleteProject', 'category' => \getCommandCategory('deleteProject'), 'scope' => 'project', 'grant' => true];
                    return (\QuickSite\Caller::current()?->people ?? \qs_people())->allowed($userId, $project, [$question]) !== [];
                } catch (\Throwable $fault) {
                    error_log('QuickSite: ' . \qs_user_fault_line($fault));
                    return false;
                }
            },
        );
        $this->accounts = new AccountsAndSessions(
            trail: $trail,
            owned: $this->roles->owned(...),
            forget: $this->roles->forget(...),
            deleteOwned: $this->roles->deleteOwned(...),
            inUse: $this->roles->inUse(...),
            gone: static function (string $userId): void {
                require_once dirname(__DIR__, 2) . '/src/functions/userInterface.php';
                \qs_person_gone($userId);
            },
            projects: fn (string $userId): array => $this->roles->projects($userId)['projects'],
            agentsKept: static function (): bool {
                require_once dirname(__DIR__, 2) . '/src/functions/userInterface.php';
                // Asked of the implementation this installation runs, which may be an entry of a deployer's that hands everything on to this one.
                return (\QuickSite\Caller::current()?->people ?? \qs_people())->keepsAgentAccess();
            },
            changesNothing: function (string $role): bool {
                require_once dirname(__DIR__, 2) . '/src/functions/quota.php';
                return $this->roles->agentAllowed($role, true, \qs_changing_commands()) === [];
            },
            agentTakenBack: static function (string $userId, string $agent): void {
                require_once dirname(__DIR__, 2) . '/src/functions/userInterface.php';
                \qs_agent_previews_end($userId, $agent);
            },
        );
        $this->storage = new Storage(
            limit: fn (): int => $this->accounts->storageBytes(),
            owner: $this->roles->ownerOf(...),
            owned: $this->roles->ownedIds(...),
            projectSize: static function (string $project, bool $lastKnown): int {
                require_once dirname(__DIR__, 2) . '/src/functions/spaceUsage.php';
                return \qs_project_size($project, $lastKnown);
            },
            personSize: static function (string $userId): int {
                require_once dirname(__DIR__, 2) . '/src/functions/spaceUsage.php';
                // Snippets that cannot be read count for nothing here: the panel and PHP's error log say so.
                return \qs_personal_snippets_space($userId) ?? 0;
            },
        );
    }

    public function contract(): int
    {
        return $this->accounts->contract();
    }

    public function offers(#[\SensitiveParameter] UserRequest $request): array
    {
        // Every request's first question: a wrong roles' file stops each one here, as a wrong settings' file does.
        $this->roles->roles();
        return $this->accounts->offers($request);
    }

    public function identify(#[\SensitiveParameter] UserRequest $request): array
    {
        return $this->accounts->identify($request);
    }

    public function describe(array $userIds): array
    {
        return $this->accounts->describe($userIds);
    }

    public function operation(string $name, #[\SensitiveParameter] array $fields, ?string $userId, #[\SensitiveParameter] UserRequest $request): array
    {
        $answer = $this->accounts->operation($name, $fields, $userId, $request);
        if ($name === 'signIn' && $answer['status'] === 200) {
            // Said once somebody has signed in, and at no other request: a line for each would fill the log, and a refused attempt is anybody's.
            try {
                require_once dirname(__DIR__, 2) . '/src/functions/commandCategories.php';
                $this->roles->tellUnknown(array_keys(\loadCategoriesConfig()));
            } catch (\Throwable) {
                // They are signed in. A roles file that is wrong has stopped the request before (offers()).
            }
        }
        return $answer;
    }

    public function allowed(string $userId, ?string $project, array $commands): array
    {
        return $this->roles->allowed($userId, $project, $commands);
    }

    public function agentAllowed(string $userId, string $agent, ?string $project, array $commands): array
    {
        $given = $this->accounts->agentGiven($userId, $agent);
        return $given === null || ($project !== null && !in_array($project, $given['projects'], true))
            ? []
            : $this->roles->agentAllowed($given['role'], $project !== null, $commands);
    }

    public function agentProjects(string $userId, string $agent): array
    {
        return $this->accounts->agentGiven($userId, $agent)['projects'] ?? [];
    }

    public function disconnectAgent(string $userId, string $agent): void
    {
        $this->accounts->disconnectAgent($userId, $agent);
    }

    public function projectCreated(string $project, string $userId): void
    {
        $this->roles->projectCreated($project, $userId);
    }

    public function projectDeleted(string $project): void
    {
        $this->roles->projectDeleted($project);
    }

    public function projects(string $userId): array
    {
        return $this->roles->projects($userId);
    }

    public function selectProject(string $userId, string $project): void
    {
        $this->roles->selectProject($userId, $project);
    }

    public function membership(string $name, array $fields, string $userId, ?string $project): array
    {
        return $this->roles->membership($name, $fields, $userId, $project);
    }

    public function stars(string $userId): array
    {
        return $this->roles->stars($userId);
    }

    public function starProject(string $userId, string $project, bool $starred): void
    {
        $this->roles->starProject($userId, $project, $starred);
    }

    public function preferences(string $userId): array
    {
        return $this->roles->preferences($userId);
    }

    public function setPreference(string $userId, string $name, string $value): void
    {
        $this->roles->setPreference($userId, $name, $value);
    }

    public function storage(string $userId): array
    {
        return $this->storage->storage($userId);
    }

    public function mayGrow(string $userId, ?string $project, int $bytes): array
    {
        return $this->storage->mayGrow($userId, $project, $bytes);
    }

    public function projectHolds(string $project, int $bytes): void
    {
        $this->storage->projectHolds($project, $bytes);
    }

    public function personHolds(string $userId, int $bytes): void
    {
        $this->storage->personHolds($userId, $bytes);
    }

    /**
     * Removes the files of the sessions already refused, and returns how many went, or would go when $dryRun is true: what the deployer's session-sweep tool asks.
     */
    public function sweepSessions(bool $dryRun = false): int
    {
        return $this->accounts->sweep($dryRun);
    }

    /**
     * Returns how many session files the example holds.
     */
    public function sessionCount(): int
    {
        return $this->accounts->sessionCount();
    }

    /**
     * Takes out of their files the agents that ended long ago, or whose account is gone, and returns how many went, or would go when $dryRun is true: asked by the same tool.
     */
    public function sweepAgents(bool $dryRun = false): int
    {
        return $this->accounts->sweepAgents($dryRun);
    }

    /**
     * Returns how many people have a file of agents.
     */
    public function agentFiles(): int
    {
        return $this->accounts->agentFiles();
    }
}
