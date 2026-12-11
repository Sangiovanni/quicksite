<?php
/**
 * The example's sessions: one file each, named by a hash of its id, made by
 * a sign-in alone with the names of its browser and its system, renewed at
 * most once a minute, kept under a new id through a change of the password
 * they asked for, removed at a sign-out, listed, and swept once refused.
 */

declare(strict_types=1);

namespace QuickSite\UserExamples;

use Closure;
use QuickSite\Schema;
use QuickSite\UserRecognition;
use RuntimeException;

/**
 * The example's sessions, one file each in the sessions' folder of its data folder: made by a sign-in alone, with an id and a token from random_bytes and the names of its browser and its system; found by the id a cookie holds; their last request's time written at most once a minute, or once in half the idle limit when that is shorter; the one that changed its account's password moved to a new id and given the new generation; read all together; removed one by one, or swept once refused.
 *
 * A session's file is named by the SHA-256 of its id, in hexadecimal: a
 * file's name grants nothing, and the id is kept nowhere, the cookie's value
 * alone. A value that isn't an id's shape names no session, and no file is
 * ever made from a value a client sent: only a sign-in makes a session, with
 * an id of its own drawing, and only a change of the password moves one to
 * another id, of its own drawing too.
 *
 * Every change of a session's file but its making holds the sessions' lock,
 * and a renewal, a keeping and the sweep read the file again under it: a
 * request that renews a session never brings back one a sign-out removed
 * meanwhile, and the sweep never removes one a request renewed. A new
 * session's file is written with no lock: its id is drawn just then, so
 * nothing else can name it yet. A read takes no lock: a write replaces the
 * file whole, so a read sees it before or after.
 */
final class Sessions
{
    /** The sessions' folder, in the example's data folder. */
    public const FOLDER = 'sessions';

    /** The session's cookie over plain HTTP. */
    public const COOKIE = 'qs_session';

    /** The session's cookie under HTTPS: a browser takes a __Host- cookie only from the host that set it, over HTTPS, with no Domain, so that no other site of the domain can plant one. */
    public const HTTPS_COOKIE = '__Host-qs_session';

    /** How many random bytes a session's id holds, and its token: each is written in hexadecimal, twice as many characters. */
    public const BYTES = 32;

    /** The fewest seconds between two writes of a session's last request's time, so that most requests stay reads, unless half the idle limit is fewer (renewAfter()). */
    public const RENEW_EVERY = 60;

    /** The most files one pass of the sweep removes. */
    public const SWEEP_MOST = 1000;

    /** The lock file, next to the sessions' folder. */
    private const LOCK = 'sessions.lock';

    /** The shape of a session's file. */
    public const SHAPE = [
        'type' => 'object',
        'required' => ['user_id', 'generation', 'token', 'signed_in_at', 'last_request_at', 'browser', 'system'],
        'properties' => [
            'user_id' => UserRecognition::USER_ID,
            'generation' => ['type' => 'integer', 'minimum' => 0],
            'token' => ['type' => 'string', 'pattern' => '^[0-9a-f]{64}\z'],
            'signed_in_at' => ['type' => 'integer', 'minimum' => 0],
            'last_request_at' => ['type' => 'integer', 'minimum' => 0],
            'browser' => ['type' => ['string', 'null'], 'maxLength' => 32],
            'system' => ['type' => ['string', 'null'], 'maxLength' => 32],
        ],
        'additionalProperties' => false,
    ];

    private ?Schema $shape = null;

    /**
     * @param string $folder the example's data folder, which holds the sessions' folder, created when the first session is made
     */
    public function __construct(private readonly string $folder)
    {
    }

    /**
     * Returns the session's cookie's name: HTTPS_COOKIE under HTTPS, COOKIE over plain HTTP.
     */
    public static function cookieName(bool $https): string
    {
        return $https ? self::HTTPS_COOKIE : self::COOKIE;
    }

    /**
     * Returns the cookie that holds a session's id, as an answer of the contract asks for it, living a number of seconds.
     *
     * @return array{name: string, value: string, max_age: int}
     */
    public static function cookie(string $name, #[\SensitiveParameter] string $id, int $seconds): array
    {
        return ['name' => $name, 'value' => $id, 'max_age' => min($seconds, UserRecognition::COOKIE_MAX_AGE)];
    }

    /**
     * Returns the cookie that clears the session's cookie: no value, a Max-Age of 0.
     *
     * @return array{name: string, value: string, max_age: int}
     */
    public static function cleared(string $name): array
    {
        return ['name' => $name, 'value' => '', 'max_age' => 0];
    }

    /**
     * Tells whether a session is past one of its limits at a time: its last request older than the idle limit, or its sign-in older than the lifetime, each in seconds.
     *
     * @param array{signed_in_at: int, last_request_at: int} $session
     */
    public static function expired(#[\SensitiveParameter] array $session, int $now, int $idleSeconds, int $lifetimeSeconds): bool
    {
        return $now - $session['last_request_at'] > $idleSeconds || $now - $session['signed_in_at'] > $lifetimeSeconds;
    }

    /**
     * Returns the seconds left at a time before a session is refused, if no other request comes: to the second after the earlier of its two limits, each in seconds, since at a limit itself it lives.
     *
     * A request that comes that many seconds later finds it expired(), and
     * one a second sooner doesn't.
     *
     * @param array{signed_in_at: int, last_request_at: int} $session
     */
    public static function endsIn(#[\SensitiveParameter] array $session, int $now, int $idleSeconds, int $lifetimeSeconds): int
    {
        return max(0, min($session['last_request_at'] - $now + $idleSeconds, $session['signed_in_at'] - $now + $lifetimeSeconds) + 1);
    }

    /**
     * Returns the fewest seconds between two writes of a session's last request's time under an idle limit, in seconds: RENEW_EVERY, or half the idle limit when that is fewer.
     */
    public static function renewAfter(int $idleSeconds): int
    {
        return min(self::RENEW_EVERY, intdiv($idleSeconds, 2));
    }

    /**
     * Makes a new session for an account, its id and its token drawn here, and returns both: its file written, with the names of its browser and its system, each one of Browsers' or null, the sessions' folder created when missing.
     *
     * @return array{id: string, token: string}
     * @throws RuntimeException when the folder can't be created, or the file written
     */
    public function create(string $userId, int $generation, int $now, ?string $browser, ?string $system): array
    {
        Files::folder(dirname($this->folder));
        Files::folder($this->folder);
        Files::folder($this->folder . '/' . self::FOLDER);
        $id = bin2hex(random_bytes(self::BYTES));
        $session = ['user_id' => $userId, 'generation' => $generation, 'token' => bin2hex(random_bytes(self::BYTES)), 'signed_in_at' => $now, 'last_request_at' => $now, 'browser' => $browser, 'system' => $system];
        Files::write((string) $this->file($id), $session);
        return ['id' => $id, 'token' => $session['token']];
    }

    /**
     * Returns the session an id names, with the path of its file, or null when the id isn't an id's shape, or names no session.
     *
     * @return array{file: string, user_id: string, generation: int, signed_in_at: int, last_request_at: int, browser: string|null, system: string|null, token: string}|null
     * @throws RuntimeException when whether its file is there can't be told, or the file can't be read or isn't a session's
     */
    public function find(#[\SensitiveParameter] string $id): ?array
    {
        $file = $this->file($id);
        $session = $file === null ? null : Files::read($file, $this->shape());
        return $session === null ? null : ['file' => $file] + $session;
    }

    /**
     * Returns every session of the sessions' folder, each with the path of its file, in the order of the files' names: the folder read whole, then each session's file. A file that can't be read, or isn't a session's, is passed by, as the sweep passes it by, one line in PHP's error log naming it.
     *
     * A session's file is named by a hash of its id: only what it holds tells
     * whose session it is.
     *
     * @return list<array{file: string, user_id: string, generation: int, signed_in_at: int, last_request_at: int, browser: string|null, system: string|null, token: string}>
     * @throws RuntimeException when the folder can't be read
     */
    public function all(): array
    {
        $sessions = [];
        foreach ($this->files() as $file) {
            $session = $this->passing($file);
            if ($session !== null) {
                $sessions[] = ['file' => $file] + $session;
            }
        }
        return $sessions;
    }

    /**
     * Tells whether an id names a session find() or all() returned: the session's file is the one the id's hash names, and an id of another shape names none.
     *
     * @param array{file: string} $session
     */
    public function named(#[\SensitiveParameter] array $session, #[\SensitiveParameter] string $id): bool
    {
        return $this->file($id) === $session['file'];
    }

    /**
     * Writes the time of a request as a session's last request's, under the sessions' lock, and tells whether it could: a session whose file is gone meanwhile, signed out, is never written again.
     *
     * @param array{file: string} $session a session find() returned
     * @throws RuntimeException when the lock can't be taken, or the file read or written
     */
    public function renew(#[\SensitiveParameter] array $session, int $now): bool
    {
        return $this->locked(function () use ($session, $now): bool {
            $held = Files::read($session['file'], $this->shape());
            if ($held === null) {
                return false;
            }
            Files::write($session['file'], array_replace($held, ['last_request_at' => $now]));
            return true;
        });
    }

    /**
     * Moves the session an id names to a new id, given its account's new generation, under the sessions' lock, so that it lives on once its account's generation is raised and the former id names nothing; returns the new id, or null when it didn't.
     *
     * The file is read again under the lock, and moved only when it is a
     * session of that account holding the generation just passed: a session
     * an earlier raise ended, by signing out everywhere for example, is
     * never brought back, nor one a sign-out removed meanwhile. The new id
     * is drawn as a sign-in draws one; everything else the session holds
     * stays, its token included. The former file is removed before the new
     * one is written, so that a fault between the two leaves no session,
     * never two.
     *
     * @throws RuntimeException when whether its file is there can't be told, the lock can't be taken, or a file read, removed or written
     */
    public function keep(#[\SensitiveParameter] string $id, string $userId, int $passed, int $generation): ?string
    {
        $file = $this->file($id);
        if ($file === null || !Files::present($file)) {
            return null;
        }
        return $this->locked(function () use ($file, $userId, $passed, $generation): ?string {
            $held = Files::read($file, $this->shape());
            if ($held === null || $held['user_id'] !== $userId || $held['generation'] !== $passed) {
                return null;
            }
            $moved = bin2hex(random_bytes(self::BYTES));
            Files::remove($file);
            Files::write((string) $this->file($moved), array_replace($held, ['generation' => $generation]));
            return $moved;
        });
    }

    /**
     * Removes the session an id names, under the sessions' lock, when there is one; an id of another shape names none.
     *
     * @throws RuntimeException when whether its file is there can't be told, the lock can't be taken, or the file can't be removed
     */
    public function remove(#[\SensitiveParameter] string $id): void
    {
        $file = $this->file($id);
        if ($file === null || !Files::present($file)) {
            return;
        }
        $this->locked(static function () use ($file): void {
            Files::remove($file);
        });
    }

    /**
     * Removes the files of the sessions refused, as $refused judges each, SWEEP_MOST at most, and returns how many it removed, or would remove when $dryRun is true.
     *
     * The sessions' files are looked at in the order of their names; any
     * other file of the folder, a write's temporary file among them, is left
     * alone. A session judged refused is read again and judged again under
     * the sessions' lock before its file is removed: one a request renewed
     * meanwhile stays. A file that can't be read, or isn't a session's, is
     * left as it is, one line in PHP's error log naming it, and the pass goes
     * on to the next: one such file never keeps the others from going. A
     * file that can't be removed ends the pass: its folder refuses every
     * removal.
     *
     * @param Closure(array{user_id: string, generation: int, signed_in_at: int, last_request_at: int, browser: string|null, system: string|null, token: string}): bool $refused
     * @throws RuntimeException when the folder can't be read, or a file can't be removed
     */
    public function sweep(Closure $refused, bool $dryRun = false): int
    {
        $removed = 0;
        foreach ($this->files() as $file) {
            if ($removed >= self::SWEEP_MOST) {
                break;
            }
            $session = $this->passing($file);
            if ($session === null || !$refused($session)) {
                continue;
            }
            if ($dryRun) {
                $removed++;
                continue;
            }
            $removed += $this->locked(function () use ($file, $refused): int {
                $again = $this->passing($file);
                if ($again === null || !$refused($again)) {
                    return 0;
                }
                Files::remove($file);
                return 1;
            });
        }
        return $removed;
    }

    /**
     * Returns how many session files the sessions' folder holds.
     *
     * @throws RuntimeException when the folder can't be read
     */
    public function count(): int
    {
        return count($this->files());
    }

    /**
     * Returns the paths of the sessions' files, in the order of their names: each file of the sessions' folder named as a session's is, and no other, a write's temporary file among them; none while the folder isn't there.
     *
     * @return list<string>
     * @throws RuntimeException when the folder can't be read
     */
    private function files(): array
    {
        $folder = $this->folder . '/' . self::FOLDER;
        if (!Files::present($folder)) {
            return [];
        }
        $names = is_dir($folder . '/.') ? @scandir($folder) : false;
        if ($names === false) {
            Files::stop('the sessions\' folder ' . Files::name($folder) . ' can\'t be read.');
        }
        $files = [];
        foreach ($names as $name) {
            if (preg_match('/^[0-9a-f]{64}\.json\z/', $name) === 1) {
                $files[] = $folder . '/' . $name;
            }
        }
        return $files;
    }

    /**
     * Returns a session's file as the sweep and all() read it: the session, or null when the file is gone, can't be read, or isn't a session's, which leaves the file to whoever runs the server.
     *
     * What can't be read is said in PHP's error log by Files, naming the
     * file and what is wrong; the file is then passed by. A request that
     * carries that session's cookie still stops: find() reads it as ever.
     *
     * @return array<string, mixed>|null
     */
    private function passing(string $file): ?array
    {
        try {
            return Files::read($file, $this->shape());
        } catch (RuntimeException) {
            return null;
        }
    }

    /**
     * Returns the path of the file of the session an id names, or null when the id isn't an id's shape: its SHA-256, in hexadecimal, in the sessions' folder.
     */
    private function file(#[\SensitiveParameter] string $id): ?string
    {
        if (preg_match('/^[0-9a-f]{' . (2 * self::BYTES) . '}\z/', $id) !== 1) {
            return null;
        }
        return $this->folder . '/' . self::FOLDER . '/' . hash('sha256', $id) . '.json';
    }

    /**
     * Runs a piece of work under the sessions' lock, and returns what it returns.
     *
     * @template T
     * @param Closure(): T $work
     * @return T
     * @throws RuntimeException when the lock can't be taken, or the work throws it
     */
    private function locked(Closure $work): mixed
    {
        return Files::locked($this->folder . '/' . self::LOCK, $work);
    }

    private function shape(): Schema
    {
        return $this->shape ??= new Schema(self::SHAPE, 'a session\'s file');
    }
}
