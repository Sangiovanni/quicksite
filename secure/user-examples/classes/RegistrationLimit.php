<?php
/**
 * Registering's limit: the attempts of each address in a minute, and the
 * accounts made in an hour by everyone together, in one file changed under
 * its lock.
 */

declare(strict_types=1);

namespace QuickSite\UserExamples;

use Closure;
use QuickSite\Schema;
use RuntimeException;

/**
 * Admits an attempt to register, counting it, or refuses it with the seconds to wait.
 *
 * Every attempt counts against its address in the clock's minute, whether
 * or not it makes an account. And each attempt reserves a place in the
 * clock's hour, which only an account made keeps: an attempt that makes
 * none hands its place back, so a burst of failed attempts never fills the
 * hour for everyone, while the attempts still running already hold theirs.
 * Both are decided in one locked step, for the reason the sign-in's limit
 * gives. A refusal writes nothing. An address is kept as a SHA-256, and
 * dropped an hour after its last attempt.
 *
 * A file that can't be read or written makes the attempt wait, as the
 * sign-in's does, and go ahead with no place reserved.
 */
final class RegistrationLimit
{
    /** The limit's file, in the example's data folder. */
    public const FILE = 'registration-limits.json';

    /** The lock file, next to it. */
    private const LOCK = 'registration-limits.lock';

    /** The shape of the file: the addresses' counts and the hour's. */
    private const SHAPE = ['type' => ['object', 'array']];

    /**
     * @param string $folder the example's data folder
     * @param int $perAddressPerMinute the attempts one address may make in a minute; 0 for no limit
     * @param int $perHour the accounts registering may make in an hour; 0 for no limit
     * @param Closure(): int $clock the time now, in whole seconds since 1970-01-01 UTC
     * @param Closure(string): void $broken what is done when the file can't be used: said, then waited for
     */
    public function __construct(
        private readonly string $folder,
        private readonly int $perAddressPerMinute,
        private readonly int $perHour,
        private readonly Closure $clock,
        private readonly Closure $broken,
    ) {
    }

    /**
     * Admits one attempt from an address, counting it, or refuses it.
     *
     * Returns `wait`, 0 when admitted or the seconds to wait, nothing
     * counted; and `hour`, the hour the attempt's place was reserved in,
     * which release() hands back, or null when none was.
     *
     * @return array{wait: int, hour: int|null}
     */
    public function admit(string $address): array
    {
        $key = ClientAddress::key($address);
        $now = ($this->clock)();
        try {
            return $this->change($now, function (array $data) use ($key, $now): array {
                $minute = intdiv($now, 60);
                $hour = intdiv($now, 3600);
                $held = $data['ips'][$key] ?? null;
                $count = is_array($held) && (int) ($held['minute'] ?? -1) === $minute ? (int) ($held['count'] ?? 0) : 0;
                $made = (int) ($data['global']['hour'] ?? -1) === $hour ? (int) ($data['global']['count'] ?? 0) : 0;
                if ($this->perAddressPerMinute > 0 && $count >= $this->perAddressPerMinute) {
                    return [null, ['wait' => 60 - $now % 60, 'hour' => null]];
                }
                if ($this->perHour > 0 && $made >= $this->perHour) {
                    return [null, ['wait' => 3600 - $now % 3600, 'hour' => null]];
                }
                $data['ips'][$key] = ['minute' => $minute, 'count' => $count + 1, 'last' => $now];
                $data['global'] = ['hour' => $hour, 'count' => $made + 1];
                return [$data, ['wait' => 0, 'hour' => $hour]];
            });
        } catch (RuntimeException) {
            ($this->broken)('registration');
            return ['wait' => 0, 'hour' => null];
        }
    }

    /**
     * Hands back the place admit() reserved in an hour, because the attempt made no account; a place reserved in an hour that has since turned is left alone, and so is the address's count: every attempt counts.
     */
    public function release(?int $hour): void
    {
        if ($hour === null) {
            return;
        }
        try {
            $this->change(($this->clock)(), static function (array $data) use ($hour): array {
                if ((int) ($data['global']['hour'] ?? -1) !== $hour || (int) ($data['global']['count'] ?? 0) <= 0) {
                    return [null, null];
                }
                $data['global']['count'] = (int) $data['global']['count'] - 1;
                return [$data, null];
            });
        } catch (RuntimeException) {
            // A place that could not be handed back ends with its hour.
        }
    }

    /**
     * Changes the limit's file under its lock: the change receives its two parts and returns them as they must be written, or null to write nothing, with its answer; an address idle for an hour is dropped as the file is written.
     *
     * @param Closure(array{ips: array<string, mixed>, global: array<string, mixed>}): array{0: ?array<string, mixed>, 1: mixed} $change
     * @throws RuntimeException when the file can't be read or written, or its lock taken
     */
    private function change(int $now, Closure $change): mixed
    {
        Files::folder(dirname($this->folder));
        Files::folder($this->folder);
        $file = $this->folder . '/' . self::FILE;
        return Files::locked($this->folder . '/' . self::LOCK, static function () use ($now, $change, $file): mixed {
            $data = Files::read($file, new Schema(self::SHAPE, 'a registration limit file')) ?? [];
            $data = ['ips' => is_array($data['ips'] ?? null) ? $data['ips'] : [], 'global' => is_array($data['global'] ?? null) ? $data['global'] : []];
            [$written, $answer] = $change($data);
            if ($written !== null) {
                foreach ($written['ips'] as $key => $entry) {
                    if (!is_array($entry) || (int) ($entry['last'] ?? 0) < $now - 3600) {
                        unset($written['ips'][$key]);
                    }
                }
                Files::write($file, ['ips' => $written['ips'] === [] ? new \stdClass() : $written['ips'], 'global' => $written['global'] === [] ? new \stdClass() : $written['global']]);
            }
            return $answer;
        });
    }
}
