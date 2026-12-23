<?php
/**
 * The search's limit: how many times each person may search the accounts by
 * a name in a window, in one file changed under its lock.
 */

declare(strict_types=1);

namespace QuickSite\UserExamples;

use Closure;
use QuickSite\Schema;
use RuntimeException;

/**
 * Admits a search for somebody by their display name, counting it, or refuses it with the seconds to wait.
 *
 * The search answers a user id for a whole name. Inviting a team takes a
 * handful; collecting who has an account takes thousands, and this is what
 * they meet. Each search counts, whatever it finds, an empty answer
 * included, against the person who asks, by their user id: a window opened
 * by their first one holds at most a number of them, and the next is refused
 * until it ends. It is decided and written in one locked step, so that
 * searches sent together get no more than what is left. A refusal writes
 * nothing. A person is kept as a SHA-256, and dropped once their window is
 * over.
 *
 * A file that can't be read or written makes the search wait, as the
 * sign-in's and the registration's do, and go ahead.
 */
final class LookupLimit
{
    /** The limit's file, in the example's data folder. */
    public const FILE = 'lookup-limits.json';

    /** The lock file, next to it. */
    private const LOCK = 'lookup-limits.lock';

    /** The shape of the file: each person's window, by their key. */
    private const SHAPE = ['type' => ['object', 'array']];

    /**
     * @param string $folder the example's data folder
     * @param int $most the searches one person may make in a window; 0 for no limit
     * @param int $windowSeconds the window, in seconds; 0 for no limit
     * @param Closure(): int $clock the time now, in whole seconds since 1970-01-01 UTC
     * @param Closure(string): void $broken what is done when the file can't be used: said, then waited for
     */
    public function __construct(
        private readonly string $folder,
        private readonly int $most,
        private readonly int $windowSeconds,
        private readonly Closure $clock,
        private readonly Closure $broken,
    ) {
    }

    /**
     * Admits one search by a person, counting it, or refuses it, nothing counted: 0 when admitted, or the seconds until their window ends.
     */
    public function admit(string $userId): int
    {
        if ($this->most <= 0 || $this->windowSeconds <= 0) {
            return 0;
        }
        $key = hash('sha256', $userId);
        $now = ($this->clock)();
        try {
            return $this->change($now, function (array $windows) use ($key, $now): array {
                $window = $windows[$key] ?? ['start' => $now, 'count' => 0];
                if ($window['count'] >= $this->most) {
                    return [null, $window['start'] + $this->windowSeconds - $now];
                }
                $window['count']++;
                $windows[$key] = $window;
                return [$windows, 0];
            });
        } catch (RuntimeException) {
            ($this->broken)('lookup');
            return 0;
        }
    }

    /**
     * Changes the limit's file under its lock: the change receives the windows still open, a start in the future being none (a clock set back), and returns them as they must be written, or null to write nothing, with its answer.
     *
     * @param Closure(array<string, array{start: int, count: int}>): array{0: ?array<string, array{start: int, count: int}>, 1: int} $change
     * @throws RuntimeException when the file can't be read or written, or its lock taken
     */
    private function change(int $now, Closure $change): int
    {
        Files::folder(dirname($this->folder));
        Files::folder($this->folder);
        return Files::locked($this->folder . '/' . self::LOCK, function () use ($now, $change): int {
            $file = $this->folder . '/' . self::FILE;
            $open = [];
            foreach (Files::read($file, new Schema(self::SHAPE, 'a search limit file')) ?? [] as $key => $window) {
                $start = is_array($window) ? (int) ($window['start'] ?? 0) : 0;
                if ($start > 0 && $start <= $now && $now < $start + $this->windowSeconds) {
                    $open[(string) $key] = ['start' => $start, 'count' => max(0, (int) ($window['count'] ?? 0))];
                }
            }
            [$written, $answer] = $change($open);
            if ($written !== null) {
                Files::write($file, $written);
            }
            return $answer;
        });
    }
}
