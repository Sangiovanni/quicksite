<?php
/**
 * The example implementation of the user interface: its parts, put together.
 */

declare(strict_types=1);

namespace QuickSite\UserExamples;

use QuickSite\UserAccess;
use QuickSite\UserAccounts;
use QuickSite\UserCapabilities;
use QuickSite\UserRecognition;
use QuickSite\UserRequest;

/**
 * The implementation an installation runs as shipped: it keeps the three required interfaces and the account door's by handing each question to the part that answers it, and decides nothing itself.
 *
 * Two parts, each a class a deployer's entry can build alone:
 * AccountsAndSessions (what is offered, who calls, the display names, the
 * operations at the account door) and RolesAndMemberships (which commands a
 * person may run, their projects). It keeps no stars through the contract.
 *
 * Where a part needs another, or the installation, it is given a function
 * for it here and nothing else crosses: accounts and sessions writes its
 * events in the installation's journal, asks roles and memberships what
 * blocks an account's deletion and has it take the person out of every
 * project, and gives the first account the projects the installation
 * shipped with; roles and memberships asks accounts and sessions whether a
 * user id is an account's.
 */
final class Implementation implements UserCapabilities, UserRecognition, UserAccess, UserAccounts
{
    private readonly AccountsAndSessions $accounts;

    private readonly RolesAndMemberships $roles;

    public function __construct()
    {
        $this->roles = new RolesAndMemberships(isAccount: fn (string $userId): bool => $this->accounts->holds($userId));
        $this->accounts = new AccountsAndSessions(
            trail: static function (string $event, array $detail, ?string $userId): void {
                require_once dirname(__DIR__, 2) . '/src/functions/securityLog.php';
                \qs_security_log($event, $detail, $userId);
            },
            owned: $this->roles->owned(...),
            forget: $this->roles->forget(...),
            firstAccount: static function (string $userId): void {
                require_once dirname(__DIR__, 2) . '/src/functions/firstRun.php';
                \qs_first_run_adopt_projects($userId);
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
        return $this->accounts->operation($name, $fields, $userId, $request);
    }

    public function allowed(string $userId, ?string $project, array $commands): array
    {
        return $this->roles->allowed($userId, $project, $commands);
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
}
