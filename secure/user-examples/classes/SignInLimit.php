<?php
/**
 * The sign-in's limit: what makes guessing a password expensive. Two counts
 * in one file, changed in one locked step before any credential is checked.
 */

declare(strict_types=1);

namespace QuickSite\UserExamples;

use Closure;
use QuickSite\Schema;
use RuntimeException;

/**
 * Counts the attempts to sign in, per username and per address, and tells an attempt to go ahead or to wait.
 *
 * The username's count: FREE attempts, then a wait that doubles from
 * FIRST_WAIT seconds to MAX_WAIT at most, started by the attempt that
 * crosses the line, which is itself admitted. The address's: a window
 * opened by its first counted attempt, holding at most a number of
 * attempts; past them every attempt from that address is refused until the
 * window ends, whatever username it names. Either count refusing refuses.
 * The same count serves a password change and an account's deletion, whose
 * password check is a guess like any other.
 *
 * An attempt is counted when it is admitted, under the file's lock, before
 * anything is verified: a limit that read the count, checked the password
 * and only then recorded the failure would let through every attempt that
 * arrives while the others are still being checked. A success gives back
 * its username's every attempt, and to its address its own attempt alone,
 * so that a machine holding one valid account cannot sign in again and
 * again to wipe its guesses at the others. A refusal writes nothing.
 *
 * A username is counted whether or not an account has it, so a wait tells
 * nothing of which usernames exist. Each key is kept as a SHA-256, never in
 * clear; an entry is dropped once idle for IDLE seconds.
 *
 * A file that can't be read or written neither refuses nor admits at once:
 * the attempt waits BROKEN_WAIT seconds and goes ahead, said each time, so
 * that a broken file locks nobody out and leaves guessing no faster than
 * one attempt per wait.
 */
final class SignInLimit
{
    /** The limit's file, in the example's data folder. */
    public const FILE = 'sign-in-limits.json';

    /** The attempts of a username before its first wait: the last of them starts it. */
    public const FREE = 5;

    /** The first wait, in seconds: each attempt admitted after it doubles it. */
    public const FIRST_WAIT = 30;

    /** The longest wait, in seconds. */
    public const MAX_WAIT = 3600;

    /** How long an entry is kept after its last use, in seconds: a day. */
    public const IDLE = 86400;

    /** The seconds an attempt waits while the file can't be read or written. */
    public const BROKEN_WAIT = 2;

    /** The lock file, next to the limit's file. */
    private const LOCK = 'sign-in-limits.lock';

    /** The shape of the file: entries by their key, each a small object of counts and times. */
    private const SHAPE = ['type' => ['object', 'array']];

    /**
     * @param string $folder the example's data folder
     * @param int $perAddress the attempts one address may fail in a window; 0 for no limit per address
     * @param int $windowSeconds the window, in seconds; 0 for no limit per address
     * @param Closure(): int $clock the time now, in whole seconds since 1970-01-01 UTC
     * @param Closure(string): void $broken what is done when the file can't be used: said, then waited for
     */
    public function __construct(
        private readonly string $folder,
        private readonly int $perAddress,
        private readonly int $windowSeconds,
        private readonly Closure $clock,
        private readonly Closure $broken,
    ) {
    }

    /**
     * Admits one attempt for a username from an address, counting it, or refuses it.
     *
     * Returns `wait`, 0 when the attempt may go ahead, already counted as a
     * failure, or the seconds the caller must still wait, nothing counted;
     * `starts`, the wait an admitted attempt starts, which its refusal says
     * so that the next attempt is not the first to hear of it; and
     * `counted`, the address window the attempt was counted in, which
     * clear() hands back.
     *
     * @return array{wait: int, starts: int, counted: array{0: string, 1: int}|null}
     */
    public function admit(string $identifier, string $address): array
    {
        $key = self::key($identifier);
        $addressKey = $this->perAddress > 0 && $this->windowSeconds > 0 ? 'ip:' . ClientAddress::key($address) : null;
        $now = ($this->clock)();
        try {
            return $this->change($now, function (array $data) use ($key, $addressKey, $now): array {
                $entry = is_array($data[$key] ?? null) ? $data[$key] : [];
                $wait = max(0, (int) ($entry['until'] ?? 0) - $now);
                $open = null;
                if ($addressKey !== null) {
                    $held = is_array($data[$addressKey] ?? null) ? $data[$addressKey] : [];
                    $start = (int) ($held['start'] ?? 0);
                    $open = $start > 0 && $now < $start + $this->windowSeconds
                        ? ['start' => $start, 'fails' => max(0, (int) ($held['fails'] ?? 0))]
                        : ['start' => $now, 'fails' => 0];
                    if ($open['fails'] >= $this->perAddress) {
                        $wait = max($wait, $open['start'] + $this->windowSeconds - $now);
                    }
                }
                if ($wait > 0) {
                    return [null, ['wait' => $wait, 'starts' => 0, 'counted' => null]];
                }
                $fails = (int) ($entry['fails'] ?? 0) + 1;
                $starts = self::wait($fails);
                $data[$key] = ['fails' => $fails, 'last' => $now, 'until' => $starts > 0 ? $now + $starts : 0];
                $counted = null;
                if ($open !== null && $addressKey !== null) {
                    $open['fails']++;
                    $data[$addressKey] = ['fails' => $open['fails'], 'start' => $open['start'], 'ends' => $open['start'] + $this->windowSeconds, 'last' => $now];
                    if ($open['fails'] >= $this->perAddress) {
                        $starts = max($starts, $open['start'] + $this->windowSeconds - $now);
                    }
                    $counted = [$addressKey, $open['start']];
                }
                return [$data, ['wait' => 0, 'starts' => $starts, 'counted' => $counted]];
            });
        } catch (RuntimeException) {
            ($this->broken)('sign-in');
            return ['wait' => 0, 'starts' => 0, 'counted' => null];
        }
    }

    /**
     * Clears a username's count once an attempt succeeded: its own admitted attempt and every failure before it. Its address gets back that one attempt alone, and only inside the window it was counted in.
     *
     * @param array{0: string, 1: int}|null $counted what admit() answered for the attempt
     */
    public function clear(string $identifier, ?array $counted): void
    {
        $key = self::key($identifier);
        try {
            $this->change(($this->clock)(), static function (array $data) use ($key, $counted): array {
                unset($data[$key]);
                if ($counted !== null) {
                    [$addressKey, $start] = $counted;
                    $held = $data[$addressKey] ?? null;
                    if (is_array($held) && (int) ($held['start'] ?? 0) === $start && (int) ($held['fails'] ?? 0) > 0) {
                        $data[$addressKey]['fails'] = (int) $held['fails'] - 1;
                    }
                }
                return [$data, null];
            });
        } catch (RuntimeException) {
            // The attempt succeeded all the same: a count that could not be cleared ends by itself.
        }
    }

    /**
     * Returns the wait a number of attempts admitted leads to, in seconds: none under FREE; FIRST_WAIT at FREE, doubled at each attempt after it, MAX_WAIT at most.
     */
    public static function wait(int $attempts): int
    {
        if ($attempts < self::FREE) {
            return 0;
        }
        return (int) min(self::MAX_WAIT, self::FIRST_WAIT * (2 ** min(20, $attempts - self::FREE)));
    }

    /**
     * Returns how a username is kept: the SHA-256 of its lowercase form, so that one username is counted once however its case is typed.
     */
    private static function key(string $identifier): string
    {
        return hash('sha256', strtolower($identifier));
    }

    /**
     * Changes the limit's file under its lock: the change receives the entries and returns them as they must be written, or null to write nothing, with its answer; an entry idle for more than IDLE seconds is dropped as the file is written.
     *
     * @param Closure(array<string, mixed>): array{0: ?array<string, mixed>, 1: mixed} $change
     * @throws RuntimeException when the file can't be read or written, or its lock taken
     */
    private function change(int $now, Closure $change): mixed
    {
        Files::folder(dirname($this->folder));
        Files::folder($this->folder);
        $file = $this->folder . '/' . self::FILE;
        return Files::locked($this->folder . '/' . self::LOCK, static function () use ($now, $change, $file): mixed {
            $data = Files::read($file, new Schema(self::SHAPE, 'a sign-in limit file')) ?? [];
            [$written, $answer] = $change($data);
            if ($written !== null) {
                foreach ($written as $key => $entry) {
                    $lastUse = is_array($entry) ? max((int) ($entry['last'] ?? 0), (int) ($entry['until'] ?? 0), (int) ($entry['ends'] ?? 0)) : 0;
                    if ($lastUse < $now - self::IDLE) {
                        unset($written[$key]);
                    }
                }
                Files::write($file, $written === [] ? new \stdClass() : $written);
            }
            return $answer;
        });
    }
}
