<?php
/**
 * The example's agents: the programs a person lets call for them, each with a
 * token of its own, one file a person, their one reader and their one writer.
 */

declare(strict_types=1);

namespace QuickSite\UserExamples;

use Closure;
use QuickSite\Schema;
use QuickSite\UserAccess;
use QuickSite\UserAgentAccess;
use QuickSite\UserRecognition;
use QuickSite\UserRequest;
use RuntimeException;

/**
 * Keeps, for each account, the agents its person connected: what each was given, the connection under way, the digest of its token, the end of each.
 *
 * A TOKEN IS NEVER HANDED TO THE PERSON. They make a connection code (link()),
 * and give it to a program of theirs. The program comes with it (ask()) and is
 * answered a number and a value that proves it is the same one later on. The
 * person confirms the request that has that number (confirm()), or refuses it.
 * The program comes back with both values (fetch()): its token is drawn then,
 * answered that once, and kept nowhere. Each step waits for the next one for a
 * few minutes, a setting; the code is good for one asker alone.
 *
 * NO VALUE RESTS HERE. A token, a code and what proves the asker are kept as
 * the SHA-256 of the whole value, each drawn from 16 random bytes: whoever
 * reads the file, or a backup of it, can present none of them. Each ends with
 * a check, the first six characters of the SHA-256 of what stands before, so
 * that one copied wrongly is told from one that is dead.
 *
 * WHAT ENDS A TOKEN, each at once: no request for as long as its person chose;
 * its last end, whatever its use, a setting; its person; itself; a password
 * changed or a sign-out everywhere, by the account's generation, as a session;
 * a new code made for it. Neither time is ever longer than a session's own. An
 * end is written the first time somebody sees it, and the token's digest goes
 * with it: a clock set back afterwards brings nothing back. An agent that has ended is
 * kept thirty days, fifty at most, so that its person can read when and
 * how, and connect it again under the same id, unless they take it out before
 * (remove()).
 *
 * Each file is `<data folder>/agents/<the first 16 characters of the SHA-256
 * of its person's user id>.json`: the characters a token carries, so that its
 * file is found with no look at the folder. A person who never connected an
 * agent, nor kept a default, has none. One lock serves them all. Every change reads the file again
 * under it, and looks again that the account is there: an agent is never made
 * for an account being deleted. A read takes no lock: a write replaces the
 * file whole.
 */
final class AgentTokens
{
    /** The folder of the files, in the example's data folder. */
    public const FOLDER = 'agents';

    /** How many characters an agent's name holds at most: the contract's own bound. */
    public const NAME_MOST = 64;

    /** How many projects one agent may be given: far more than anybody hands to one program, and a bound to what a request can write. */
    public const PROJECTS_MOST = 50;

    /** How many agents that have ended are kept for one person, the last to end first: a bound to what their file can hold. */
    public const ENDED_MOST = 50;

    /** How long one that has ended is kept, in seconds: thirty days. */
    public const ENDED_KEPT = 30 * 86400;

    /** What a connection code begins with, and what the value that proves the same asker does. A token begins with UserAgentAccess::AGENT_TOKEN_MARK. */
    private const CODE_MARK = 'qsc_';

    private const REQUEST_MARK = 'qsr_';

    /** How many characters of the SHA-256 of a person's user id name their file, and stand in a token and in a code. */
    private const PERSON = 16;

    /** How many random bytes a value holds, written in hexadecimal, twice as many characters. */
    private const BYTES = 16;

    /** How many characters are kept of what a program says it is. */
    private const SAYS_MOST = 120;

    /** The lock file, next to the folder. */
    private const LOCK = 'agents.lock';

    private const TIME = ['type' => 'integer', 'minimum' => 0];

    private const DIGEST = ['type' => 'string', 'pattern' => '^[0-9a-f]{64}\z'];

    /** An address as the web server gave it: information, never a name for anybody. */
    private const ADDRESS = ['type' => 'string', 'maxLength' => 64];

    /** A coming: when, and from which address. */
    private const COMING = [
        'type' => ['object', 'null'],
        'required' => ['at', 'from'],
        'properties' => ['at' => self::TIME, 'from' => self::ADDRESS],
        'additionalProperties' => false,
    ];

    /**
     * The shape of a person's file.
     *
     * `defaults` is what their form starts from, when they kept some. Of an
     * agent, `code` is the last connection code made for it: when the step under
     * way runs out, who asked with it, and `second`, the first of anybody else
     * who came with it, whose coming is told to the person however late, until a
     * new code is made. `token`
     * is null until the first one is fetched; its digest is null once it ended.
     */
    public const SHAPE = [
        'type' => 'object',
        'required' => ['user_id', 'defaults', 'agents'],
        'properties' => [
            'user_id' => UserRecognition::USER_ID,
            'defaults' => [
                'type' => ['object', 'null'],
                'required' => ['idle_minutes', 'changes'],
                'properties' => ['idle_minutes' => ['type' => 'integer', 'minimum' => 1], 'changes' => ['type' => 'integer', 'minimum' => 0]],
                'additionalProperties' => false,
            ],
            'agents' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'required' => ['id', 'name', 'role', 'projects', 'idle_minutes', 'budget', 'same_address', 'made_at', 'generation', 'code', 'token', 'ended'],
                    'properties' => [
                        'id' => ['type' => 'string', 'pattern' => '^agt_[0-9a-f]{16}\z'],
                        'name' => UserRecognition::AGENT['properties']['name'],
                        'role' => ['type' => 'string', 'pattern' => '^[a-z]+\z'],
                        'projects' => ['type' => 'array', 'items' => UserAccess::PROJECT],
                        'idle_minutes' => ['type' => 'integer', 'minimum' => 1],
                        'budget' => ['type' => 'integer', 'minimum' => 0],
                        'same_address' => ['type' => 'boolean'],
                        'made_at' => self::TIME,
                        'generation' => ['type' => 'integer', 'minimum' => 0],
                        'code' => [
                            'type' => 'object',
                            'required' => ['digest', 'until', 'asked', 'second'],
                            'properties' => [
                                'digest' => self::DIGEST,
                                'until' => self::TIME,
                                'asked' => [
                                    'type' => ['object', 'null'],
                                    'required' => ['at', 'from', 'says', 'number', 'request', 'confirmed_at'],
                                    'properties' => [
                                        'at' => self::TIME,
                                        'from' => self::ADDRESS,
                                        'says' => ['type' => ['string', 'null'], 'maxLength' => self::SAYS_MOST],
                                        'number' => ['type' => 'string', 'pattern' => '^[0-9]{6}\z'],
                                        'request' => self::DIGEST,
                                        'confirmed_at' => ['type' => ['integer', 'null'], 'minimum' => 0],
                                    ],
                                    'additionalProperties' => false,
                                ],
                                'second' => self::COMING,
                            ],
                            'additionalProperties' => false,
                        ],
                        'token' => [
                            'type' => ['object', 'null'],
                            'required' => ['digest', 'at', 'from', 'until', 'last_used_at', 'last_from', 'elsewhere'],
                            'properties' => [
                                'digest' => ['type' => ['string', 'null'], 'pattern' => self::DIGEST['pattern']],
                                'at' => self::TIME,
                                'from' => self::ADDRESS,
                                'until' => self::TIME,
                                'last_used_at' => self::TIME,
                                'last_from' => self::ADDRESS,
                                'elsewhere' => self::COMING,
                            ],
                            'additionalProperties' => false,
                        ],
                        'ended' => [
                            'type' => ['object', 'null'],
                            'required' => ['at', 'by'],
                            'properties' => [
                                'at' => self::TIME,
                                'by' => ['type' => 'string', 'pattern' => '^(unused|last_end|person|itself|signed_out|refused|no_request|no_answer|not_fetched)\z'],
                            ],
                            'additionalProperties' => false,
                        ],
                    ],
                    'additionalProperties' => false,
                ],
            ],
        ],
        'additionalProperties' => false,
    ];

    private ?Schema $shape = null;

    /** The digest of the token recognized in this request, by its person's and its agent's id: given() answers for that very token. */
    private array $recognized = [];

    /**
     * @param string $folder the example's data folder
     * @param Closure(): int $clock the time now, in whole seconds since 1970-01-01 UTC
     * @param Closure(): array<string, mixed> $settings the example's settings, checked (Settings::read())
     * @param Closure(string, bool): (array{generation: int, active: bool}|null) $account an account's generation and whether it is active, or null when no account has the id: from what the request read already, or with true from the accounts read again
     * @param (Closure(string, string, string, int): void)|null $ended is told of an end nobody asked for, once it is first seen: the person's user id, the agent's id, how it ended and when. Nobody by default
     */
    public function __construct(
        private readonly string $folder,
        private readonly Closure $clock,
        private readonly Closure $settings,
        private readonly Closure $account,
        private readonly ?Closure $ended = null,
    ) {
    }

    /**
     * Returns what the installation allows, each figure as it counts: neither time ever longer than a session's own, and the figures chosen for a person who kept none among those they may choose.
     *
     * @return array{each: int, connect_minutes: int, idle_minutes: non-empty-list<int>, idle_minutes_chosen: int, changes_chosen: int, changes_most: int, last_end_hours: int}
     */
    public function allows(): array
    {
        $settings = ($this->settings)();
        $session = $settings['session_idle_minutes'];
        $times = array_values(array_unique(array_map(static fn (int $minutes): int => min($minutes, $session), $settings['agent_idle_minutes'])));
        sort($times);
        return [
            'each' => $settings['agent_tokens_each'],
            'connect_minutes' => $settings['agent_connect_minutes'],
            'idle_minutes' => $times,
            'idle_minutes_chosen' => min($settings['agent_idle_minutes_chosen'], $session),
            'changes_chosen' => min($settings['agent_changes'], $settings['agent_changes_most']),
            'changes_most' => $settings['agent_changes_most'],
            'last_end_hours' => min($settings['agent_token_days'] * 24, $settings['session_lifetime_hours']),
        ];
    }

    /**
     * Returns the defaults a person's form starts from: their own where they kept some that may still be chosen, the installation's otherwise.
     *
     * @return array{idle_minutes: int, changes: int}
     * @throws RuntimeException when their file can't be read
     */
    public function defaults(string $userId): array
    {
        $allows = $this->allows();
        $own = $this->kept($userId)['defaults'] ?? null;
        return [
            'idle_minutes' => in_array($own['idle_minutes'] ?? null, $allows['idle_minutes'], true) ? $own['idle_minutes'] : $allows['idle_minutes_chosen'],
            'changes' => min($own['changes'] ?? $allows['changes_chosen'], $allows['changes_most']),
        ];
    }

    /**
     * Returns a person's agents as they are now, the most recently made first: what each was given, its state, and what its person is told of it. No digest, no code, no token.
     *
     * `state` is `waiting` while its code waits for an agent, `asked` once one
     * asked and its person has not answered, `confirmed` while the agent has yet
     * to come for its token, `connected` while its token lives, `ended`. `until`
     * is the last second the step under way is waited for, null once connected
     * or ended. `asked` is there until the token is made; `second`, somebody
     * else who came with the same code, whatever the state. `connected` is there
     * from the first token on, the one that ended included, with the last second
     * of each of its two ends; `elsewhere` in it is the last request that came
     * from another address than the one it connected from, refused where
     * `same_address` says so. An IPv6 address counts by its first 64 bits.
     *
     * @return list<array{id: string, name: string, role: string, projects: list<string>, idle_minutes: int, budget: int, same_address: bool, made_at: int, state: string, until: int|null, asked: array{at: int, from: string, says: string|null, number: string}|null, second: array{at: int, from: string}|null, connected: array{at: int, from: string, says: string|null, last_used_at: int, last_from: string, unused_end: int, last_end: int, elsewhere: array{at: int, from: string}|null}|null, ended: array{at: int, by: string}|null}>
     * @throws RuntimeException when their file, or the accounts, can't be read
     */
    public function of(string $userId): array
    {
        $kept = $this->kept($userId);
        $account = ($this->account)($userId, false);
        if ($kept === null || $account === null) {
            return [];
        }
        $settled = $this->settled($kept, $account['generation'], ($this->clock)());
        if ($settled !== $kept) {
            $this->seen($userId);
        }
        $allows = $this->allows();
        return array_map(static function (array $entry) use ($allows): array {
            ['asked' => $asked, 'until' => $until, 'second' => $second] = $entry['code'];
            $token = $entry['token'];
            $state = match (true) {
                $entry['ended'] !== null => 'ended',
                $token !== null => 'connected',
                $asked === null => 'waiting',
                default => $asked['confirmed_at'] === null ? 'asked' : 'confirmed',
            };
            [$unused, $last] = $token === null ? [0, 0] : self::limits($entry, $allows);
            return array_replace(array_intersect_key($entry, array_flip(['id', 'name', 'role', 'projects', 'idle_minutes', 'budget', 'same_address', 'made_at'])), ['budget' => min($entry['budget'], $allows['changes_most'])]) + [
                'state' => $state,
                'until' => in_array($state, ['waiting', 'asked', 'confirmed'], true) ? $until : null,
                'asked' => $asked === null || $token !== null ? null : array_intersect_key($asked, ['at' => 1, 'from' => 1, 'says' => 1, 'number' => 1]),
                'second' => $second,
                'connected' => $token === null ? null : [
                    'at' => $token['at'],
                    'from' => $token['from'],
                    'says' => $asked['says'] ?? null,
                    'last_used_at' => $token['last_used_at'],
                    'last_from' => $token['last_from'],
                    'unused_end' => $unused,
                    'last_end' => $last,
                    'elsewhere' => $token['elsewhere'],
                ],
                'ended' => $entry['ended'],
            ];
        }, $settled['agents']);
    }

    /**
     * Makes an agent that waits for its program, and its connection code, answered here and kept nowhere; or a refusal: `full` when as many live or wait as one person may have, `gone` when the account is no longer there.
     *
     * What was chosen is checked by whoever asks (AgentOperations): here, only
     * that it can be written.
     *
     * @param array{name: string, role: string, projects: list<string>, idle_minutes: int, budget: int, same_address: bool} $chosen
     * @return array{id: string, code: string, until: int}|array{refused: string}
     * @throws RuntimeException when the file can't be read or written, or the lock taken
     */
    public function link(string $userId, array $chosen): array
    {
        return $this->change($userId, ['refused' => 'gone'], function (array $kept, int $generation, int $now) use ($userId, $chosen): array {
            if (self::live($kept['agents']) >= $this->allows()['each']) {
                return [null, ['refused' => 'full']];
            }
            do {
                $id = 'agt_' . bin2hex(random_bytes(8));
            } while (in_array($id, array_column($kept['agents'], 'id'), true));
            [$code, $made] = $this->code($userId, $now);
            array_unshift($kept['agents'], [
                'id' => $id,
                'name' => $chosen['name'],
                'role' => $chosen['role'],
                'projects' => $chosen['projects'],
                'idle_minutes' => $chosen['idle_minutes'],
                'budget' => $chosen['budget'],
                'same_address' => $chosen['same_address'],
                'made_at' => $now,
                'generation' => $generation,
                'code' => $made,
                'token' => null,
                'ended' => null,
            ]);
            return [$kept, ['id' => $id, 'code' => $code, 'until' => $made['until']]];
        });
    }

    /**
     * Gives one of a person's agents a new connection code, whatever its state, one that has ended included: its token, its former code and whoever asked with it are nothing from that moment. Or a refusal: `unknown` when it is none of theirs, `full` when it had ended and as many live or wait as may, `gone`.
     *
     * Its id, its name and all it was given stay, and so does what the engine
     * counted under its id.
     *
     * @return array{id: string, code: string, until: int}|array{refused: string}
     * @throws RuntimeException as link() does
     */
    public function relink(string $userId, string $agent): array
    {
        return $this->change($userId, ['refused' => 'gone'], function (array $kept, int $generation, int $now) use ($userId, $agent): array {
            $index = self::index($kept['agents'], static fn (array $entry): bool => $entry['id'] === $agent);
            if ($index === null) {
                return [null, ['refused' => 'unknown']];
            }
            if ($kept['agents'][$index]['ended'] !== null && self::live($kept['agents']) >= $this->allows()['each']) {
                return [null, ['refused' => 'full']];
            }
            [$code, $made] = $this->code($userId, $now);
            $kept['agents'][$index] = array_replace($kept['agents'][$index], ['generation' => $generation, 'code' => $made, 'token' => null, 'ended' => null]);
            return [$kept, ['id' => $agent, 'code' => $code, 'until' => $made['until']]];
        });
    }

    /**
     * Confirms the request whose number is the one given, for one of a person's agents, and tells whether it did: nothing is confirmed when it is none of theirs, when nobody asks, when the number is another's, when the request ran out or was answered already. The token is made when the agent comes for it.
     *
     * @throws RuntimeException as link() does
     */
    public function confirm(string $userId, string $agent, #[\SensitiveParameter] string $number): bool
    {
        return $this->changed($userId, $agent, function (array $entry, int $now) use ($number): ?array {
            $asked = $entry['code']['asked'];
            if ($entry['ended'] !== null || $entry['token'] !== null || $asked === null || $asked['confirmed_at'] !== null || !hash_equals($asked['number'], $number)) {
                return null;
            }
            $entry['code'] = array_replace($entry['code'], ['until' => $this->until($now), 'asked' => array_replace($asked, ['confirmed_at' => $now])]);
            return $entry;
        });
    }

    /**
     * Refuses the request for one of a person's agents, or its code when nobody came with it yet, and tells whether something ended: no token is ever made of it. A refusal is never too late: the token its agent fetched meanwhile ends.
     *
     * @throws RuntimeException as link() does
     */
    public function refuse(string $userId, string $agent): bool
    {
        return $this->changed($userId, $agent, static fn (array $entry, int $now): ?array => $entry['ended'] === null
            ? self::ended($entry, ['at' => $now, 'by' => $entry['token'] === null ? 'refused' : 'person'])
            : null);
    }

    /**
     * Ends one of a person's agents, its token or the connection under way, and tells whether it had not ended yet. One that ends itself ends the token its request was recognized by, never the connection made since under its id.
     *
     * @param 'person'|'itself' $by
     * @throws RuntimeException as link() does
     */
    public function end(string $userId, string $agent, string $by): bool
    {
        $digest = $by === 'itself' ? $this->recognized[$userId][$agent] ?? null : null;
        return $this->changed($userId, $agent, static fn (array $entry, int $now): ?array => $entry['ended'] === null && ($digest === null || $digest === ($entry['token']['digest'] ?? null))
            ? self::ended($entry, ['at' => $now, 'by' => $by])
            : null);
    }

    /**
     * Takes one of a person's agents that has ended out of their file, before its thirty days are over, and returns null; or why it did not: `unknown` when it is none of theirs, `not_ended` while it lives or waits.
     *
     * Looked at under the lock, on what the file holds then: one connected again
     * a moment before stays. One whose end nobody had seen has ended, and that
     * end is told as any other. Nothing it was given opens anything afterwards:
     * its digests were all there was, and no file holds them any more.
     *
     * @return 'unknown'|'not_ended'|null
     * @throws RuntimeException as link() does
     */
    public function remove(string $userId, string $agent): ?string
    {
        return $this->change($userId, 'unknown', static function (array $kept) use ($agent): array {
            $index = self::index($kept['agents'], static fn (array $entry): bool => $entry['id'] === $agent);
            if ($index === null || $kept['agents'][$index]['ended'] === null) {
                return [null, $index === null ? 'unknown' : 'not_ended'];
            }
            unset($kept['agents'][$index]);
            return [array_replace($kept, ['agents' => array_values($kept['agents'])]), null];
        });
    }

    /**
     * Sets how many changes one of a person's agents may make in all, true at its next request, and tells whether that changed anything: nothing when it is none of theirs, or when that was its number already.
     *
     * @throws RuntimeException as link() does
     */
    public function setBudget(string $userId, string $agent, int $changes): bool
    {
        return $this->changed($userId, $agent, static fn (array $entry, int $now): ?array => $entry['budget'] === $changes ? null : array_replace($entry, ['budget' => $changes]));
    }

    /**
     * Keeps the defaults a person's form starts from, and tells whether it could: false when their account is no longer there.
     *
     * @throws RuntimeException as link() does
     */
    public function setDefaults(string $userId, int $idleMinutes, int $changes): bool
    {
        return $this->change($userId, false, static fn (array $kept): array => [array_replace($kept, ['defaults' => ['idle_minutes' => $idleMinutes, 'changes' => $changes]]), true]);
    }

    /**
     * Answers whoever comes with a connection code alone: the first one, the number their person will be shown and the value that proves later that it is the same asker, answered here and kept nowhere; or a refusal.
     *
     * No two requests that wait for one person's word have the same number.
     *
     * `miscopied` when the code is not whole, which is said from what was sent
     * alone. `spent` for every code that is not waiting, one word whichever it
     * is: used, run out, refused, replaced, dead with its account's sessions, or
     * never made. Somebody else who comes with a code already used is written
     * for its person, the first of them only, and `noted` says so then.
     *
     * @return array{user_id: string, id: string, number: string, request: string, until: int}|array{refused: string, noted?: array{user_id: string, id: string}}
     * @throws RuntimeException as link() does
     */
    public function ask(#[\SensitiveParameter] string $code, #[\SensitiveParameter] UserRequest $from): array
    {
        if (!self::whole($code, self::CODE_MARK, true)) {
            return ['refused' => 'miscopied'];
        }
        return $this->withCode($code, function (array $entry, int $now, string $userId, array $numbers) use ($from): array {
            if ($entry['code']['asked'] !== null) {
                return self::second($entry, $now, $userId, $from);
            }
            if ($entry['ended'] !== null) {
                return [null, ['refused' => 'spent']];
            }
            $request = self::draw(self::REQUEST_MARK);
            do {
                $number = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
            } while (in_array($number, $numbers, true));
            $until = $this->until($now);
            $entry['code'] = array_replace($entry['code'], ['until' => $until, 'asked' => self::coming($now, $from) + [
                'says' => self::text($from->headers['user-agent'] ?? '', self::SAYS_MOST) ?: null,
                'number' => $number,
                'request' => hash('sha256', $request),
                'confirmed_at' => null,
            ]]);
            return [$entry, ['user_id' => $userId, 'id' => $entry['id'], 'number' => $number, 'request' => $request, 'until' => $until]];
        });
    }

    /**
     * Answers whoever comes back with a connection code and the value it was answered: `waits` while the person has not answered; once they confirmed, the token, drawn here, answered this once and kept nowhere; or a refusal.
     *
     * `miscopied` when either value is not whole, `field` naming it; `refused`
     * when the person refused this very request, until it would have run out;
     * `spent` for all else, as for ask(), a second coming for the token
     * included, and a code that nobody has asked with yet, which goes on
     * waiting: whether one does is told to nobody. A value that
     * is not the request's own is somebody else's coming, and written as such.
     * So is a coming from another address where the agent may be used only from
     * the one it connects from: its person confirmed the address they were shown.
     *
     * @return array{user_id: string, id: string, waits: true, number: string, until: int}|array{user_id: string, id: string, token: string, name: string, role: string, projects: list<string>, budget: int, idle_minutes: int, last_end: int}|array{refused: string, field?: string, noted?: array{user_id: string, id: string}}
     * @throws RuntimeException as link() does
     */
    public function fetch(#[\SensitiveParameter] string $code, #[\SensitiveParameter] string $request, #[\SensitiveParameter] UserRequest $from): array
    {
        if (!self::whole($code, self::CODE_MARK, true) || !self::whole($request, self::REQUEST_MARK, false)) {
            return ['refused' => 'miscopied', 'field' => self::whole($code, self::CODE_MARK, true) ? 'request' : 'code'];
        }
        $proof = hash('sha256', $request);
        return $this->withCode($code, function (array $entry, int $now, string $userId) use ($proof, $from): array {
            ['asked' => $asked, 'until' => $until] = $entry['code'];
            if ($asked === null) {
                return [null, ['refused' => 'spent']];
            }
            if (!hash_equals($asked['request'], $proof)) {
                return self::second($entry, $now, $userId, $from);
            }
            if ($entry['token'] !== null) {
                return [null, ['refused' => 'spent']];
            }
            if ($entry['ended'] !== null) {
                return [null, ['refused' => in_array($entry['ended']['by'], ['refused', 'person'], true) && $now <= $until ? 'refused' : 'spent']];
            }
            if ($asked['confirmed_at'] === null) {
                return [null, ['user_id' => $userId, 'id' => $entry['id'], 'waits' => true, 'number' => $asked['number'], 'until' => $until]];
            }
            if ($entry['same_address'] && !self::sameAddress($from->ip, $asked['from'])) {
                return self::second($entry, $now, $userId, $from);
            }
            $token = self::draw(UserAgentAccess::AGENT_TOKEN_MARK, $userId);
            $came = self::coming($now, $from);
            $lastEnd = $now + $this->allows()['last_end_hours'] * 3600;
            $entry['token'] = ['digest' => hash('sha256', $token)] + $came + ['until' => $lastEnd, 'last_used_at' => $now, 'last_from' => $came['from'], 'elsewhere' => null];
            return [$entry, ['user_id' => $userId, 'id' => $entry['id'], 'token' => $token, 'name' => $entry['name'], 'role' => $entry['role'], 'projects' => $entry['projects'], 'budget' => $entry['budget'], 'idle_minutes' => intdiv(self::idle($entry, $this->allows()), 60), 'last_end' => $lastEnd]];
        });
    }

    /**
     * Returns whom an agent's token stands for, or null for nobody: its person's user id, the seconds left before it ends if nothing more is asked with it, and the agent, as identify() answers them.
     *
     * Nobody while the setting is off, for a token that is not whole, that is no
     * agent's or that has ended, for a person whose account is gone or
     * suspended, and for one whose file is wrong, which PHP's error log names.
     * The time of the request, and where it came from, are written
     * once a minute at most, as a session's: a token may end a minute early,
     * never late. Where the agent may be used only from the address it
     * connected from, a request from another one is nobody's, and is written
     * for its person; it moves nothing else.
     *
     * @return array{user_id: string, ends_in: int, agent: array{id: string, name: string, budget: int}}|null
     * @throws RuntimeException when a file can't be read or written, or the lock taken
     */
    public function recognize(#[\SensitiveParameter] string $token, #[\SensitiveParameter] UserRequest $from): ?array
    {
        if (!($this->settings)()['agent_tokens'] || !self::whole($token, UserAgentAccess::AGENT_TOKEN_MARK, true)) {
            return null;
        }
        $kept = $this->readable(substr($token, strlen(UserAgentAccess::AGENT_TOKEN_MARK), self::PERSON));
        $digest = hash('sha256', $token);
        $its = static fn (array $entry): bool => is_string($entry['token']['digest'] ?? null) && hash_equals($entry['token']['digest'], $digest);
        $index = $kept === null ? null : self::index($kept['agents'], $its);
        $account = $index === null ? null : ($this->account)($kept['user_id'], false);
        if ($account === null || !$account['active']) {
            return null;
        }
        $now = ($this->clock)();
        $userId = $kept['user_id'];
        $entry = $kept['agents'][$index];
        if ($this->endOf($entry, $account['generation'], $now) !== null) {
            $this->seen($userId);
            return null;
        }
        $held = $entry['token'];
        $allows = $this->allows();
        $every = Sessions::renewAfter(self::idle($entry, $allows));
        $away = !self::sameAddress($from->ip, $held['from']);
        $refused = $away && $entry['same_address'];
        $came = self::coming($now, $from);
        // A last request ahead of the clock was written before the clock was set back: it is brought back with it.
        $due = !$refused && ($now - $held['last_used_at'] >= $every || $now < $held['last_used_at']);
        $written = $due ? ['last_used_at' => $now, 'last_from' => $came['from'], 'until' => min($held['until'], $now + $allows['last_end_hours'] * 3600)] : [];
        if ($away && ($due || $held['elsewhere'] === null || abs($now - $held['elsewhere']['at']) >= $every)) {
            $written['elsewhere'] = $came;
        }
        if ($written !== []) {
            $still = $this->change($userId, false, static function (array $kept) use ($its, $written): array {
                $index = self::index($kept['agents'], $its);
                if ($index === null) {
                    // Ended, or given a new code, since it was read: the token is nobody's already.
                    return [null, false];
                }
                $kept['agents'][$index]['token'] = array_replace($kept['agents'][$index]['token'], $written);
                return [$kept, true];
            });
            if (!$still) {
                return null;
            }
            $entry['token'] = array_replace($held, $written);
        }
        if ($refused) {
            return null;
        }
        $this->recognized[$userId][$entry['id']] = $digest;
        // At a limit itself it lives, as a session does: the seconds are counted to the one after.
        return ['user_id' => $userId, 'ends_in' => max(0, min(self::limits($entry, $allows)) - $now + 1), 'agent' => ['id' => $entry['id'], 'name' => $entry['name'], 'budget' => min($entry['budget'], $allows['changes_most'])]];
    }

    /**
     * Returns what one of a person's agents was given, its role and its projects, or null when its token does not live, whatever the reason: as things are at that moment.
     *
     * It is asked again once a change had to wait for its project, so nothing
     * read earlier in the request answers it: neither the file nor the account.
     * In a request that came by a token, it is that very token that has to live:
     * one given a new code meanwhile goes on under the same id, and the change
     * its former token sent does not.
     *
     * @return array{role: string, projects: list<string>}|null
     * @throws RuntimeException when the accounts can't be read
     */
    public function given(string $userId, string $agent): ?array
    {
        if (!($this->settings)()['agent_tokens']) {
            return null;
        }
        $account = ($this->account)($userId, true);
        $kept = $account === null || !$account['active'] ? null : $this->readable(self::person($userId));
        $entries = ($kept['user_id'] ?? null) === $userId ? $kept['agents'] : [];
        $index = self::index($entries, static fn (array $entry): bool => $entry['id'] === $agent);
        $digest = $index === null ? null : $entries[$index]['token']['digest'] ?? null;
        if ($digest === null || !hash_equals($this->recognized[$userId][$agent] ?? $digest, $digest) || $this->endOf($entries[$index], $account['generation'], ($this->clock)()) !== null) {
            return null;
        }
        return ['role' => $entries[$index]['role'], 'projects' => $entries[$index]['projects']];
    }

    /**
     * Writes down every end there is among a person's agents, where one is not written yet: asked when their account's generation was raised, so that the list says when. Nothing is taken or written for a person who has no agent.
     *
     * @throws RuntimeException as link() does
     */
    public function settle(string $userId): void
    {
        if (Files::present($this->file(self::person($userId)))) {
            $this->change($userId, null, static fn (array $kept): array => [null, null]);
        }
    }

    /**
     * Writes down an end that a request or a list is the first to see. One that can't be written is an end all the same for whoever saw it: Files says it in PHP's error log, and whoever sees it next writes it.
     */
    private function seen(string $userId): void
    {
        try {
            $this->settle($userId);
        } catch (RuntimeException) {
        }
    }

    /**
     * Removes the file of a deleted account: one that can't be removed is named in PHP's error log and left, so that it never keeps the account from being deleted. It opens nothing: its tokens stand for nobody.
     */
    public function forget(string $userId): void
    {
        $lock = $this->folder . '/' . self::LOCK;
        try {
            // The file is looked for under the lock: one being made for this account just now is waited for. Somebody who never had an agent on an installation that has none takes no lock.
            if (Files::present($lock) || Files::present($this->folder . '/' . self::FOLDER)) {
                Files::locked($lock, fn () => Files::remove($this->file(self::person($userId))));
            }
        } catch (RuntimeException) {
            // Said in PHP's error log by Files, which names the file.
        }
    }

    /**
     * Takes out of the files the agents whose time there is over, ended more than thirty days ago or of an account that is gone, and returns how many left, or would leave when $dryRun is true. A file that can't be read is passed by, one line in PHP's error log naming it.
     *
     * The accounts are read once for the pass. Each file is judged again under
     * the lock before it is changed, and an account looked for again before its
     * file goes: an agent connected again meanwhile stays, and so does one of an
     * account made since.
     *
     * @throws RuntimeException when the folder can't be read, or a file can't be written or removed
     */
    public function sweep(bool $dryRun = false): int
    {
        $left = 0;
        $afresh = true;
        foreach ($this->persons() as $person) {
            try {
                $kept = $this->read($person);
            } catch (RuntimeException) {
                continue;
            }
            if ($kept === null) {
                continue;
            }
            $userId = $kept['user_id'];
            $account = ($this->account)($userId, $afresh);
            $afresh = false;
            if ($account === null && ($this->account)($userId, true) !== null) {
                continue;
            }
            $settled = $account === null ? null : $this->settled($kept, $account['generation'], ($this->clock)());
            if ($settled === $kept) {
                continue;
            }
            $left += count($kept['agents']) - count($settled['agents'] ?? []);
            if (!$dryRun) {
                $account === null ? $this->forget($userId) : $this->settle($userId);
            }
        }
        return $left;
    }

    /**
     * Returns how many people have a file here.
     *
     * @throws RuntimeException when the folder can't be read
     */
    public function count(): int
    {
        return count($this->persons());
    }

    /**
     * Returns the first characters of a person's hash that name each file of the folder, in order; none while the folder isn't there.
     *
     * @return list<string>
     */
    private function persons(): array
    {
        $folder = $this->folder . '/' . self::FOLDER;
        if (!Files::present($folder)) {
            return [];
        }
        $names = is_dir($folder . '/.') ? @scandir($folder) : false;
        if ($names === false) {
            Files::stop('the agents\' folder ' . Files::name($folder) . ' can\'t be read.');
        }
        return array_values(array_filter(array_map(static fn (string $name): string => preg_match('/^([0-9a-f]{16})\.json\z/', $name, $match) === 1 ? $match[1] : '', $names)));
    }

    /**
     * Runs a change of one person's agents under the agents' lock, and returns its answer: the work receives what their file holds then, every end written in it, with their account's generation and the time, and returns what to write, or null for nothing of its own, with its answer.
     *
     * The account is read again under the lock: one that is gone or suspended is
     * answered $gone, nothing written. An account deleted a moment later finds
     * this file, and removes it. Each end nobody asked for that is first written
     * here is told, once the lock is let go.
     *
     * @template T
     * @param T $gone
     * @param Closure(array<string, mixed>, int, int): array{0: array<string, mixed>|null, 1: T} $work
     * @return T
     * @throws RuntimeException when the lock can't be taken, or a file read or written
     */
    private function change(string $userId, mixed $gone, Closure $work): mixed
    {
        Files::folder(dirname($this->folder));
        Files::folder($this->folder);
        $ends = [];
        $answer = Files::locked($this->folder . '/' . self::LOCK, function () use ($userId, $gone, $work, &$ends): mixed {
            $account = ($this->account)($userId, true);
            if ($account === null || !$account['active']) {
                return $gone;
            }
            $now = ($this->clock)();
            $held = $this->kept($userId);
            $kept = $this->settled($held ?? ['user_id' => $userId, 'defaults' => null, 'agents' => []], $account['generation'], $now);
            [$written, $answer] = $work($kept, $account['generation'], $now);
            $written ??= $held === null ? null : $kept;
            if ($written !== null && $written !== $held) {
                $this->write($written);
            }
            foreach ($held['agents'] ?? [] as $entry) {
                $end = $entry['ended'] === null ? $this->endOf($entry, $account['generation'], $now) : null;
                if ($end !== null) {
                    $ends[$entry['id']] = $end;
                }
            }
            return $answer;
        });
        foreach ($this->ended === null ? [] : $ends as $agent => $end) {
            ($this->ended)($userId, $agent, $end['by'], $end['at']);
        }
        return $answer;
    }

    /**
     * Runs a change of one of a person's agents, and tells whether there was one: the work receives its entry and the time, and returns the entry to write, or null.
     *
     * @param Closure(array<string, mixed>, int): (array<string, mixed>|null) $work
     */
    private function changed(string $userId, string $agent, Closure $work): bool
    {
        return $this->change($userId, false, static function (array $kept, int $generation, int $now) use ($agent, $work): array {
            $index = self::index($kept['agents'], static fn (array $entry): bool => $entry['id'] === $agent);
            $entry = $index === null ? null : $work($kept['agents'][$index], $now);
            if ($entry === null) {
                return [null, false];
            }
            $kept['agents'][$index] = $entry;
            return [$kept, true];
        });
    }

    /**
     * Runs a piece of work on the agent a connection code was made for, and returns its answer; `spent` when it was made for none. The work receives the entry, the time, the person's user id and the numbers of their requests under way, and returns the entry to write, or null, with its answer.
     *
     * It is run first on what is read without the lock, and that answer stands
     * when it writes nothing: a code nobody has, or an agent that asks again
     * every few seconds, never holds anybody up. One that writes is decided
     * again under the lock, and an end that is first seen here is written.
     *
     * @param Closure(array<string, mixed>, int, string, list<string>): array{0: array<string, mixed>|null, 1: array<string, mixed>} $work
     * @return array<string, mixed>
     */
    private function withCode(#[\SensitiveParameter] string $code, Closure $work): array
    {
        $spent = ['refused' => 'spent'];
        $digest = hash('sha256', $code);
        $its = static fn (array $entry): bool => hash_equals($entry['code']['digest'], $digest);
        $kept = $this->readable(substr($code, strlen(self::CODE_MARK), self::PERSON));
        $userId = $kept['user_id'] ?? '';
        $account = $kept === null ? null : ($this->account)($userId, false);
        if ($account === null || !$account['active']) {
            return $spent;
        }
        $one = static function (array $kept, int $generation, int $now) use ($its, $work, $userId, $spent): array {
            $index = self::index($kept['agents'], $its);
            if ($index === null) {
                return [null, $spent];
            }
            $numbers = array_filter(array_map(static fn (array $entry): ?string => $entry['ended'] === null && $entry['token'] === null ? $entry['code']['asked']['number'] ?? null : null, $kept['agents']));
            [$entry, $answer] = $work($kept['agents'][$index], $now, $userId, array_values($numbers));
            if ($entry === null) {
                return [null, $answer];
            }
            $kept['agents'][$index] = $entry;
            return [$kept, $answer];
        };
        $now = ($this->clock)();
        $settled = $this->settled($kept, $account['generation'], $now);
        [$written, $answer] = $one($settled, $account['generation'], $now);
        if ($written !== null) {
            return $this->change($userId, $spent, $one);
        }
        if ($settled !== $kept && self::index($kept['agents'], $its) !== null) {
            // Its own program is the first to see that the code, or the request, is over: that is written, as every end is.
            $this->seen($userId);
        }
        return $answer;
    }

    /**
     * Returns the answer to somebody else who came with a code already used, and the entry to write when they are the first: the person is told that one came, and nobody is told anything else.
     *
     * @return array{0: array<string, mixed>|null, 1: array<string, mixed>}
     */
    private static function second(array $entry, int $now, string $userId, UserRequest $from): array
    {
        if ($entry['code']['second'] !== null) {
            return [null, ['refused' => 'spent']];
        }
        $entry['code']['second'] = self::coming($now, $from);
        return [$entry, ['refused' => 'spent', 'noted' => ['user_id' => $userId, 'id' => $entry['id']]]];
    }

    /**
     * Returns when and how an agent ended, or null while it lives or waits: what is written of it, else what the time says, else its account's generation.
     *
     * A time further ahead than its own length can only have been written before
     * the clock was set back: how long nothing was asked can't be told then,
     * and it has ended. A step of a connection is allowed the minute a clock
     * may be put right by, so that a second doesn't end what is under way.
     *
     * @return array{at: int, by: string}|null
     */
    private function endOf(array $entry, int $generation, int $now): ?array
    {
        if ($entry['ended'] !== null) {
            return $entry['ended'];
        }
        $allows = $this->allows();
        if ($entry['token'] !== null) {
            [$unused, $last] = self::limits($entry, $allows);
            if ($now > min($unused, $last) || $entry['token']['last_used_at'] - $now > self::idle($entry, $allows)) {
                return ['at' => min($unused, $last, $now), 'by' => $last < $unused ? 'last_end' : 'unused'];
            }
        } elseif ($now > $entry['code']['until'] || $entry['code']['until'] > $this->until($now) + Sessions::RENEW_EVERY) {
            $asked = $entry['code']['asked'];
            return ['at' => min($entry['code']['until'], $now), 'by' => $asked === null ? 'no_request' : ($asked['confirmed_at'] === null ? 'no_answer' : 'not_fetched')];
        }
        return $entry['generation'] === $generation ? null : ['at' => $now, 'by' => 'signed_out'];
    }

    /**
     * Returns what a file holds with every end there is written in it, and without the agents whose time there is over: ended more than ENDED_KEPT ago, or past the ENDED_MOST last to end.
     *
     * @param array{user_id: string, defaults: array<string, int>|null, agents: list<array<string, mixed>>} $kept
     * @return array{user_id: string, defaults: array<string, int>|null, agents: list<array<string, mixed>>}
     */
    private function settled(array $kept, int $generation, int $now): array
    {
        $agents = [];
        $ends = [];
        foreach ($kept['agents'] as $entry) {
            $end = $this->endOf($entry, $generation, $now);
            if ($end !== null) {
                if ($now - $end['at'] > self::ENDED_KEPT) {
                    continue;
                }
                $entry = self::ended($entry, $end);
                $ends[$entry['id']] = $end['at'];
            }
            $agents[] = $entry;
        }
        arsort($ends);
        $over = array_slice($ends, self::ENDED_MOST, null, true);
        return array_replace($kept, ['agents' => array_values(array_filter($agents, static fn (array $entry): bool => !isset($over[$entry['id']])))]);
    }

    /**
     * Returns an agent's entry once it has ended: when and how, and its token's digest gone, so that nothing brings the token back.
     *
     * @param array{at: int, by: string} $end
     */
    private static function ended(array $entry, array $end): array
    {
        $entry['ended'] = $end;
        if ($entry['token'] !== null) {
            $entry['token']['digest'] = null;
        }
        return $entry;
    }

    /**
     * Returns the last second a token lives by each of its two ends: with no other request, and whatever its use.
     *
     * @return array{0: int, 1: int}
     */
    private static function limits(array $entry, array $allows): array
    {
        $token = $entry['token'];
        return [$token['last_used_at'] + self::idle($entry, $allows), min($token['until'], $token['at'] + $allows['last_end_hours'] * 3600)];
    }

    /**
     * Returns how long an agent's token lives without a request, in seconds: what its person chose, and never longer than the longest the installation offers now.
     */
    private static function idle(array $entry, array $allows): int
    {
        return min($entry['idle_minutes'], max($allows['idle_minutes'])) * 60;
    }

    /**
     * Returns the last second a step of a connection that begins now is waited for.
     */
    private function until(int $now): int
    {
        return $now + $this->allows()['connect_minutes'] * 60;
    }

    /**
     * Draws a connection code for a person, and returns it with what is kept of it.
     *
     * @return array{0: string, 1: array{digest: string, until: int, asked: null, second: null}}
     */
    private function code(string $userId, int $now): array
    {
        $code = self::draw(self::CODE_MARK, $userId);
        return [$code, ['digest' => hash('sha256', $code), 'until' => $this->until($now), 'asked' => null, 'second' => null]];
    }

    /**
     * Draws a value: its mark, the part of its person's id where it has one, 32 hexadecimal characters from random_bytes(), and the check of all that.
     */
    private static function draw(string $mark, ?string $userId = null): string
    {
        $before = $mark . ($userId === null ? '' : self::person($userId) . '_') . bin2hex(random_bytes(self::BYTES)) . '_';
        return $before . self::check($before);
    }

    /**
     * Tells whether a value is whole: the shape draw() gives one of its mark, with or without a person's part, and its end the check of what stands before.
     */
    private static function whole(#[\SensitiveParameter] string $value, string $mark, bool $person): bool
    {
        $hex = static fn (int $many): string => '[0-9a-f]{' . $many . '}';
        return preg_match('/^' . $mark . ($person ? $hex(self::PERSON) . '_' : '') . $hex(2 * self::BYTES) . '_' . $hex(UserAgentAccess::AGENT_TOKEN_CHECK) . '\z/', $value) === 1
            && hash_equals(self::check(substr($value, 0, -UserAgentAccess::AGENT_TOKEN_CHECK)), substr($value, -UserAgentAccess::AGENT_TOKEN_CHECK));
    }

    /**
     * Returns the check a value ends with: the engine's own, so that it can tell a token copied wrongly.
     */
    private static function check(#[\SensitiveParameter] string $before): string
    {
        require_once dirname(__DIR__, 2) . '/src/functions/userInterface.php';
        return \qs_agent_token_check($before);
    }

    /**
     * Returns a coming, when and from which address, as it is kept.
     *
     * @return array{at: int, from: string}
     */
    private static function coming(int $now, UserRequest $from): array
    {
        return ['at' => $now, 'from' => self::text($from->ip, 64)];
    }

    /**
     * Tells whether two addresses count as one: whole, or by the first 64 bits of an IPv6 one, as the sign-in's limits count them. One the web server didn't give is nobody's, and counts as no other.
     */
    public static function sameAddress(string $one, string $other): bool
    {
        return $one !== '' && ClientAddress::counted($one) === ClientAddress::counted($other);
    }

    /**
     * Returns a text somebody sent as it may be kept and shown to a person: no character that is not seen, no space around it, cut to a length; empty when it is no UTF-8.
     */
    private static function text(string $sent, int $most): string
    {
        return trim(mb_substr(trim((string) preg_replace('/[\p{C}\p{Z}]+/u', ' ', $sent)), 0, $most, 'UTF-8'));
    }

    /**
     * Returns how many agents live or wait, the ends written in their entries.
     */
    private static function live(array $agents): int
    {
        return count(array_filter($agents, static fn (array $entry): bool => $entry['ended'] === null));
    }

    /**
     * Returns the place of the one agent a test tells, or null: every entry is looked at, whichever it is.
     *
     * @param Closure(array<string, mixed>): bool $is
     */
    private static function index(array $agents, Closure $is): ?int
    {
        $found = null;
        foreach ($agents as $index => $entry) {
            if ($is($entry)) {
                $found = $index;
            }
        }
        return $found;
    }

    /**
     * Returns the first characters of the SHA-256 of a person's user id, which name their file.
     */
    private static function person(string $userId): string
    {
        return substr(hash('sha256', $userId), 0, self::PERSON);
    }

    private function file(string $person): string
    {
        return $this->folder . '/' . self::FOLDER . '/' . $person . '.json';
    }

    /**
     * Returns what a person's file holds, or null when they have none: one that holds somebody else's agents stops the call.
     *
     * @return array{user_id: string, defaults: array{idle_minutes: int, changes: int}|null, agents: list<array<string, mixed>>}|null
     * @throws RuntimeException when it can't be read, or isn't a file of agents
     */
    private function kept(string $userId): ?array
    {
        $kept = $this->read(self::person($userId));
        if ($kept !== null && $kept['user_id'] !== $userId) {
            Files::stop(Files::name($this->file(self::person($userId))) . ' holds the agents of another account.');
        }
        return $kept;
    }

    /**
     * Returns what the file of one name holds, or null when it isn't there.
     *
     * @return array{user_id: string, defaults: array{idle_minutes: int, changes: int}|null, agents: list<array<string, mixed>>}|null
     * @throws RuntimeException when it can't be read, or isn't a file of agents
     */
    private function read(string $person): ?array
    {
        return Files::read($this->file($person), $this->shape());
    }

    /**
     * Returns what the file of one name holds, or null when it isn't there or is wrong, which PHP's error log then says, naming it: for a request with a token or a code. The agents of that one person are nobody until it is put right, and nobody else's request is touched.
     *
     * @return array{user_id: string, defaults: array{idle_minutes: int, changes: int}|null, agents: list<array<string, mixed>>}|null
     */
    private function readable(string $person): ?array
    {
        try {
            return $this->read($person);
        } catch (RuntimeException) {
            return null;
        }
    }

    /**
     * Writes a person's file, its folder created when missing, or removes it once it holds nothing.
     */
    private function write(array $kept): void
    {
        $file = $this->file(self::person($kept['user_id']));
        if ($kept['agents'] === [] && $kept['defaults'] === null) {
            Files::remove($file);
            return;
        }
        $errors = $this->shape()->check($kept);
        if ($errors !== []) {
            Files::stop('the agents to write do not fit ' . $this->shape()->name . ': ' . $errors[0]['code'] . ' at ' . $errors[0]['field'] . '.');
        }
        Files::folder($this->folder . '/' . self::FOLDER);
        Files::write($file, $kept);
    }

    private function shape(): Schema
    {
        return $this->shape ??= new Schema(self::SHAPE, 'a file of agents');
    }
}
