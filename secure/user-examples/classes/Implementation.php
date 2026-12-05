<?php
/**
 * The example implementation of the user interface: its parts, put together.
 */

declare(strict_types=1);

namespace QuickSite\UserExamples;

use QuickSite\UserAccess;
use QuickSite\UserCapabilities;
use QuickSite\UserRecognition;
use QuickSite\UserRequest;

/**
 * The implementation an installation runs as shipped: it keeps the three required interfaces by handing each question to the part that answers it, and decides nothing itself.
 *
 * Two parts, each a class a deployer's entry can build alone:
 * AccountsAndSessions (what is offered, who calls, the display names) and
 * RolesAndMemberships (which commands a person may run, their projects). It
 * keeps neither optional interface: it answers no operation at an account
 * door and keeps no stars through the contract.
 */
final class Implementation implements UserCapabilities, UserRecognition, UserAccess
{
    private readonly AccountsAndSessions $accounts;

    private readonly RolesAndMemberships $roles;

    public function __construct()
    {
        $this->accounts = new AccountsAndSessions();
        $this->roles = new RolesAndMemberships();
    }

    public function contract(): int
    {
        return $this->accounts->contract();
    }

    public function offers(#[\SensitiveParameter] UserRequest $request): array
    {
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
}
