<?php
/**
 * The first run's setup key: what proves that whoever makes the first account
 * can read a file on the server.
 */

declare(strict_types=1);

namespace QuickSite\UserExamples;

use Closure;
use RuntimeException;

/**
 * The setup key, a file of the example's data folder holding one line: made when the first-run page asks where it is, while no account exists; compared with the key the first run sends; removed once the first account is made.
 *
 * Whoever can read that file has the server's files in hand, which no
 * account they could make outranks: reading it is the authorization. The key
 * is BYTES random bytes in hexadecimal. It is made only when no key is
 * there, and never rewritten while one is: a key that changed at each visit
 * would be stale by the time it was read. It is compared with hash_equals,
 * and never sits in a log line, an answer or an error.
 *
 * Every step holds the key's lock: the first run holds it from the key's
 * check until its account is made and the key removed, so that no key is
 * made in between and two first runs at once make one account.
 */
final class SetupKey
{
    /** The key's file, in the example's data folder. */
    public const FILE = 'setup-key.txt';

    /** How many random bytes the key holds: it is written in hexadecimal, twice as many characters. */
    public const BYTES = 32;

    /** The lock file, next to the key's. */
    private const LOCK = 'setup-key.lock';

    /**
     * @param string $folder the example's data folder, created when the key is first made
     */
    public function __construct(private readonly string $folder)
    {
    }

    /**
     * Runs a piece of work under the key's lock, the data folder created when missing, and returns what it returns.
     *
     * @template T
     * @param Closure(): T $work
     * @return T
     * @throws RuntimeException when the lock can't be taken, or the work throws it
     */
    public function locked(Closure $work): mixed
    {
        Files::folder(dirname($this->folder));
        Files::folder($this->folder);
        return Files::locked($this->folder . '/' . self::LOCK, $work);
    }

    /**
     * Makes the key when no file is there, readable by its owner alone; a file already there is left as it is, whatever it holds. Called under the key's lock.
     *
     * @throws RuntimeException when the file can't be written, or whether it is there can't be told
     */
    public function ensure(): void
    {
        if (!Files::present($this->file())) {
            Files::replace($this->file(), bin2hex(random_bytes(self::BYTES)) . "\n");
        }
    }

    /**
     * Tells whether a key sent is the key made: false when none is made, and for a key of any other shape. The comparison is made even when no key is there, so that "no key" answers in the time of "another key".
     *
     * @throws RuntimeException when the key's file is there and can't be read, or holds no key: whoever runs the server removes it
     */
    public function matches(#[\SensitiveParameter] string $candidate): bool
    {
        $made = $this->read();
        $same = hash_equals($made ?? str_repeat('0', 2 * self::BYTES), trim($candidate));
        return $made !== null && $same;
    }

    /**
     * Removes the key once the first account exists; a file that can't be removed is said in PHP's error log, never the key, and the call goes on: the account is made, and a key left behind opens nothing while an account exists.
     */
    public function remove(): void
    {
        try {
            Files::remove($this->file());
        } catch (RuntimeException) {
            Files::say('the setup key ' . Files::name($this->file()) . ' could not be removed after the first account was made: remove it by hand.');
        }
    }

    /**
     * Returns where the key's file is, counted from the secure folder, which is how the first-run page says it: never the server's own path, which that answer, given before any sign-in, must not tell.
     */
    public function place(): string
    {
        return ltrim((string) preg_replace('/^<secure>/', '', Files::name($this->file())), '/');
    }

    /**
     * Returns the key made, or null when no file is there.
     *
     * @throws RuntimeException when the file is there and can't be read, or holds no key
     */
    private function read(): ?string
    {
        if (!Files::present($this->file())) {
            return null;
        }
        $text = @file_get_contents($this->file());
        $key = is_string($text) ? trim($text) : '';
        if (preg_match('/^[0-9a-f]{' . (2 * self::BYTES) . '}\z/', $key) !== 1) {
            Files::stop(Files::name($this->file()) . ' can\'t be read, or holds no setup key: remove it, and open the first-run page again.');
        }
        return $key;
    }

    private function file(): string
    {
        return $this->folder . '/' . self::FILE;
    }
}
