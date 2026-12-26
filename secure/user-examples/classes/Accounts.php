<?php
/**
 * The example's accounts: one file, its one reader and its one writer.
 */

declare(strict_types=1);

namespace QuickSite\UserExamples;

use Closure;
use QuickSite\Schema;
use QuickSite\UserRecognition;
use RuntimeException;

/**
 * The accounts, in one file of the example's data folder, read whole and changed only under its lock: two registrations at once never lose one, and two first runs make one account.
 *
 * Each account holds its user id; its display name; its username (login),
 * private to its owner, or null for an account that signs in nowhere here;
 * its password's hash, or null for an account with no password; its
 * generation, raised each time its owner signs out everywhere or changes the
 * password, a session signed in with another being refused; and its status,
 * active or disabled, a disabled account signing in nowhere and its sessions
 * being refused. Nothing else: what a person keeps beside their account, the
 * people they work with for one (Contacts), is in files of its own, which not
 * every request reads.
 *
 * The file is read once per request and kept; a change reads it again under
 * the lock, so that what it changes is what the file holds then.
 */
final class Accounts
{
    /** The accounts' file, in the example's data folder. */
    public const FILE = 'accounts.json';

    /** The lock file, next to it. */
    private const LOCK = 'accounts.lock';

    /** The shape of the file: the accounts, in the order they were made. */
    public const SHAPE = [
        'type' => 'object',
        'required' => ['accounts'],
        'properties' => [
            'accounts' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'required' => ['user_id', 'display_name', 'login', 'password_hash', 'generation', 'status'],
                    'properties' => [
                        'user_id' => UserRecognition::USER_ID,
                        'display_name' => UserRecognition::DISPLAY_NAME,
                        'login' => ['type' => ['string', 'null'], 'pattern' => Logins::SHAPE],
                        'password_hash' => ['type' => ['string', 'null'], 'minLength' => 20, 'maxLength' => 255],
                        'generation' => ['type' => 'integer', 'minimum' => 0],
                        'status' => ['type' => 'string', 'pattern' => '^(active|disabled)\z'],
                    ],
                    'additionalProperties' => false,
                ],
            ],
        ],
        'additionalProperties' => false,
    ];

    /** One reader per data folder and per request, so that every part reads the accounts once and sees each other's changes. */
    private static array $shared = [];

    /** The accounts as last read or written during this request, or null before the first read. */
    private ?array $kept = null;

    private ?Schema $shape = null;

    /** @var resource|null the accounts' lock, while this request holds it for longer than one change (hold()) */
    private mixed $holding = null;

    private function __construct(private readonly string $folder)
    {
    }

    /**
     * Returns the accounts of a data folder: the same reader however often it is asked for in a request.
     */
    public static function at(string $folder): self
    {
        $folder = rtrim(str_replace('\\', '/', $folder), '/');
        return self::$shared[$folder] ??= new self($folder);
    }

    /**
     * Drops what every reader kept: for a process that answers more than one request, each of which reads the accounts as they are then.
     */
    public static function reset(): void
    {
        foreach (self::$shared as $accounts) {
            $accounts->kept = null;
        }
    }

    /**
     * Returns every account, in the order they were made: none while the file isn't there.
     *
     * @return list<array{user_id: string, display_name: string, login: string|null, password_hash: string|null, generation: int, status: string}>
     * @throws RuntimeException when the file can't be read, or isn't an accounts file
     */
    public function all(): array
    {
        return $this->kept ??= $this->read();
    }

    /**
     * Returns every account as the file holds them now, read again: for a decision that must not rest on what was read earlier in the request.
     *
     * @return list<array<string, mixed>>
     * @throws RuntimeException as all() does
     */
    public function fresh(): array
    {
        $this->kept = null;
        return $this->all();
    }

    /**
     * Returns the account a user id names, or null.
     *
     * @throws RuntimeException as all() does
     */
    public function find(string $userId): ?array
    {
        foreach ($this->all() as $account) {
            if ($account['user_id'] === $userId) {
                return $account;
            }
        }
        return null;
    }

    /**
     * Returns the account that signs in with a username, typed in any case, or null: an account with no username is never found.
     *
     * @throws RuntimeException as all() does
     */
    public function byLogin(string $login): ?array
    {
        $login = Logins::typed($login);
        if ($login === '') {
            return null;
        }
        foreach ($this->all() as $account) {
            if ($account['login'] !== null && hash_equals($account['login'], $login)) {
                return $account;
            }
        }
        return null;
    }

    /**
     * Changes the accounts under their lock, the data folder created when missing: the change receives them as the file holds them then and returns the accounts to write, or null to write nothing, with its answer; returns the answer.
     *
     * @template T
     * @param Closure(list<array<string, mixed>>): array{0: ?list<array<string, mixed>>, 1: T} $change
     * @return T
     * @throws RuntimeException when the lock can't be taken, or the file read or written
     */
    public function change(Closure $change): mixed
    {
        $run = function () use ($change): mixed {
            $this->kept = null;
            $accounts = $this->read();
            [$written, $answer] = $change($accounts);
            if ($written !== null) {
                $written = array_values($written);
                $errors = $this->shape()->check(['accounts' => $written]);
                if ($errors !== []) {
                    Files::stop('the accounts to write do not fit ' . $this->shape()->name . ': ' . $errors[0]['code'] . ' at ' . $errors[0]['field'] . '.');
                }
                Files::write($this->folder . '/' . self::FILE, ['accounts' => $written]);
                $accounts = $written;
            }
            $this->kept = $accounts;
            return $answer;
        };
        return $this->holding !== null ? $run() : Files::locked($this->lock(), $run);
    }

    /**
     * Takes the accounts' lock for a decision made of several steps, and returns what lets it go, which may be called twice. change() knows that this request holds it, and doesn't wait for it.
     *
     * Everybody else's change waits meanwhile, up to the time a lock is waited
     * for: nothing slow is done under it.
     *
     * @return Closure(): void
     * @throws RuntimeException when it can't be taken
     */
    public function hold(): Closure
    {
        $this->holding = Files::lock($this->lock());
        $this->kept = null;
        return function (): void {
            if ($this->holding !== null) {
                $handle = $this->holding;
                $this->holding = null;
                Files::unlock($handle);
            }
        };
    }

    /**
     * Returns the lock file, the folder that holds it created when missing.
     */
    private function lock(): string
    {
        Files::folder(dirname($this->folder));
        Files::folder($this->folder);
        return $this->folder . '/' . self::LOCK;
    }

    /**
     * Draws a user id: usr_ and 32 hexadecimal characters, from 16 random bytes.
     */
    public static function userId(): string
    {
        return 'usr_' . bin2hex(random_bytes(16));
    }

    /**
     * Returns the accounts the file holds, or none while it isn't there.
     *
     * @return list<array<string, mixed>>
     */
    private function read(): array
    {
        $file = Files::read($this->folder . '/' . self::FILE, $this->shape());
        $accounts = $file === null ? [] : $file['accounts'];
        $seen = [];
        foreach ($accounts as $account) {
            if (isset($seen[$account['user_id']])) {
                Files::stop(Files::name($this->folder . '/' . self::FILE) . ' is wrong: it holds a user id twice.');
            }
            $seen[$account['user_id']] = true;
        }
        return $accounts;
    }

    private function shape(): Schema
    {
        return $this->shape ??= new Schema(self::SHAPE, 'an accounts file');
    }
}
