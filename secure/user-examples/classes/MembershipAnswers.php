<?php
/**
 * What the example answers a member command: who may do what to whom in a
 * project, what each change leaves the people it concerns, and what each
 * refusal says.
 */

declare(strict_types=1);

namespace QuickSite\UserExamples;

use Closure;

/**
 * Turns a member command into the example's answer: one method a command, its rules run on the project's roster as it is at that moment, under its lock, so that no other change comes between a rule and what it decides.
 *
 * The rules:
 *
 *   rank      a person gives, changes and takes away only roles strictly
 *             below their own, and proposes one at most their own; the owner's
 *             role moves by transferOwnership alone
 *   consent   somebody belongs to a project once both sides have agreed: an
 *             invitation the person accepts, or their own request somebody
 *             approves. A proposal, one member vouching for somebody, becomes
 *             an invitation when it is approved
 *   notices   whoever another person's decision takes something from, or gives
 *             something to, is left a notice, in the same change: it can't be
 *             lost between the two. Who decides for themselves is left none
 *
 * Every command is checked in one order: its fields' values, 400; the account
 * it names, 404; what it acts on in the project, 404; the owner, who can't be
 * acted on, 400; the caller's rank, 403; what is there already, 409. Whether
 * the caller may run the command at all was allowed()'s answer, before.
 *
 * A person is named by their id and their display name, null when no account
 * has the id any more. A roster that is wrong stops the call, as an accounts'
 * file that is wrong does: it is never taken for an empty one.
 */
final class MembershipAnswers
{
    /** The most characters of a note that are kept. */
    private const NOTE_LENGTH = 500;

    /**
     * @param Memberships $memberships who belongs to each project
     * @param Closure(string, string, ?string): ?string $counted the role a person's request counts with in a project, from their user id, the project and the role its roster gives them: every rule of rank reads the caller's through it
     * @param Closure(string): bool $isAccount tells whether a user id is an account's now, read again at each call
     * @param Closure(list<string>): array<array-key, string> $names the display names of the accounts among user ids, by id
     */
    public function __construct(
        private readonly Memberships $memberships,
        private readonly Closure $counted,
        private readonly Closure $isAccount,
        private readonly Closure $names,
    ) {
    }

    /**
     * Returns the example's whole answer to a member command.
     *
     * @param array<string, mixed> $fields the command's, checked by the engine, with project_name
     * @return array<string, mixed>
     */
    public function answer(string $name, array $fields, string $userId, ?string $project): array
    {
        if ($project === null) {
            return self::unknown();
        }
        try {
            return match ($name) {
                'listMembers' => $this->listMembers($fields, $userId, $project),
                'getProjectRoster' => $this->getProjectRoster($fields, $userId, $project),
                'inviteMember' => $this->inviteMember($fields, $userId, $project),
                'cancelInvitation' => $this->cancelInvitation($fields, $userId, $project),
                'changeMemberRole' => $this->changeMemberRole($fields, $userId, $project),
                'removeMember' => $this->removeMember($fields, $userId, $project),
                'approveJoinRequest' => $this->approveJoinRequest($fields, $userId, $project),
                'denyJoinRequest' => $this->denyJoinRequest($fields, $userId, $project),
                'proposeMember' => $this->proposeMember($fields, $userId, $project),
                'transferOwnership' => $this->transferOwnership($fields, $userId, $project),
                'setJoinPolicy' => $this->setJoinPolicy($fields, $userId, $project),
                'deleteProject' => $this->deleteProject($fields, $userId, $project),
                default => self::unknown(),
            };
        } catch (MembershipsFault $fault) {
            if ($fault->kind !== MembershipsFault::LOCK && $fault->kind !== MembershipsFault::FILE) {
                throw $fault;
            }
            // Its line is in PHP's error log. Nothing was changed, and the same request may pass a moment later.
            return self::said(500, 'server.file_write_failed', 'The membership change could not be saved. Nothing was changed.');
        }
    }

    // ---- What is there --------------------------------------------------------------------------------------------------------

    /**
     * Who belongs to the project, the highest role first, and who waits: invitations sent, requests to join and proposals.
     *
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    private function listMembers(array $fields, string $userId, string $project): array
    {
        $roster = $this->memberships->roster($project) ?? self::nobody();
        $mine = $this->rankedAs($userId, $project, $roster);
        $names = $this->namesIn($roster, true);
        $invitations = [];
        foreach ($roster['invitations'] ?? [] as $target => $waiting) {
            $target = (string) $target;
            $row = self::person($target, $names) + [
                'role' => $waiting['role'],
                'direction' => $waiting['direction'],
                'invited_by' => self::person($waiting['by'], $names),
                'at' => $waiting['at'] ?? null,
            ];
            if (is_string($waiting['sponsor'] ?? null)) {
                $row['sponsored_by'] = self::person($waiting['sponsor'], $names);
            }
            if (is_string($waiting['note'] ?? null) && $waiting['note'] !== '') {
                $row['note'] = $waiting['note'];
            }
            $verbs = $waiting['direction'] === 'invite' ? ['cancelInvitation'] : ['approveJoinRequest', 'denyJoinRequest'];
            $invitations[] = $row + ['may' => Roles::outranks((string) $mine, $waiting['role']) ? $verbs : []];
        }
        return $this->listed($fields, $userId, $project, $roster, 'Members listed successfully', $names, $invitations);
    }

    /**
     * Who belongs to the project, the highest role first: nothing of who waits, which is listMembers' to say.
     *
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    private function getProjectRoster(array $fields, string $userId, string $project): array
    {
        $roster = $this->memberships->roster($project) ?? self::nobody();
        return $this->listed($fields, $userId, $project, $roster, 'Roster listed successfully', $this->namesIn($roster, false), null);
    }

    /**
     * The answer of the two commands above: the members, those who wait when they are given, the roles the caller may choose among, and whether anybody may ask to join. Each list is cut to the page asked for; the counts are of the whole list.
     *
     * @param array<string, mixed> $fields
     * @param array<string, mixed> $roster
     * @param array<array-key, string> $names
     * @param list<array<string, mixed>>|null $invitations
     * @return array<string, mixed>
     */
    private function listed(array $fields, string $userId, string $project, array $roster, string $message, array $names, ?array $invitations): array
    {
        if (($fields['limit'] ?? 1) < 1) {
            return self::said(400, 'validation.invalid_format', 'limit must be at least 1', errors: [self::error('limit', 'validation.invalid_value', 'Must be at least 1')]);
        }
        $mine = $this->rankedAs($userId, $project, $roster);
        $members = [];
        foreach ($roster['members'] as $target => $member) {
            $target = (string) $target;
            $members[] = self::person($target, $names) + [
                'role' => $member['role'],
                'is_owner' => $member['role'] === Roles::OWNER,
                'may' => $this->mayTo($userId, $mine, $target, $member['role'], $roster),
            ];
        }
        usort($members, static fn (array $a, array $b): int => Roles::rank($b['role']) <=> Roles::rank($a['role'])
            ?: strcasecmp((string) $a['name'], (string) $b['name'])
            ?: strcmp($a['user_id'], $b['user_id']));
        $page = static fn (array $rows): array => array_slice($rows, $fields['start'] ?? 0, $fields['limit'] ?? null);
        return self::said(200, 'operation.success', $message, ['project' => $project]
            + ($invitations === null ? [] : ['owner_user_id' => $roster['owner'] ?? null])
            + ['members' => $page($members)]
            + ($invitations === null ? [] : ['invitations' => $page($invitations)])
            + ['member_count' => count($members)]
            + ($invitations === null ? [] : ['invitation_count' => count($invitations)])
            + ['join_policy' => $roster['join_policy'] ?? 'closed', 'roles' => Roles::choices($mine)]);
    }

    /**
     * What the caller may do to one member by the rules of rank: the commands whose rule they pass for that person.
     *
     * @param array<string, mixed> $roster
     * @return list<string>
     */
    private function mayTo(string $userId, ?string $mine, string $target, string $role, array $roster): array
    {
        if ($target === $userId || $role === Roles::OWNER) {
            return [];
        }
        return [
            ...(Roles::outranks((string) $mine, $role) ? ['changeMemberRole', 'removeMember'] : []),
            ...($mine === Roles::OWNER && ($roster['owner'] ?? null) === $userId ? ['transferOwnership'] : []),
        ];
    }

    // ---- What the project offers somebody -------------------------------------------------------------------------------------

    /**
     * Offers somebody a role below the caller's: they belong to the project once they accept.
     *
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    private function inviteMember(array $fields, string $userId, string $project): array
    {
        $target = $fields['user_id'];
        $role = $fields['role'];
        $refused = self::roleRefused('role', $role, "The 'owner' role cannot be offered — use transferOwnership on an existing member");
        if ($refused !== null) {
            return $refused;
        }
        $entry = ['role' => $role, 'direction' => 'invite', 'by' => $userId, 'at' => $this->today()]
            + self::noted($fields['note'] ?? null)
            + self::named($fields);
        return $this->memberships->change($project, function (array $roster) use ($target, $role, $entry, $userId, $project): array {
            if (!($this->isAccount)($target)) {
                return self::refused(404, 'user.not_found', 'No account with this user id');
            }
            if (!Roles::outranks((string) $this->rankedAs($userId, $project, $roster), $role)) {
                return self::refused(403, 'authz.insufficient_rank', 'You can only offer roles of strictly lower rank than your own');
            }
            if (isset($roster['members'][$target])) {
                return self::refused(409, 'member.already_exists', 'This user is already a member of the project');
            }
            if (isset($roster['invitations'][$target])) {
                return self::refused(409, 'invitation.already_pending', $roster['invitations'][$target]['direction'] === 'request'
                    ? 'This user already has a pending join request or proposal — approve or deny it first'
                    : 'This user already has a pending invitation — cancel it first to change the offer');
            }
            $roster['invitations'][$target] = $entry;
            return [$roster, [], self::said(201, 'resource.created', 'Invitation sent', ['project' => $project]
                + self::person($target, $this->namesOf([$target]))
                + ['role' => $role, 'at' => $entry['at']])];
        });
    }

    /**
     * Takes back an invitation nobody has answered yet. The person is left no notice: nothing was decided against them. A request or a proposal is not one: it is approved or denied.
     *
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    private function cancelInvitation(array $fields, string $userId, string $project): array
    {
        $target = $fields['user_id'];
        return $this->memberships->change($project, function (array $roster) use ($target, $userId, $project): array {
            $waiting = $roster['invitations'][$target] ?? null;
            if (($waiting['direction'] ?? null) !== 'invite') {
                return self::refused(404, 'invitation.not_found', 'No pending invitation for this user');
            }
            if (!Roles::outranks((string) $this->rankedAs($userId, $project, $roster), $waiting['role'])) {
                return self::refused(403, 'authz.insufficient_rank', 'You can only cancel invitations for roles of strictly lower rank than your own');
            }
            unset($roster['invitations'][$target]);
            return [$roster, [], self::said(200, 'operation.success', 'Invitation cancelled', ['project' => $project, 'user_id' => $target, 'cancelled' => true])];
        });
    }

    // ---- A member -------------------------------------------------------------------------------------------------------------

    /**
     * Gives a member another role, both the one they hold and the new one below the caller's. The member is left a notice, with both roles and who changed it.
     *
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    private function changeMemberRole(array $fields, string $userId, string $project): array
    {
        $target = $fields['user_id'];
        $role = $fields['role'];
        $refused = $target === $userId
            ? self::said(400, 'member.cannot_target_self', 'You cannot change your own role')
            : self::roleRefused('role', $role, "The 'owner' role cannot be assigned — use transferOwnership");
        if ($refused !== null) {
            return $refused;
        }
        return $this->memberships->change($project, function (array $roster) use ($target, $role, $userId, $project): array {
            $held = $roster['members'][$target]['role'] ?? null;
            if ($held === null) {
                return self::refused(404, 'member.not_found', 'This user is not a member of the project');
            }
            if ($held === Roles::OWNER) {
                return self::refused(400, 'member.owner_immutable', "The owner's role can only change through transferOwnership");
            }
            $mine = (string) $this->rankedAs($userId, $project, $roster);
            if (!Roles::outranks($mine, $held) || !Roles::outranks($mine, $role)) {
                return self::refused(403, 'authz.insufficient_rank', 'You can only manage members and assign roles of strictly lower rank than your own');
            }
            $data = ['project' => $project, 'user_id' => $target, 'role' => $role, 'previous_role' => $held, 'role_changed' => $held !== $role];
            if ($held === $role) {
                return [null, [], self::said(200, 'operation.success', 'Member already holds this role', $data)];
            }
            $roster['members'][$target]['role'] = $role;
            return [$roster, [$target => [Memberships::ROLE_CHANGED => $this->roleChanged($held, $role, $userId)]], self::said(200, 'operation.success', 'Member role updated', $data)];
        });
    }

    /**
     * Takes a member whose role is below the caller's out of the project. They are left a notice, with the project's name, which they can't read any more, and the caller's reason when there is one.
     *
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    private function removeMember(array $fields, string $userId, string $project): array
    {
        $target = $fields['user_id'];
        if ($target === $userId) {
            return self::said(400, 'member.cannot_target_self', 'You cannot remove yourself — leaving a project is an account operation, done from your memberships page');
        }
        $notice = ['name' => $fields['project_name'] ?? $project, 'at' => $this->today()] + self::noted($fields['note'] ?? null);
        return $this->memberships->change($project, function (array $roster) use ($target, $notice, $userId, $project): array {
            $held = $roster['members'][$target]['role'] ?? null;
            if ($held === null) {
                return self::refused(404, 'member.not_found', 'This user is not a member of the project');
            }
            if ($held === Roles::OWNER) {
                return self::refused(400, 'member.owner_immutable', 'The owner cannot be removed — transfer ownership first');
            }
            if (!Roles::outranks((string) $this->rankedAs($userId, $project, $roster), $held)) {
                return self::refused(403, 'authz.insufficient_rank', 'You can only remove members of strictly lower rank than your own');
            }
            unset($roster['members'][$target]);
            return [$roster, [$target => ['removed' => $notice]], self::said(200, 'operation.success', 'Member removed', ['project' => $project, 'user_id' => $target, 'removed' => true])];
        });
    }

    /**
     * Makes a member the project's owner, and gives the owner another role, in one write. The new owner is left a notice; the former one, who chose the role they keep, loses a notice of a role changed that still waited.
     *
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    private function transferOwnership(array $fields, string $userId, string $project): array
    {
        $target = $fields['user_id'];
        $kept = $fields['old_owner_role'] ?? Roles::belowOwner();
        if (($fields['confirm'] ?? false) !== true) {
            return self::said(400, 'validation.confirmation_required', 'Ownership transfer must be confirmed', ['warning' => 'The member named becomes the project\'s owner; you keep old_owner_role (' . Roles::belowOwner() . ' when it is not sent)'], [self::error('confirm', 'validation.required', 'Set confirm=true to proceed')]);
        }
        $refused = $target === $userId
            ? self::said(400, 'member.cannot_target_self', 'You cannot transfer a project to yourself')
            : self::roleRefused('old_owner_role', $kept, 'old_owner_role must be below owner');
        if ($refused !== null) {
            return $refused;
        }
        return $this->memberships->change($project, function (array $roster) use ($target, $kept, $userId, $project): array {
            if (!($this->isAccount)($target)) {
                return self::refused(404, 'user.not_found', 'No account with this user id');
            }
            if ($roster['owner'] !== $userId || $this->rankedAs($userId, $project, $roster) !== Roles::OWNER) {
                return self::refused(403, 'authz.insufficient_rank', 'Only the current owner can transfer ownership');
            }
            $held = $roster['members'][$target]['role'] ?? null;
            if ($held === null) {
                return self::refused(400, 'member.not_a_member', 'The new owner must already be a member — invite them first');
            }
            $names = $this->namesOf([$target, $userId]);
            $roster['owner'] = $target;
            $roster['members'][$target]['role'] = Roles::OWNER;
            $roster['members'][$userId]['role'] = $kept;
            return [
                $roster,
                [
                    $target => [Memberships::ROLE_CHANGED => $this->roleChanged($held, Roles::OWNER, $userId)],
                    $userId => [Memberships::ROLE_CHANGED => null],
                ],
                self::said(200, 'operation.success', 'Ownership transferred', [
                    'project' => $project,
                    'new_owner' => self::person($target, $names),
                    'old_owner' => self::person($userId, $names),
                    'old_owner_role' => $kept,
                    'transferred' => true,
                ]),
            ];
        });
    }

    // ---- What somebody asks of the project ------------------------------------------------------------------------------------

    /**
     * Vouches for somebody, for a role at most the caller's own: whoever may approve it does, or doesn't, and the person is told nothing before.
     *
     * The join policy does not close it: it closes the door somebody outside
     * knocks at, not a member's word for them.
     *
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    private function proposeMember(array $fields, string $userId, string $project): array
    {
        $target = $fields['user_id'];
        $role = $fields['role'];
        $note = self::note($fields['note'] ?? null);
        $refused = $note === null
            ? self::noteMissing('user_id, role and note are required — a proposal always carries its vouch')
            : self::roleRefused('role', $role, "The 'owner' role cannot be proposed — ownership moves only via transferOwnership");
        if ($refused !== null) {
            return $refused;
        }
        $entry = ['role' => $role, 'direction' => 'request', 'by' => $userId, 'at' => $this->today(), 'note' => $note];
        return $this->memberships->change($project, function (array $roster) use ($target, $role, $entry, $userId, $project): array {
            if (!($this->isAccount)($target)) {
                return self::refused(404, 'user.not_found', 'No account with this user id');
            }
            $mine = $this->rankedAs($userId, $project, $roster);
            if ($mine === null) {
                return self::refused(403, 'authz.insufficient_rank', 'You must be a member of this project to propose someone');
            }
            if (Roles::rank($role) > Roles::rank($mine)) {
                return self::refused(403, 'authz.insufficient_rank', 'You cannot propose a role higher than your own');
            }
            if (isset($roster['members'][$target])) {
                return self::refused(409, 'member.already_exists', 'This user is already a member of the project');
            }
            if (isset($roster['invitations'][$target])) {
                return self::refused(409, 'invitation.already_pending', 'This user already has a pending invitation, request or proposal on this project');
            }
            $roster['invitations'][$target] = $entry;
            return [$roster, [], self::said(201, 'resource.created', 'Proposal recorded — somebody who manages the project\'s members must validate it before the person is invited', ['project' => $project]
                + self::person($target, $this->namesOf([$target]))
                + ['role' => $role, 'at' => $entry['at'], 'proposed' => true])];
        });
    }

    /**
     * Says yes to a request or to a proposal, for the role it holds or for another the caller names, below their own either way.
     *
     * Their own request: the person asked, so they belong to the project from
     * now on, and are left a notice with the role given, which may be another
     * than the one asked for. A proposal: they were told nothing yet, so it
     * becomes an invitation from the caller, which they answer; it keeps who
     * proposed them, and why.
     *
     * A request whose account is gone, or a proposal whose author left the
     * project, no longer holds: it is taken away, and refused.
     *
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    private function approveJoinRequest(array $fields, string $userId, string $project): array
    {
        $target = $fields['user_id'];
        $chosen = ($fields['role'] ?? '') === '' ? null : $fields['role'];
        $refused = $chosen === null ? null : self::roleRefused('role', $chosen, 'The owner role cannot be granted here — use transferOwnership');
        if ($refused !== null) {
            return $refused;
        }
        return $this->memberships->change($project, function (array $roster) use ($target, $chosen, $fields, $userId, $project): array {
            $waiting = $roster['invitations'][$target] ?? null;
            if (($waiting['direction'] ?? null) !== 'request') {
                return self::refused(404, 'request.not_found', 'No pending join request or proposal for this user');
            }
            $role = $chosen ?? $waiting['role'];
            if (!Roles::outranks((string) $this->rankedAs($userId, $project, $roster), $role)) {
                return self::refused(403, 'authz.insufficient_rank', 'You can only approve requests for roles of strictly lower rank than your own');
            }
            $asked = $waiting['by'] === $target;
            if (!($this->isAccount)($target) || (!$asked && !isset($roster['members'][$waiting['by']]))) {
                unset($roster['invitations'][$target]);
                return [$roster, [], self::said(409, 'request.void', 'This request is no longer valid (the account or its sponsor is gone); it has been removed')];
            }
            $data = ['project' => $project] + self::person($target, $this->namesOf([$target])) + ['role' => $role, 'approved' => true, 'joined' => $asked];
            if ($asked) {
                unset($roster['invitations'][$target]);
                $roster['members'][$target] = ['role' => $role];
                return [
                    $roster,
                    [$target => [Memberships::APPROVED => ['role' => $role, 'at' => $this->today()]]],
                    self::said(200, 'operation.success', 'Request approved — the requester is now a member', $data),
                ];
            }
            $roster['invitations'][$target] = ['role' => $role, 'direction' => 'invite', 'by' => $userId, 'sponsor' => $waiting['by'], 'at' => $this->today()]
                + self::noted($waiting['note'] ?? null)
                + self::named($fields);
            return [$roster, [], self::said(200, 'operation.success', 'Proposal validated — the person now has a real invitation to answer', $data + ['converted_to_invitation' => true])];
        });
    }

    /**
     * Says no to a request or to a proposal for a role below the caller's: nobody refuses what they could not grant.
     *
     * Their own request: the person is left a notice with the reason, by the
     * project's id, whose name they were never shown. A proposal: they were
     * told of nothing, and still aren't.
     *
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    private function denyJoinRequest(array $fields, string $userId, string $project): array
    {
        $target = $fields['user_id'];
        $note = self::note($fields['note'] ?? null);
        if ($note === null) {
            return self::noteMissing('user_id and note are required — a refusal always carries its reason');
        }
        return $this->memberships->change($project, function (array $roster) use ($target, $note, $userId, $project): array {
            $waiting = $roster['invitations'][$target] ?? null;
            if (($waiting['direction'] ?? null) !== 'request') {
                return self::refused(404, 'request.not_found', 'No pending join request or proposal for this user');
            }
            if (!Roles::outranks((string) $this->rankedAs($userId, $project, $roster), $waiting['role'])) {
                return self::refused(403, 'authz.insufficient_rank', 'You can only deny requests for roles of strictly lower rank than your own');
            }
            unset($roster['invitations'][$target]);
            $notices = $waiting['by'] === $target ? [$target => ['refused' => ['name' => $project, 'at' => $this->today(), 'note' => $note]]] : [];
            return [$roster, $notices, self::said(200, 'operation.success', 'Join request denied', ['project' => $project, 'user_id' => $target, 'denied' => true])];
        });
    }

    // ---- The project ----------------------------------------------------------------------------------------------------------

    /**
     * Opens or closes the project to requests to join. Closing it leaves the requests that already wait.
     *
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    private function setJoinPolicy(array $fields, string $userId, string $project): array
    {
        $policy = $fields['policy'];
        if (!in_array($policy, Memberships::JOIN_POLICIES, true)) {
            return self::said(400, 'validation.invalid_format', "policy must be 'open' or 'closed'", errors: [self::error('policy', 'validation.invalid_value', "Must be 'open' or 'closed'")]);
        }
        return $this->memberships->change($project, function (array $roster) use ($policy, $userId, $project): array {
            if ($this->rankedAs($userId, $project, $roster) === null) {
                return self::refused(403, 'authz.insufficient_rank', 'You must be a member of this project to change its join policy');
            }
            $previous = $roster['join_policy'] ?? 'closed';
            $data = ['project' => $project, 'join_policy' => $policy, 'previous' => $previous, 'changed' => $previous !== $policy];
            if ($policy === 'open') {
                $data['note'] = 'An open join policy lets any authenticated account that knows the project id send a request — and thereby learn the project exists.';
            }
            if ($previous === $policy) {
                return [null, [], self::said(200, 'operation.success', "Join policy already '" . $policy . "'", $data)];
            }
            $roster['join_policy'] = $policy;
            return [$roster, [], self::said(200, 'operation.success', "Join policy set to '" . $policy . "'", $data)];
        });
    }

    /**
     * Keeps, for the length of the request, the name of a project about to be deleted and who deletes it: projectDeleted(), which follows, is told the id alone, and leaves everybody else a notice that says the name.
     *
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    private function deleteProject(array $fields, string $userId, string $project): array
    {
        $this->memberships->closing($project, $fields['project_name'] ?? $project, $userId);
        return self::said(200, 'operation.success', 'The project\'s people will be told.');
    }

    // ---- What the rules share -------------------------------------------------------------------------------------------------

    /**
     * Returns the role a person's request counts with in a project, from its roster as it is given; null when they don't belong to it.
     *
     * @param array<string, mixed> $roster
     */
    private function rankedAs(string $userId, string $project, array $roster): ?string
    {
        return ($this->counted)($userId, $project, $roster['members'][$userId]['role'] ?? null);
    }

    /**
     * Returns the refusal of a role that can't be given to somebody: the owner's, or what is no role; null for any other.
     *
     * @return array<string, mixed>|null
     */
    private static function roleRefused(string $field, string $role, string $owner): ?array
    {
        if ($role === Roles::OWNER) {
            return self::said(400, 'member.role_not_assignable', $owner);
        }
        return Roles::rank($role) > 0 ? null : self::said(400, 'validation.invalid_format', 'Unknown ' . $field, errors: [self::error($field, 'validation.invalid_value', 'Must be one of the built-in roles')]);
    }

    /**
     * Returns a note as it is kept: trimmed, cut to NOTE_LENGTH characters, without control characters; null when nothing is left of it.
     */
    private static function note(mixed $note): ?string
    {
        $note = is_string($note) ? preg_replace('/[\x00-\x1F\x7F]/', '', mb_substr(trim($note), 0, self::NOTE_LENGTH, 'UTF-8')) : null;
        return $note === null || $note === '' ? null : $note;
    }

    /**
     * Returns a note as the member of an entry or of a notice, or nothing for one that is empty.
     *
     * @return array{note?: string}
     */
    private static function noted(mixed $note): array
    {
        $note = self::note($note);
        return $note === null ? [] : ['note' => $note];
    }

    /**
     * Returns the project's name as the member of an invitation: the person invited is shown it before they can read it from the project.
     *
     * @param array<string, mixed> $fields
     * @return array{project_name?: string}
     */
    private static function named(array $fields): array
    {
        return is_string($fields['project_name'] ?? null) ? ['project_name' => $fields['project_name']] : [];
    }

    /**
     * Returns the refusal of a note that must say something and is empty once cleaned.
     *
     * @return array<string, mixed>
     */
    private static function noteMissing(string $message): array
    {
        return self::said(400, 'validation.missing_field', $message, errors: [self::error('note', 'validation.required', 'Required field')]);
    }

    /**
     * Returns the notice of a role somebody changed.
     *
     * @return array{from: string, to: string, by: string, at: string}
     */
    private function roleChanged(string $from, string $to, string $by): array
    {
        return ['from' => $from, 'to' => $to, 'by' => $by, 'at' => $this->today()];
    }

    /**
     * Returns the names of everybody a roster's answer names: its members, and with those who wait, who they are, who invited them and who proposed them.
     *
     * @param array<string, mixed> $roster
     * @return array<array-key, string>
     */
    private function namesIn(array $roster, bool $waiting): array
    {
        $ids = array_keys($roster['members']);
        foreach ($waiting ? $roster['invitations'] ?? [] : [] as $target => $entry) {
            $ids = [...$ids, $target, $entry['by'], $entry['sponsor'] ?? null];
        }
        return $this->namesOf(array_filter($ids, static fn (mixed $id): bool => $id !== null));
    }

    /**
     * Returns the display names of the accounts among some user ids, by id.
     *
     * @param array<array-key, int|string> $ids
     * @return array<array-key, string>
     */
    private function namesOf(array $ids): array
    {
        // An id of digits alone comes back from an array's key as an integer.
        return ($this->names)(array_values(array_unique(array_map(strval(...), $ids))));
    }

    /**
     * Returns a person as every answer names one.
     *
     * @param array<array-key, string> $names
     * @return array{user_id: string, name: string|null}
     */
    private static function person(string $userId, array $names): array
    {
        return ['user_id' => $userId, 'name' => $names[$userId] ?? null];
    }

    /**
     * Returns the roster of a project none is held for: nobody's.
     *
     * @return array<string, mixed>
     */
    private static function nobody(): array
    {
        return ['owner' => null, 'members' => [], 'invitations' => []];
    }

    private function today(): string
    {
        return $this->memberships->today();
    }

    /**
     * Returns a refusal as a change's rules return it: nothing to write, nobody to tell, and the answer.
     *
     * @return array{0: null, 1: array{}, 2: array<string, mixed>}
     */
    private static function refused(int $status, string $code, string $message): array
    {
        return [null, [], self::said($status, $code, $message)];
    }

    /**
     * Returns the answer to a name that is none of the example's.
     *
     * @return array<string, mixed>
     */
    private static function unknown(): array
    {
        return self::said(404, 'memberships.unknown', 'This installation does not know this member command.');
    }

    /**
     * Returns an answer: its status, its code and its sentence; its data and its errors when it has any.
     *
     * @param array<string, mixed> $data
     * @param list<array{field: string, code: string, message: string}> $errors
     * @return array<string, mixed>
     */
    private static function said(int $status, string $code, string $message, array $data = [], array $errors = []): array
    {
        return ['status' => $status, 'code' => $code, 'message' => $message] + ($data === [] ? [] : ['data' => $data]) + ($errors === [] ? [] : ['errors' => $errors]);
    }

    /**
     * Returns one error of a field.
     *
     * @return array{field: string, code: string, message: string}
     */
    private static function error(string $field, string $code, string $message): array
    {
        return ['field' => $field, 'code' => $code, 'message' => $message];
    }
}
