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
 * A person's own commands act for whoever calls and on nobody else: they are
 * answered of their own invitation, request, proposal, membership or notice,
 * and what isn't theirs is not found, whether or not it is there.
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
     * @param Closure(string): bool $decides tells whether a role grants who waits in a project and what answers them
     * @param Closure(string, Closure): bool $whileAccount runs a piece of work while an account can't be deleted, from its user id, and tells whether there was one
     * @param Closure(string, string, string): void $record writes in the installation's journal what a person did about their own membership, from what it is, the project and their user id
     */
    public function __construct(
        private readonly Memberships $memberships,
        private readonly Closure $counted,
        private readonly Closure $isAccount,
        private readonly Closure $names,
        private readonly Closure $decides,
        private readonly Closure $whileAccount,
        private readonly Closure $record,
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
        try {
            return $project === null ? $this->ownAnswer($name, $fields, $userId) : $this->projectAnswer($name, $fields, $userId, $project);
        } catch (MembershipsFault $fault) {
            if ($fault->kind !== MembershipsFault::LOCK && $fault->kind !== MembershipsFault::FILE) {
                throw $fault;
            }
            // Its line is in PHP's error log. Nothing was changed, and the same request may pass a moment later.
            return self::said(500, 'server.file_write_failed', 'The membership change could not be saved. Nothing was changed.');
        }
    }

    /**
     * Answers a person's own command, which runs in no project.
     *
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    private function ownAnswer(string $name, array $fields, string $userId): array
    {
        return match ($name) {
            'listMyMemberships' => $this->listMyMemberships($fields, $userId),
            'listMyInvitations' => $this->listMyInvitations($fields, $userId),
            'listMyProposals' => $this->listMyProposals($fields, $userId),
            'acceptInvitation' => $this->acceptInvitation($fields, $userId),
            'declineInvitation' => $this->declineInvitation($fields, $userId),
            'leaveProject' => $this->leaveProject($fields, $userId),
            'requestToJoin' => $this->requestToJoin($fields, $userId),
            'withdrawRequest' => $this->withdrawRequest($fields, $userId),
            'dismissNotice' => $this->dismissNotice($fields, $userId),
            default => self::unknown(),
        };
    }

    /**
     * Answers a project's command, which the caller was allowed there.
     *
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    private function projectAnswer(string $name, array $fields, string $userId, string $project): array
    {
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
        $refused = self::limitRefused($fields);
        if ($refused !== null) {
            return $refused;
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
        return self::said(200, 'operation.success', $message, ['project' => $project]
            + ($invitations === null ? [] : ['owner_user_id' => $roster['owner'] ?? null])
            + ['members' => self::page($fields, $members)]
            + ($invitations === null ? [] : ['invitations' => self::page($fields, $invitations)])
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
            return self::said(400, 'member.cannot_target_self', 'You cannot remove yourself — leave the project instead (leaveProject)');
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
        $answer = self::said(404, 'user.not_found', 'No account with this user id');
        ($this->whileAccount)($target, function () use ($target, $kept, $userId, $project, &$answer): void {
            $answer = $this->handedOver($target, $kept, $userId, $project);
        });
        return $answer;
    }

    /**
     * Makes a member of a project its owner, and gives the owner until then the role they keep: the answer, or its refusal. The new owner's account can't be deleted meanwhile.
     *
     * @return array<string, mixed>
     */
    private function handedOver(string $target, string $kept, string $userId, string $project): array
    {
        return $this->memberships->change($project, function (array $roster) use ($target, $kept, $userId, $project): array {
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
     * project's id, whose name they were never shown. A proposal: whoever made
     * it is left the notice, with the person they had proposed and the reason,
     * unless they refuse it themselves or belong to the project no more. The
     * person proposed was told of nothing, and still isn't.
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
            $told = ['at' => $this->today(), 'note' => $note];
            $notices = match (true) {
                $waiting['by'] === $target => [$target => ['refused' => ['name' => $project] + $told]],
                $waiting['by'] !== $userId && isset($roster['members'][$waiting['by']]) => [$waiting['by'] => [Memberships::refusedProposal($target) => $told]],
                default => [],
            };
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

    // ---- A person's own side: what they read -----------------------------------------------------------------------------------

    /**
     * The projects the caller belongs to, with their role in each, how much waits for them, and the projects where somebody waits and they may read who.
     *
     * What is theirs is read from their own file. Who waits is read from the
     * roster of each project whose role grants them who waits there, and from
     * no other; one that is wrong is passed over, since its fault is that
     * project's alone, and PHP's error log names it.
     *
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    private function listMyMemberships(array $fields, string $userId): array
    {
        $person = $this->memberships->person($userId);
        $memberships = [];
        $toDecide = [];
        foreach ($this->belongsTo($userId) as $project => $role) {
            $memberships[] = ['project' => $project, 'role' => $role, 'is_owner' => $role === Roles::OWNER, 'since' => $person['projects'][$project]['since'] ?? null];
            $requests = !($this->decides)($role) ? 0 : count(array_filter($this->waitingIn($project), static fn (array $waiting): bool => $waiting['direction'] === 'request'));
            if ($requests > 0) {
                $toDecide[] = ['project' => $project, 'requests' => $requests];
            }
        }
        $standing = array_count_values(array_column($person['projects'], 'status'));
        return self::paged($fields, 'Memberships listed successfully', ['memberships' => $memberships, 'to_decide' => $toDecide], ['counts' => [
            'memberships' => count($memberships),
            'invitations' => $standing['invited'] ?? 0,
            'requests' => $standing['asked'] ?? 0,
            'notices' => count(self::noticesOf($person)),
            'to_decide' => array_sum(array_column($toDecide, 'requests')),
        ]]);
    }

    /**
     * What waits for the caller: the invitations they may answer, their own requests to join, and their notices.
     *
     * A project they don't belong to is named as they may know it: an
     * invitation's by the name it had when it was sent, a request's by its id,
     * which they typed. Of a project they belong to, the id alone is said:
     * they can read its name. A proposal about them is never here: they are
     * told nothing of one.
     *
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    private function listMyInvitations(array $fields, string $userId): array
    {
        $person = $this->memberships->person($userId);
        $invitations = [];
        $requests = [];
        foreach ($person['projects'] as $project => $standing) {
            $project = (string) $project;
            $waiting = $standing['status'] === 'member' ? null : $this->waitingIn($project)[$userId] ?? null;
            if ($waiting === null || ($waiting['direction'] === 'request' && $waiting['by'] !== $userId)) {
                continue;
            }
            $row = ['project' => $project, 'project_name' => $project, 'role' => $waiting['role'], 'at' => $waiting['at'] ?? null] + self::noted($waiting['note'] ?? null);
            if ($waiting['direction'] === 'request') {
                $requests[] = $row;
                continue;
            }
            $invitations[] = self::named($waiting) + $row + ['invited_by' => $waiting['by']]
                + (is_string($waiting['sponsor'] ?? null) ? ['sponsored_by' => $waiting['sponsor']] : []);
        }
        $notices = self::noticesOf($person);
        $names = $this->namesOf([
            ...array_column($invitations, 'invited_by'), ...array_column($invitations, 'sponsored_by'),
            ...array_column($notices, 'by'), ...array_column($notices, 'user'),
        ]);
        return self::paged($fields, 'Invitations listed successfully', [
            'invitations' => self::withPeople($invitations, ['invited_by', 'sponsored_by'], $names),
            'requests' => $requests,
            'notices' => self::withPeople($notices, ['by', 'user'], $names),
        ], ['invitation_count' => count($invitations), 'request_count' => count($requests), 'notice_count' => count($notices)]);
    }

    /**
     * The proposals the caller made that still wait, in the projects they belong to: for somebody's validation, or, once validated, for the person's answer.
     *
     * One that is in neither was answered or taken back; a refusal alone leaves a notice.
     *
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    private function listMyProposals(array $fields, string $userId): array
    {
        $proposals = [];
        foreach (array_keys($this->belongsTo($userId)) as $project) {
            foreach ($this->waitingIn((string) $project) as $target => $waiting) {
                $target = (string) $target;
                $status = match (true) {
                    $target === $userId => null,
                    $waiting['direction'] === 'request' && $waiting['by'] === $userId => 'pending_validation',
                    $waiting['direction'] === 'invite' && ($waiting['sponsor'] ?? null) === $userId => 'awaiting_answer',
                    default => null,
                };
                if ($status !== null) {
                    $proposals[] = ['project' => (string) $project, 'user' => $target, 'role' => $waiting['role'], 'status' => $status, 'at' => $waiting['at'] ?? null]
                        + self::noted($waiting['note'] ?? null);
                }
            }
        }
        return self::paged($fields, 'Proposals listed successfully', [
            'proposals' => self::withPeople($proposals, ['user'], $this->namesOf(array_column($proposals, 'user'))),
        ], ['proposal_count' => count($proposals)]);
    }

    // ---- A person's own side: what they do ------------------------------------------------------------------------------------

    /**
     * Makes the caller a member, with the role an invitation offers them: the one way in, but for a request somebody approves.
     *
     * The offer is checked again now: whoever made it must still belong to the
     * project, with a role above the one offered. Otherwise it is void: it is
     * taken away, and refused.
     *
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    private function acceptInvitation(array $fields, string $userId): array
    {
        $project = $fields['project'];
        $nothing = self::said(404, 'invitation.not_found', 'No pending invitation for you on this project');
        $answer = $this->own($project, $nothing, static function (array $roster) use ($project, $userId, $nothing): array {
            $held = $roster['members'][$userId]['role'] ?? null;
            if ($held !== null) {
                return [null, [], self::said(200, 'operation.success', 'You are already a member of this project', ['project' => $project, 'role' => $held, 'joined' => true, 'already_member' => true])];
            }
            $waiting = $roster['invitations'][$userId] ?? null;
            if (($waiting['direction'] ?? null) !== 'invite') {
                return [null, [], $nothing];
            }
            unset($roster['invitations'][$userId]);
            if (!Roles::outranks($roster['members'][$waiting['by']]['role'] ?? '', $waiting['role'])) {
                return [$roster, [], self::said(409, 'invitation.void', 'This invitation is no longer valid (the inviter no longer holds the authority that offered it)')];
            }
            $roster['members'][$userId] = ['role' => $waiting['role']];
            return [$roster, [], self::said(200, 'operation.success', 'Invitation accepted — welcome aboard', ['project' => $project, 'role' => $waiting['role'], 'joined' => true])];
        });
        if ($answer['status'] === 200 && !isset($answer['data']['already_member'])) {
            ($this->record)('accepted_invitation', $project, $userId);
        }
        return $answer;
    }

    /**
     * Says no to an invitation: it is taken away. Whoever sent it is left no notice: they no longer see it wait.
     *
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    private function declineInvitation(array $fields, string $userId): array
    {
        $project = $fields['project'];
        $nothing = self::said(404, 'invitation.not_found', 'No pending invitation for you on this project');
        $answer = $this->own($project, $nothing, static function (array $roster) use ($project, $userId, $nothing): array {
            if (($roster['invitations'][$userId]['direction'] ?? null) !== 'invite') {
                return [null, [], $nothing];
            }
            unset($roster['invitations'][$userId]);
            return [$roster, [], self::said(200, 'operation.success', 'Invitation declined', ['project' => $project, 'declined' => true])];
        });
        if ($answer['status'] === 200) {
            ($this->record)('declined_invitation', $project, $userId);
        }
        return $answer;
    }

    /**
     * Takes the caller out of a project. Its owner can't leave: a project always has one, so it is transferred or deleted first.
     *
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    private function leaveProject(array $fields, string $userId): array
    {
        $project = $fields['project'];
        $nothing = self::said(404, 'member.not_found', 'You are not a member of this project');
        $answer = $this->own($project, $nothing, static function (array $roster) use ($project, $userId, $nothing): array {
            $held = $roster['members'][$userId]['role'] ?? null;
            if ($held === null) {
                return [null, [], $nothing];
            }
            if ($held === Roles::OWNER) {
                return self::refused(400, 'member.owner_immutable', 'The owner cannot leave the project — transfer ownership first (or delete the project)');
            }
            unset($roster['members'][$userId]);
            return [$roster, [], self::said(200, 'operation.success', 'You left the project', ['project' => $project, 'left' => true])];
        });
        if ($answer['status'] === 200) {
            ($this->record)('left_project', $project, $userId);
        }
        return $answer;
    }

    /**
     * Asks to join a project that is open to it, for the lowest role: whoever asks sets no terms, and says in their note what they hope for.
     *
     * A project that is closed and one that isn't there answer the same. What
     * the caller is told before that is theirs already: that they belong to
     * it, are invited, asked, or have a notice of a refusal or a removal
     * there, which they dismiss before they ask again. A proposal about them
     * is not: a closed project says nothing of it, and in an open one their
     * own request takes its place.
     *
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    private function requestToJoin(array $fields, string $userId): array
    {
        $project = $fields['project'];
        $note = self::note($fields['note'] ?? null);
        if ($note === null) {
            return self::noteMissing('project and note are required — a join request always carries its reason');
        }
        // Read before the roster's lock is taken: a person's side may have to finish a change of that very roster.
        $notices = $this->memberships->person($userId)['notices'][$project] ?? [];
        if (isset($notices['refused']) || isset($notices['removed'])) {
            return self::said(409, 'request.notice_pending', 'A notice for this project still waits for you — dismiss it before you ask again');
        }
        $closed = self::said(404, 'join.unavailable', 'This project does not accept join requests');
        return $this->own($project, $closed, function (array $roster) use ($project, $note, $userId, $closed): array {
            if (isset($roster['members'][$userId])) {
                return self::refused(409, 'member.already_exists', 'You are already a member of this project');
            }
            $waiting = $roster['invitations'][$userId] ?? null;
            if (($waiting['direction'] ?? null) === 'invite') {
                return self::refused(409, 'invitation.already_pending', 'You already have a pending invitation for this project — accept or decline it instead');
            }
            if (($waiting['by'] ?? null) === $userId) {
                return self::refused(409, 'request.already_pending', 'You already have a pending join request for this project — withdraw it to re-ask');
            }
            if (($roster['join_policy'] ?? 'closed') !== 'open') {
                return [null, [], $closed];
            }
            if (!($this->isAccount)($userId)) {
                // Deleted since the request was recognized: nothing is left for somebody who is nobody.
                return self::refused(404, 'user.not_found', 'Your account no longer exists');
            }
            $today = $this->today();
            $roster['invitations'][$userId] = ['role' => Roles::lowest(), 'direction' => 'request', 'by' => $userId, 'at' => $today, 'note' => $note];
            return [$roster, [], self::said(201, 'resource.created', 'Join request sent — somebody who manages the project\'s members will answer it', ['project' => $project, 'role' => Roles::lowest(), 'requested' => true, 'at' => $today])];
        });
    }

    /**
     * Takes back what the caller asked for: their own request to join or, with a user id, their proposal of that person. Nobody is left a notice.
     *
     * Somebody proposed by another who tries it is answered as if nothing were there: they were told of no proposal.
     *
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    private function withdrawRequest(array $fields, string $userId): array
    {
        $project = $fields['project'];
        $target = $fields['user_id'] ?? $userId;
        $nothing = self::said(404, 'request.not_found', 'No join request of yours on this project');
        return $this->own($project, $nothing, static function (array $roster) use ($project, $target, $userId, $nothing): array {
            $waiting = $roster['invitations'][$target] ?? null;
            if (($waiting['direction'] ?? null) !== 'request' || $waiting['by'] !== $userId) {
                return [null, [], $nothing];
            }
            unset($roster['invitations'][$target]);
            return [$roster, [], self::said(200, 'operation.success', 'Join request withdrawn', ['project' => $project, 'user_id' => $target, 'withdrawn' => true])];
        });
    }

    /**
     * Takes away notices of the caller's about a project: the one of the kind named or, with none named, every one. Where they stand in the project never moves.
     *
     * Of refused proposals there is a notice for each person proposed, so one
     * is named with that person's id: without it, a notice the caller has not
     * seen yet could go with the one they read.
     *
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    private function dismissNotice(array $fields, string $userId): array
    {
        $project = $fields['project'];
        $kind = ($fields['notice'] ?? '') === '' ? null : $fields['notice'];
        $proposed = $fields['user_id'] ?? null;
        $kinds = [...Memberships::OUTSIDE, Memberships::APPROVED, Memberships::ROLE_CHANGED, Memberships::PROPOSAL_REFUSED];
        if ($kind !== null && !in_array($kind, $kinds, true)) {
            return self::said(400, 'validation.invalid_format', 'notice must be one of: ' . implode(', ', $kinds), errors: [self::error('notice', 'validation.invalid_value', 'Unknown notice')]);
        }
        if ($kind === Memberships::PROPOSAL_REFUSED && $proposed === null) {
            return self::said(400, 'validation.missing_field', 'user_id is required with this notice: whose proposal was refused', errors: [self::error('user_id', 'validation.required', 'Required field')]);
        }
        if ($kind !== Memberships::PROPOSAL_REFUSED && $proposed !== null) {
            return self::said(400, 'validation.invalid_format', 'user_id goes with the notice ' . Memberships::PROPOSAL_REFUSED . ' alone', errors: [self::error('user_id', 'validation.invalid_value', 'Not taken with this notice')]);
        }
        $key = $proposed === null ? $kind : Memberships::refusedProposal($proposed);
        return $this->memberships->mine($userId, static function (array $person) use ($project, $key): array {
            $held = $person['notices'][$project] ?? null;
            if (!is_array($held)) {
                $status = $person['projects'][$project]['status'] ?? null;
                return [null, $status === null
                    ? self::said(404, 'notice.not_found', 'No notice for this project')
                    : self::said(400, 'notice.not_dismissable', 'Only a notice can be dismissed — end a membership by leaving the project, and a pending invitation by declining it', ['status' => $status])];
            }
            $gone = $key === null ? $held : array_intersect_key($held, [$key => true]);
            if ($gone === []) {
                return [null, self::said(404, 'notice.not_found', 'No notice for this project')];
            }
            $person['notices'][$project] = array_diff_key($held, $gone);
            if ($person['notices'][$project] === []) {
                unset($person['notices'][$project]);
            }
            $kinds = array_map(static fn (int|string $key): string => Memberships::proposedIn((string) $key) === null ? (string) $key : Memberships::PROPOSAL_REFUSED, array_keys($gone));
            return [$person, self::said(200, 'operation.success', 'Notice dismissed', ['project' => $project, 'dismissed' => true, 'notices' => array_values(array_unique($kinds))])];
        });
    }

    // ---- What a person's own side shares --------------------------------------------------------------------------------------

    /**
     * Makes a person's own change of a project's roster, and answers them the same nothing for a project that isn't there, for one whose roster is wrong and for one that holds nothing of theirs: so that nobody learns here which ids are projects.
     *
     * @param array<string, mixed> $nothing the answer
     * @param Closure(array<string, mixed>): array{0: ?array<string, mixed>, 1: array<array-key, array<string, array<string, mixed>|null>>, 2: array<string, mixed>} $rules
     * @return array<string, mixed>
     */
    private function own(string $project, array $nothing, Closure $rules): array
    {
        try {
            return $this->memberships->change($project, $rules);
        } catch (MembershipsFault $fault) {
            if ($fault->kind !== MembershipsFault::MISSING && $fault->kind !== MembershipsFault::WRONG) {
                throw $fault;
            }
            return $nothing;
        }
    }

    /**
     * Returns the projects a person belongs to, by id, each with the role their request counts with there.
     *
     * @return array<string, string>
     */
    private function belongsTo(string $userId): array
    {
        $projects = [];
        $standing = $this->memberships->person($userId)['projects'];
        foreach ($this->memberships->belongsTo($userId) as $project) {
            $role = ($this->counted)($userId, $project, $standing[$project]['role'] ?? null);
            if ($role !== null) {
                $projects[$project] = $role;
            }
        }
        return $projects;
    }

    /**
     * Returns who waits in a project, by user id; nobody for one that has no roster, or whose roster is wrong.
     *
     * @return array<array-key, array<string, mixed>>
     */
    private function waitingIn(string $project): array
    {
        try {
            return $this->memberships->roster($project)['invitations'] ?? [];
        } catch (MembershipsFault) {
            return [];
        }
    }

    /**
     * Returns the notices that wait for a person, as rows, the people they name by their ids alone; one edited by hand into something that can't be shown is left out.
     *
     * @param array<string, mixed> $person
     * @return list<array<string, mixed>>
     */
    private static function noticesOf(array $person): array
    {
        $rows = [];
        foreach ($person['notices'] as $project => $held) {
            $project = (string) $project;
            $held = array_filter(is_array($held) ? $held : [], is_array(...));
            foreach (Memberships::OUTSIDE as $kind) {
                if (isset($held[$kind])) {
                    $name = $held[$kind]['name'] ?? null;
                    $rows[] = ['project' => $project, 'project_name' => is_string($name) ? $name : $project, 'status' => $kind, 'at' => $held[$kind]['at'] ?? null] + self::noted($held[$kind]['note'] ?? null);
                }
            }
            $approved = $held[Memberships::APPROVED] ?? null;
            if ($approved !== null) {
                $rows[] = ['project' => $project, 'status' => Memberships::APPROVED, 'role' => $approved['role'] ?? null, 'at' => $approved['at'] ?? null];
            }
            ['from' => $from, 'to' => $to, 'by' => $by, 'at' => $at] = ($held[Memberships::ROLE_CHANGED] ?? []) + ['from' => null, 'to' => null, 'by' => null, 'at' => null];
            if (is_string($from) && is_string($to) && is_string($by) && is_string($at) && Roles::rank($from) > 0 && Roles::rank($to) > 0) {
                $rows[] = ['project' => $project, 'status' => Memberships::ROLE_CHANGED, 'from' => $from, 'to' => $to, 'by' => $by, 'at' => $at];
            }
            foreach ($held as $key => $refused) {
                $proposed = Memberships::proposedIn((string) $key);
                if ($proposed !== null) {
                    $rows[] = ['project' => $project, 'status' => Memberships::PROPOSAL_REFUSED, 'user' => $proposed, 'at' => $refused['at'] ?? null] + self::noted($refused['note'] ?? null);
                }
            }
        }
        return $rows;
    }

    /**
     * Returns rows with the user ids some of their members hold replaced by the person each is.
     *
     * @param list<array<string, mixed>> $rows
     * @param list<string> $members
     * @param array<array-key, string> $names
     * @return list<array<string, mixed>>
     */
    private static function withPeople(array $rows, array $members, array $names): array
    {
        foreach ($rows as $index => $row) {
            foreach ($members as $member) {
                if (isset($row[$member])) {
                    $rows[$index][$member] = self::person($row[$member], $names);
                }
            }
        }
        return $rows;
    }

    /**
     * Returns the answer of a command that lists: each list cut to the page asked for, then what is said of the whole lists.
     *
     * @param array<string, mixed> $fields
     * @param array<string, list<array<string, mixed>>> $lists
     * @param array<string, mixed> $whole
     * @return array<string, mixed>
     */
    private static function paged(array $fields, string $message, array $lists, array $whole): array
    {
        return self::limitRefused($fields) ?? self::said(200, 'operation.success', $message, array_map(static fn (array $rows): array => self::page($fields, $rows), $lists) + $whole);
    }

    // ---- What the rules share -------------------------------------------------------------------------------------------------

    /**
     * Returns the refusal of a page no row can be in, or null for any other.
     *
     * @param array<string, mixed> $fields
     * @return array<string, mixed>|null
     */
    private static function limitRefused(array $fields): ?array
    {
        return ($fields['limit'] ?? 1) >= 1 ? null
            : self::said(400, 'validation.invalid_format', 'limit must be at least 1', errors: [self::error('limit', 'validation.invalid_value', 'Must be at least 1')]);
    }

    /**
     * Returns the rows of the page asked for: all of them when none is.
     *
     * @param array<string, mixed> $fields
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private static function page(array $fields, array $rows): array
    {
        return array_slice($rows, $fields['start'] ?? 0, $fields['limit'] ?? null);
    }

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
