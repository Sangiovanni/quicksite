<?php
/**
 * What a person does about their agents at the account door, and how an agent
 * comes to its token: what may be chosen for one, the steps of its connection,
 * and what each leaves in the installation's journal.
 */

declare(strict_types=1);

namespace QuickSite\UserExamples;

use Closure;
use QuickSite\Schema;
use QuickSite\UserRecognition;
use QuickSite\UserRequest;
use RuntimeException;

/**
 * The work of the ten operations about agents, the programs a person lets call for them: each checks what was chosen, asks the store for one change (AgentTokens), writes its line in the installation's journal, and answers its result or a refusal, `{"refused": "<word>"}`, never an exception.
 *
 * A CONNECTION HAS TWO SIDES, and no token passes through the person's:
 *
 *   1. create()    the person says what the agent may do, and is answered a
 *                  connection code, once, to give to their program
 *   2. connect()   the program, with no credential, sends the code: it is
 *                  answered a number, which it tells the person, and a value,
 *                  `request`, that proves afterwards that it is the one that asked
 *   3. confirm()   the person reads the same number in their list, and says yes
 *                  to that request and to no other
 *   4. connect()   the program comes back with the code and `request`: its token
 *                  is made then, and answered this once
 *
 * The person compares, and the store holds the rest: a code works once, so
 * whoever comes second with it is refused, and the person is told; nobody without
 * `request` is given the token; and there is no token before step 4.
 *
 * A program that is not the one waited for is told one thing, whatever is
 * wrong with its code: used, run out, taken back, an account gone, or never
 * made. Only what the code itself shows, that it was copied wrongly, is said
 * apart.
 *
 * What an agent has spent is the engine's count, and is in no answer here.
 */
final class AgentOperations
{
    /** The seconds a program is told to wait before it asks again whether its person has answered. */
    private const ASK_AGAIN = 5;

    /** What a person did about an agent, or a program about its connection, in the installation's journal. */
    private const EVENT = 'agent.changed';

    /**
     * @param AgentTokens $tokens the store: every change of an agent, whole, and what lives
     * @param Closure(string): list<string> $projects the ids of the projects that are a person's now
     * @param Closure(string, array<string, mixed>, ?string): void $trail writes an event in the installation's journal: its name, its detail, and the account's user id
     * @param Closure(): int $clock the time now, in whole seconds since 1970-01-01 UTC
     * @param (Closure(string): bool)|null $changesNothing tells whether a role lets an agent change nothing: without it the list doesn't say which do
     * @param (Closure(string, string): void)|null $takenBack is told, by its person's user id and its own id, of an agent whose token is dead: one that goes on, before it is given a new code, and one its person has ended. Nobody by default
     */
    public function __construct(
        private readonly AgentTokens $tokens,
        private readonly Closure $projects,
        private readonly Closure $trail,
        private readonly Closure $clock,
        private readonly ?Closure $changesNothing = null,
        private readonly ?Closure $takenBack = null,
    ) {
    }

    /**
     * Returns the roles an agent may be given, the lowest first: every one but the owner's.
     *
     * @return list<string>
     */
    public static function roles(): array
    {
        return array_values(array_filter(Roles::NAMES, static fn (string $role): bool => $role !== Roles::OWNER));
    }

    /**
     * Returns a person's agents as they are now, the most recently made first, how many live or wait, what their form starts from, and what the installation allows.
     *
     * Every time is in seconds since 1970, and `now` is this answer's, so that
     * whoever reads the list counts what is left of each with no clock of its
     * own. An address says whether it is the one this very request comes from, as
     * the limits of a sign-in tell one: an IPv6 address by its first 64 bits.
     * `ranks` has a number for each role, a role doing no more than one of a
     * higher number, and `reads_only` the roles that let an agent change nothing.
     *
     * @return array{now: int, agents: list<array<string, mixed>>, count: int, defaults: array{idle_minutes: int, changes: int}, allows: array<string, mixed>}
     */
    public function listed(string $userId, #[\SensitiveParameter] UserRequest $request): array
    {
        $agents = $this->tokens->of($userId);
        $allows = $this->tokens->allows();
        try {
            $theirs = $agents === [] ? [] : ($this->projects)($userId);
        } catch (RuntimeException) {
            // Said in PHP's error log by whoever keeps them: the agents are listed, and ended, all the same.
            $theirs = null;
        }
        return [
            'now' => ($this->clock)(),
            'agents' => array_map(static fn (array $agent): array => self::row($agent, $request->ip, $theirs), $agents),
            'count' => count(array_filter($agents, static fn (array $agent): bool => $agent['state'] !== 'ended')),
            'defaults' => $this->tokens->defaults($userId),
            'allows' => [
                'agents' => $allows['each'],
                'roles' => self::roles(),
                'idle_minutes' => $allows['idle_minutes'],
                'changes' => $allows['changes_most'],
                'last_end_hours' => $allows['last_end_hours'],
                'connect_minutes' => $allows['connect_minutes'],
                'projects' => AgentTokens::PROJECTS_MOST,
                'ranks' => array_combine(self::roles(), array_map(Roles::rank(...), self::roles())),
            ] + ($this->changesNothing === null ? [] : ['reads_only' => array_values(array_filter(self::roles(), $this->changesNothing))]),
        ];
    }

    /**
     * Makes an agent of a person's and answers its connection code, once, with the list; or a refusal: `agent_choices`, with what is wrong of each field; `project_not_yours`; `agents_full`; `gone` when their account went meanwhile.
     *
     * No token is made: the code is what the person gives their program.
     *
     * @param list<string> $projects
     * @return array<string, mixed>
     */
    public function create(string $userId, string $name, string $role, array $projects, int $idleMinutes, int $changes, bool $sameAddress, #[\SensitiveParameter] UserRequest $request): array
    {
        $allows = $this->tokens->allows();
        $name = self::name($name);
        $wrong = array_filter([
            'name' => $name === null ? 'A name holds 1 to ' . UserRecognition::AGENT['properties']['name']['maxLength'] . ' characters, and no control character.' : null,
            'role' => in_array($role, self::roles(), true) ? null : 'This field is one of the roles an agent may be given: ' . implode(', ', self::roles()) . '.',
            'idle_minutes' => self::idleWrong($idleMinutes, $allows),
            'changes' => self::changesWrong($changes, $allows),
        ]);
        if ($name === null || $wrong !== []) {
            return ['refused' => 'agent_choices', 'wrong' => $wrong];
        }
        $projects = array_values(array_unique($projects));
        if (array_diff($projects, ($this->projects)($userId)) !== []) {
            return ['refused' => 'project_not_yours'];
        }
        $made = $this->tokens->link($userId, ['name' => $name, 'role' => $role, 'projects' => $projects, 'idle_minutes' => $idleMinutes, 'budget' => $changes, 'same_address' => $sameAddress]);
        return $this->coded($made, 'linked', $userId, $request);
    }

    /**
     * Gives an agent of a person's a new connection code, whatever has become of it, and answers it as create() does; or a refusal: `agent_unknown`, `agents_full` when it had ended and there is no place left, `gone`.
     *
     * What it was given stays, and so do its id and what it has spent: it goes on
     * as the same one, and its token is dead from this moment. So is what that
     * token had opened elsewhere, a page of a project: under the same id it would
     * open again with the next one.
     *
     * @return array<string, mixed>
     */
    public function reconnect(string $userId, string $agent, #[\SensitiveParameter] UserRequest $request): array
    {
        $made = $this->tokens->relink($userId, $agent);
        if ($this->takenBack !== null && isset($made['code'])) {
            ($this->takenBack)($userId, $agent);
        }
        return $this->coded($made, 'relinked', $userId, $request);
    }

    /**
     * Answers a program that comes with a connection code: a number and `request` the first time; then, with `request`, that its person has not answered yet, or its token, once; or a refusal.
     *
     * The refusals: `agent_code_miscopied`, said from what was sent alone;
     * `agent_code_spent`, the one word for a code nothing waits under, and for a
     * second program that comes with one already used; `agent_refused`, to the
     * program its person said no to.
     *
     * @return array{number: string, request?: string, ends_in: int, retry_after: int}|array{token: string, agent: array{id: string, name: string}, ends_in: int}|array{refused: string, field?: string}
     */
    public function connect(#[\SensitiveParameter] string $code, #[\SensitiveParameter] ?string $proof, #[\SensitiveParameter] UserRequest $request): array
    {
        $result = $proof === null ? $this->tokens->ask($code, $request) : $this->tokens->fetch($code, $proof, $request);
        if (isset($result['noted'])) {
            $this->said('second_asker', $result['noted']['id'], $result['noted']['user_id']);
        }
        if (isset($result['refused'])) {
            return match ($result['refused']) {
                // Of a code that comes alone, nothing else can be wrong.
                'miscopied' => ['refused' => 'agent_code_miscopied', 'field' => $result['field'] ?? 'code'],
                'refused' => ['refused' => 'agent_refused'],
                default => ['refused' => 'agent_code_spent'],
            };
        }
        if (isset($result['token'])) {
            $this->said('connected', $result['id'], $result['user_id']);
            return ['token' => $result['token'], 'agent' => ['id' => $result['id'], 'name' => $result['name']], 'ends_in' => $this->left(min($result['last_end'], ($this->clock)() + $result['idle_minutes'] * 60))];
        }
        if (!isset($result['waits'])) {
            $this->said('asked', $result['id'], $result['user_id']);
        }
        return ['number' => $result['number']] + (isset($result['request']) ? ['request' => $result['request']] : []) + ['ends_in' => $this->left($result['until']), 'retry_after' => self::ASK_AGAIN];
    }

    /**
     * Confirms the request whose number a person read, and answers the list; or a refusal: `agent_unknown`; `agent_request_changed`, nothing confirmed, with the list as it is now, when that number is no longer the one of a request that waits.
     *
     * The number that comes with the click is what makes it the request they
     * looked at, and never one that took its place. The same click twice is
     * confirmed once.
     *
     * @return array<string, mixed>
     */
    public function confirm(string $userId, string $agent, #[\SensitiveParameter] string $number, #[\SensitiveParameter] UserRequest $request): array
    {
        if ($this->tokens->confirm($userId, $agent, $number)) {
            $this->said('confirmed', $agent, $userId);
            return $this->listed($userId, $request);
        }
        $held = $this->held($userId, $agent);
        if ($held === null) {
            return ['refused' => 'agent_unknown'];
        }
        $list = $this->listed($userId, $request);
        return $held['state'] === 'confirmed' && hash_equals($held['asked']['number'] ?? '', $number) ? $list : ['refused' => 'agent_request_changed', 'detail' => $list];
    }

    /**
     * Refuses the request of an agent's program, or takes back a code nobody has come with, and answers the list; or `agent_unknown`. Once it has answered, no token of that agent lives: one its program fetched just before ends too.
     *
     * @return array<string, mixed>
     */
    public function refuse(string $userId, string $agent, #[\SensitiveParameter] UserRequest $request): array
    {
        return $this->done($this->over($this->tokens->refuse($userId, $agent), $userId, $agent), 'refused', $userId, $agent, $request);
    }

    /**
     * Ends an agent of a person's, whatever its state, and answers the list; or `agent_unknown`. Asked again it changes nothing, and answers the same.
     *
     * @return array<string, mixed>
     */
    public function end(string $userId, string $agent, #[\SensitiveParameter] UserRequest $request): array
    {
        return $this->done($this->over($this->tokens->end($userId, $agent, 'person'), $userId, $agent), 'disconnected', $userId, $agent, $request);
    }

    /**
     * Takes an agent of a person's that has ended out of their list, and answers the list; or a refusal: `agent_unknown`; `agent_not_ended`, with the list as it is now, for one that lives or waits, which it leaves as it is.
     *
     * What it did stays where it is written, with its name: the history of each
     * project it worked in, the journal. So does what the engine counted under
     * its id, which no other agent is given.
     *
     * @return array<string, mixed>
     */
    public function remove(string $userId, string $agent, #[\SensitiveParameter] UserRequest $request): array
    {
        $kept = $this->tokens->remove($userId, $agent);
        if ($kept === 'unknown') {
            return ['refused' => 'agent_unknown'];
        }
        if ($kept === null) {
            $this->said('removed', $agent, $userId);
        }
        $list = $this->listed($userId, $request);
        return $kept === null ? $list : ['refused' => 'agent_not_ended', 'detail' => $list];
    }

    /**
     * Sets how many changes an agent may make in all, true from its next request, and answers the list; or `agent_choices` for a figure the installation doesn't allow, or `agent_unknown`.
     *
     * @return array<string, mixed>
     */
    public function setChanges(string $userId, string $agent, int $changes, #[\SensitiveParameter] UserRequest $request): array
    {
        $wrong = self::changesWrong($changes, $this->tokens->allows());
        return $wrong === null
            ? $this->done($this->tokens->setBudget($userId, $agent, $changes), 'budget_changed', $userId, $agent, $request, ['changes' => $changes])
            : ['refused' => 'agent_choices', 'wrong' => ['changes' => $wrong]];
    }

    /**
     * Keeps what a person's form starts from, and answers the list; or `agent_choices` for a figure the installation doesn't allow, or `gone` when their account went meanwhile. No agent they have already moves by it.
     *
     * @return array<string, mixed>
     */
    public function setDefaults(string $userId, int $idleMinutes, int $changes, #[\SensitiveParameter] UserRequest $request): array
    {
        $allows = $this->tokens->allows();
        $wrong = array_filter(['idle_minutes' => self::idleWrong($idleMinutes, $allows), 'changes' => self::changesWrong($changes, $allows)]);
        if ($wrong !== []) {
            return ['refused' => 'agent_choices', 'wrong' => $wrong];
        }
        return $this->tokens->setDefaults($userId, $idleMinutes, $changes) ? $this->listed($userId, $request) : ['refused' => 'gone'];
    }

    /**
     * Returns what a new connection code is answered with: the agent's id, the code, the seconds it waits, and the list; or the refusal.
     *
     * @param array{id: string, code: string, until: int}|array{refused: string} $made
     * @return array<string, mixed>
     */
    private function coded(#[\SensitiveParameter] array $made, string $action, string $userId, #[\SensitiveParameter] UserRequest $request): array
    {
        if (isset($made['refused'])) {
            return match ($made['refused']) {
                'full' => ['refused' => 'agents_full', 'detail' => ['max' => $this->tokens->allows()['each']]],
                'unknown' => ['refused' => 'agent_unknown'],
                default => ['refused' => 'gone'],
            };
        }
        $this->said($action, $made['id'], $userId);
        return ['id' => $made['id'], 'code' => $made['code'], 'ends_in' => $this->left($made['until'])] + $this->listed($userId, $request);
    }

    /**
     * Tells of an agent its person has just ended, and returns whether it was.
     */
    private function over(bool $ended, string $userId, string $agent): bool
    {
        if ($ended && $this->takenBack !== null) {
            ($this->takenBack)($userId, $agent);
        }
        return $ended;
    }

    /**
     * Returns the list once something was asked of an agent, the journal's line written when it changed it; or `agent_unknown`.
     *
     * @param array<string, mixed> $more what the line says beside
     * @return array<string, mixed>
     */
    private function done(bool $changed, string $action, string $userId, string $agent, #[\SensitiveParameter] UserRequest $request, array $more = []): array
    {
        if ($changed) {
            $this->said($action, $agent, $userId, $more);
        } elseif ($this->held($userId, $agent) === null) {
            return ['refused' => 'agent_unknown'];
        }
        return $this->listed($userId, $request);
    }

    /**
     * Returns an agent of a person's by its id, or null when none of theirs has it: whether somebody else's does is never said.
     *
     * @return array<string, mixed>|null
     */
    private function held(string $userId, string $agent): ?array
    {
        foreach ($this->tokens->of($userId) as $held) {
            if ($held['id'] === $agent) {
                return $held;
            }
        }
        return null;
    }

    /**
     * Writes what was done in the installation's journal: the agent by its id alone, and nothing that opens anything.
     *
     * @param array<string, mixed> $more
     */
    private function said(string $action, string $agent, string $userId, array $more = []): void
    {
        ($this->trail)(self::EVENT, ['action' => $action, 'agent' => $agent] + $more, $userId);
    }

    /**
     * Returns the seconds left before something that lives up to a time, that second included, has ended: a request that comes so many seconds later finds it over, as Sessions::endsIn() counts them.
     */
    private function left(int $until): int
    {
        return max(0, $until - ($this->clock)()) + 1;
    }

    /**
     * Returns an agent as the list answers it.
     *
     * @param array<string, mixed> $agent as AgentTokens::of() returns one
     * @param string $mine the address the request that lists them comes from
     * @param list<string>|null $theirs the projects that are its person's now, or null when they can't be read: `reaches` is what is left of its own among them, the ones they left and the ones deleted taken out, and null then
     * @return array<string, mixed>
     */
    private static function row(array $agent, string $mine, ?array $theirs): array
    {
        $place = static fn (string $address): array => ['address' => $address, 'yours' => AgentTokens::sameAddress($address, $mine)];
        // What came from an address at a time: the address said as $place says one.
        $came = static fn (?array $what): ?array => $what === null ? null : array_replace($what, ['from' => $place($what['from'])]);
        $connected = $came($agent['connected']);
        if ($connected !== null) {
            $connected = array_replace($connected, ['last_from' => $place($connected['last_from']), 'elsewhere' => $came($connected['elsewhere'])]);
        }
        return [
            'id' => $agent['id'],
            'name' => $agent['name'],
            'role' => $agent['role'],
            'projects' => $agent['projects'],
            'reaches' => $theirs === null ? null : array_values(array_intersect($agent['projects'], $theirs)),
            'idle_minutes' => $agent['idle_minutes'],
            'changes' => $agent['budget'],
            'same_address' => $agent['same_address'],
            'made_at' => $agent['made_at'],
            'state' => $agent['state'],
            'until' => $agent['until'],
            'asked' => $came($agent['asked']),
            'second' => $came($agent['second']),
            'connected' => $connected,
            'ended' => $agent['ended'],
        ];
    }

    /**
     * Returns an agent's name as it is kept, the white space typed around it dropped; null when what is left is not one of the contract's shape.
     */
    private static function name(string $typed): ?string
    {
        static $shape = null;
        $shape ??= new Schema(UserRecognition::AGENT['properties']['name'], 'an agent\'s name');
        $name = (string) preg_replace('/^[\p{Z}\s]+|[\p{Z}\s]+\z/u', '', $typed);
        return $shape->check($name) === [] ? $name : null;
    }

    /**
     * Returns what is wrong of a time without a request after which an agent ends, or null: it is one of those the installation offers.
     *
     * @param array{idle_minutes: list<int>} $allows
     */
    private static function idleWrong(int $minutes, array $allows): ?string
    {
        return in_array($minutes, $allows['idle_minutes'], true) ? null : 'This field is one of the times offered here, in minutes: ' . implode(', ', $allows['idle_minutes']) . '.';
    }

    /**
     * Returns what is wrong of a number of changes, or null: a whole number up to the installation's most, 0 for an agent that only reads.
     *
     * @param array{changes_most: int} $allows
     */
    private static function changesWrong(int $changes, array $allows): ?string
    {
        return $changes >= 0 && $changes <= $allows['changes_most'] ? null : 'This field is a whole number from 0 to ' . $allows['changes_most'] . '.';
    }
}
