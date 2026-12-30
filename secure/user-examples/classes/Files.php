<?php
/**
 * The example's way with files: whether one is there, never guessed; a data
 * file read whole and replaced whole; a piece of work run under a lock; and a
 * fault said in PHP's error log, then the call stopped.
 */

declare(strict_types=1);

namespace QuickSite\UserExamples;

use Closure;
use QuickSite\Schema;
use RuntimeException;
use Throwable;

/**
 * Reads and writes the example's files, never guessing: a file counts as absent only when it surely is, and any fault writes one line in PHP's error log, naming the file and what is wrong, never a value, then stops the call.
 *
 * The engine keeps nothing of what an implementation throws but its class
 * and where: the line in PHP's error log is how whoever runs the server
 * learns which file is wrong, and why. A file is named from the secure
 * folder, `<secure>/…`, whatever that folder is called on the server.
 */
final class Files
{
    /** The prefix of every line the example writes in PHP's error log. */
    private const SAYS = 'QuickSite, the example of the user interface: ';

    /** What repairs a file or a folder PHP's account may not use, ending the line that names it. */
    private const REPAIR = ' On a Linux server, sudo ./setup.sh gives PHP\'s account its data folders, and what it reads.';

    /** How long a lock is waited for, in seconds: past it the call stops, so a lock left held never hangs a request for good. */
    private const LOCK_WAIT = 10;

    /**
     * How long a rename Windows refuses is tried again, in seconds: there, a file somebody reads at that very moment can't be replaced, and one being replaced can't be opened.
     *
     * Each lasts a few milliseconds at most. Elsewhere neither happens, and what is refused once is refused for good.
     */
    private const REPLACE_WAIT = 1;

    /** How many times more a file that is there and that Windows doesn't open is read, a short wait before each, before it can't be read. */
    private const READ_AGAIN = 10;

    /** The secure folder, from which name() spells a path; none until an implementation is built. */
    private static ?string $secure = null;

    /**
     * Tells the secure folder, from which every file is named in a line of PHP's error log.
     */
    public static function within(string $secure): void
    {
        self::$secure = rtrim(str_replace('\\', '/', $secure), '/');
    }

    /**
     * Returns a path as a line of PHP's error log names it: from the secure folder, `<secure>/…`; a path outside it by its last name alone.
     */
    public static function name(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        if (self::$secure !== null && str_starts_with($path, self::$secure . '/')) {
            return '<secure>' . substr($path, strlen(self::$secure));
        }
        return basename($path);
    }

    /**
     * Tells whether something is at a path; a path that can't be told stops the call.
     *
     * A path is surely empty when the folder that would hold it can be
     * searched and doesn't hold it, or when that folder is itself surely
     * missing, the same rule applied up to a folder that can be searched. A
     * folder that can't be searched, or something that is no folder on the
     * way, can't tell: what can't be seen is never taken for what isn't there.
     * Nor is a file that Windows doesn't see while it is being replaced: one
     * that opens is there.
     *
     * @throws RuntimeException when whether it is there can't be told
     */
    public static function present(string $path): bool
    {
        clearstatcache();
        if (file_exists($path) || is_link($path)) {
            return true;
        }
        // Windows may say that a file isn't there at the instant another takes its place, and open it all the same.
        if (PHP_OS_FAMILY === 'Windows' && ($opened = @fopen($path, 'rb')) !== false) {
            fclose($opened);
            return true;
        }
        $folder = dirname($path);
        // A folder ending in /. is searched to be stat'ed: it answers only for a folder that may be searched.
        while (!is_dir($folder . '/.')) {
            if (file_exists($folder) || is_link($folder) || dirname($folder) === $folder) {
                self::stop('whether ' . self::name($path) . ' is there can\'t be told: a folder on its way can\'t be searched, or is no folder.' . self::REPAIR);
            }
            $folder = dirname($folder);
        }
        return false;
    }

    /**
     * Returns what a PHP file returns, the file run in a scope of its own and read as it is now, past the opcode cache; a file that can't be read, or that throws as it loads, stops the call.
     *
     * @throws RuntimeException when it can't be loaded
     */
    public static function load(string $file): mixed
    {
        if (!is_file($file) || !is_readable($file)) {
            self::stop(self::name($file) . ' is not a file that can be read.' . self::REPAIR);
        }
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($file, true);
        }
        try {
            return (static fn (string $file): mixed => require $file)($file);
        } catch (Throwable $thrown) {
            // Its message may quote the file's own text: only its class and line are said.
            self::stop(self::name($file) . ' did not load: ' . get_debug_type($thrown) . ' at line ' . $thrown->getLine() . '.');
        }
    }

    /**
     * Returns the value a JSON file holds, once it fits a shape, or null when the file is surely absent; a file that can't be read, isn't JSON or doesn't fit stops the call.
     *
     * A file removed between the look and the reading is absent too.
     *
     * An object is read as a PHP array by its members' names, so an empty
     * object and an empty list read alike: a shape that takes either says so.
     *
     * @throws RuntimeException when it can't be read, or is refused
     */
    public static function read(string $file, Schema $shape): mixed
    {
        if (!self::present($file)) {
            return null;
        }
        $text = @file_get_contents($file);
        for ($again = PHP_OS_FAMILY === 'Windows' ? self::READ_AGAIN : 0; $text === false && $again > 0; $again--) {
            // The wait comes before the look: by then a file that was being replaced is back, and one that isn't there was removed.
            usleep(1000);
            if (!self::present($file)) {
                return null;
            }
            $text = @file_get_contents($file);
        }
        if ($text === false && !self::present($file)) {
            return null;
        }
        if ($text === false) {
            self::stop(self::name($file) . ' can\'t be read.' . self::REPAIR);
        }
        try {
            $value = json_decode($text, true, 64, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            self::stop(self::name($file) . ' is not JSON.');
        }
        $errors = $shape->check($value);
        if ($errors !== []) {
            $fields = array_values(array_unique(array_map(static fn (array $error): string => $error['field'] === '' ? '""' : $error['field'], $errors)));
            self::stop(self::name($file) . ' is not ' . $shape->name . ': ' . $errors[0]['code'] . ' at ' . implode(', ', array_slice($fields, 0, 5)) . (count($fields) > 5 ? ' and more' : '') . '.');
        }
        return $value;
    }

    /**
     * Writes a value to a JSON file, replacing it whole: to a temporary file beside it, then renamed over it, so that a reader that takes no lock sees the file before or after, never cut short; a file that can't be written stops the call.
     *
     * @throws RuntimeException when it can't be written
     */
    public static function write(string $file, mixed $value): void
    {
        try {
            $text = json_encode($value, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (Throwable $failed) {
            self::stop('the data for ' . self::name($file) . ' can\'t be written as JSON: ' . get_debug_type($failed) . '.');
        }
        self::replace($file, $text . "\n");
    }

    /**
     * Replaces a file's whole text: written to a temporary file beside it, readable by its owner alone, then renamed over it; a file that can't be written stops the call.
     *
     * @throws RuntimeException when it can't be written
     */
    public static function replace(string $file, #[\SensitiveParameter] string $text): void
    {
        $temporary = $file . '.' . bin2hex(random_bytes(6)) . '.tmp';
        $handle = @fopen($temporary, 'x');
        if ($handle === false) {
            self::stop(self::name($file) . ' could not be written: its folder takes no new file.' . self::REPAIR);
        }
        @chmod($temporary, 0600);
        $written = @fwrite($handle, $text);
        $closed = @fclose($handle);
        if ($written !== strlen($text) || !$closed) {
            @unlink($temporary);
            self::stop(self::name($file) . ' could not be written whole.');
        }
        // Windows refuses the rename while another process holds the file open (a reader, a scan): tried again, unless the file is one that may not be written.
        $until = hrtime(true) + self::REPLACE_WAIT * 1_000_000_000;
        while (!($replaced = @rename($temporary, $file)) && PHP_OS_FAMILY === 'Windows' && hrtime(true) < $until) {
            clearstatcache(true, $file);
            if (file_exists($file) && !is_writable($file)) {
                break;
            }
            usleep(random_int(100, 1500));
        }
        if (!$replaced) {
            @unlink($temporary);
            self::stop(self::name($file) . ' could not be replaced.' . self::REPAIR);
        }
    }

    /**
     * Removes a file when it is there; a file that can't be removed stops the call.
     *
     * @throws RuntimeException when it can't be removed, or whether it is there can't be told
     */
    public static function remove(string $file): void
    {
        if (self::present($file) && !@unlink($file) && self::present($file)) {
            self::stop(self::name($file) . ' could not be removed.' . self::REPAIR);
        }
    }

    /**
     * Runs a piece of work under the exclusive lock of a lock file, created when missing and never removed, and returns what it returns; a lock that can't be taken in time stops the call.
     *
     * The lock file is kept: a writer that removed it would let one waiting on
     * it hold a file no longer at its path while the next locked a new one.
     *
     * @template T
     * @param Closure(): T $work
     * @return T
     * @throws RuntimeException when the lock can't be taken, or the work throws it
     */
    public static function locked(string $lock, Closure $work): mixed
    {
        $handle = self::lock($lock);
        try {
            return $work();
        } finally {
            self::unlock($handle);
        }
    }

    /**
     * Takes the exclusive lock of a lock file, created when missing, and returns what holds it, for unlock(): for work that lets it go before its own end. The end of the request lets it go too.
     *
     * @return resource
     * @throws RuntimeException when it can't be taken in time
     */
    public static function lock(string $lock): mixed
    {
        $handle = @fopen($lock, 'c');
        if ($handle === false) {
            self::stop('the lock ' . self::name($lock) . ' could not be opened.' . self::REPAIR);
        }
        $until = microtime(true) + self::LOCK_WAIT;
        while (!flock($handle, LOCK_EX | LOCK_NB)) {
            if (microtime(true) >= $until) {
                fclose($handle);
                self::stop('the lock ' . self::name($lock) . ' could not be taken in ' . self::LOCK_WAIT . ' seconds.');
            }
            usleep(20000);
        }
        return $handle;
    }

    /**
     * Lets a lock go.
     *
     * @param resource $handle what lock() returned
     */
    public static function unlock(mixed $handle): void
    {
        flock($handle, LOCK_UN);
        fclose($handle);
    }

    /**
     * Creates a folder of the example's data when it is missing, for its owner alone; its own folder must be there.
     *
     * @throws RuntimeException when it can't be created, or whether it is there can't be told
     */
    public static function folder(string $folder): void
    {
        if (!self::present($folder) && !@mkdir($folder, 0700) && !is_dir($folder)) {
            self::stop('the folder ' . self::name($folder) . ' could not be created: its own folder must exist, and the server\'s account must be allowed to write in it.' . self::REPAIR);
        }
        if (!is_dir($folder . '/.')) {
            self::stop(self::name($folder) . ' is not a folder that can be searched.' . self::REPAIR);
        }
    }

    /**
     * Returns a key a file gave, quoted on one line as JSON writes it, so that no key can start a line of its own in PHP's error log.
     */
    public static function quote(int|string $key): string
    {
        return (string) json_encode((string) $key, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * Writes one line in PHP's error log, then stops the call.
     *
     * @throws RuntimeException always, its message the line's
     */
    public static function stop(string $what): never
    {
        self::say($what);
        throw new RuntimeException(self::SAYS . $what);
    }

    /**
     * Writes one line in PHP's error log, and goes on: for what whoever runs the server must know of, but no call must stop for.
     */
    public static function say(string $what): void
    {
        error_log(self::SAYS . $what);
    }
}
