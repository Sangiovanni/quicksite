<?php
/**
 * The example's contacts: each account's own list of the people it has
 * brought onto a project, one file a person, their one reader and their one
 * writer.
 */

declare(strict_types=1);

namespace QuickSite\UserExamples;

use Closure;
use QuickSite\Schema;
use QuickSite\UserRecognition;
use RuntimeException;

/**
 * Keeps, for each account, the people it has already found and named to a project, so that nobody types the same exact name again.
 *
 * Inviting somebody takes their whole display name, or their user id where the
 * search is off; display names are not unique, so the right account is then
 * picked by its opaque user id. A
 * list of the people one works with removes the typing, never the search:
 * somebody who is not on it is still found the same way.
 *
 * THE INVARIANT, BUILT RATHER THAN CHECKED. A list only ever holds what its
 * owner put there. It is a personal list, never a directory: the search is by
 * a whole name, so that it can't be used to collect who has an account, and a
 * list that could browse, complete or check an account would undo that. So
 * nothing is looked up when a person is added, and nothing when a list is
 * read: this class is never handed the accounts.
 *
 * That an id is NOT checked when it is added is the whole design. A refusal
 * for an id no account has would tell anyone whether an id they guessed is an
 * account's; so would a name read again at each reading (add a guess, read the
 * list, see whether a name came back). A pair kept as it was given and handed
 * back as it was kept can tell nothing its owner didn't already know. The
 * cost is that a contact's name goes stale when they change it: adding them
 * again, under the name they have then, writes the new one.
 *
 * A deleted account leaves every list, by a pass over them at that deletion
 * (forget()). An id no account has can still be on one: written by hand, added
 * in the moment of the deletion, or left by a file that could not be written
 * then. Inviting it is refused, which whoever invites is told whatever their
 * list holds, and the panel takes it off then.
 *
 * Each file is `<data folder>/contacts/<SHA-256 of its owner's user id>.json`,
 * the most recently added person first; a person with no contact has none. They
 * are out of the accounts' file, which every request reads. One lock serves
 * them all: a change holds it for one small file.
 */
final class Contacts
{
    /** The folder of the lists, in the example's data folder. */
    public const FOLDER = 'contacts';

    /** How many people one list holds at most: far more than anybody works with, and a bound to what one account can write. */
    public const MOST = 200;

    /** The lock file, next to the folder. */
    private const LOCK = 'contacts.lock';

    /** The shape of a list. */
    public const SHAPE = [
        'type' => 'object',
        'required' => ['contacts'],
        'properties' => [
            'contacts' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'required' => ['user_id', 'name', 'added'],
                    'properties' => [
                        'user_id' => UserRecognition::USER_ID,
                        'name' => UserRecognition::DISPLAY_NAME,
                        'added' => ['type' => 'string', 'pattern' => '^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z\z'],
                    ],
                    'additionalProperties' => false,
                ],
            ],
        ],
        'additionalProperties' => false,
    ];

    private ?Schema $shape = null;

    /**
     * @param string $folder the example's data folder
     * @param Closure(): int $clock the time now, in whole seconds since 1970-01-01 UTC
     */
    public function __construct(private readonly string $folder, private readonly Closure $clock)
    {
    }

    /**
     * Returns a person's own list, the most recently added first.
     *
     * @return list<array{user_id: string, name: string, added: string}>
     * @throws RuntimeException when it can't be read, or isn't a list of contacts
     */
    public function of(string $ownerId): array
    {
        return $this->read($this->file($ownerId));
    }

    /**
     * Puts somebody at the head of a person's own list, under the name given; somebody already there takes the new name. Returns the list then, or null when it is full, nothing written.
     *
     * @param Closure(): bool $still whether the list's owner still has an account, asked under the lock: a list is never made for an account being deleted
     * @return list<array{user_id: string, name: string, added: string}>|false|null false when the owner has no account any more
     * @throws RuntimeException when the list can't be read or written, or the lock taken
     */
    public function add(string $ownerId, string $userId, string $name, Closure $still): array|false|null
    {
        Files::folder(dirname($this->folder));
        Files::folder($this->folder);
        return Files::locked($this->folder . '/' . self::LOCK, function () use ($ownerId, $userId, $name, $still): array|false|null {
            if (!$still()) {
                return false;
            }
            Files::folder($this->folder . '/' . self::FOLDER);
            $file = $this->file($ownerId);
            $kept = self::without($this->read($file), $userId);
            if (count($kept) >= self::MOST) {
                return null;
            }
            array_unshift($kept, ['user_id' => $userId, 'name' => $name, 'added' => gmdate('Y-m-d\TH:i:s\Z', ($this->clock)())]);
            Files::write($file, ['contacts' => $kept]);
            return $kept;
        });
    }

    /**
     * Takes somebody off a person's own list, and returns the list then: the same answer whether they were on it or not, and nothing written when they were not.
     *
     * @return list<array{user_id: string, name: string, added: string}>
     * @throws RuntimeException as add() does
     */
    public function remove(string $ownerId, string $userId): array
    {
        $file = $this->file($ownerId);
        if (!Files::present($file)) {
            return [];
        }
        return Files::locked($this->folder . '/' . self::LOCK, fn (): array => $this->taken($file, $userId));
    }

    /**
     * Removes a deleted account's own list, and takes it off every other: one that can't be read or written is named in PHP's error log and left, the others done all the same, so that no list ever keeps an account from being deleted.
     *
     * Each list is read before the lock is taken, which only one that holds
     * the account needs.
     */
    public function forget(string $userId): void
    {
        $folder = $this->folder . '/' . self::FOLDER;
        $lock = $this->folder . '/' . self::LOCK;
        $own = $this->file($userId);
        try {
            if (Files::present($own)) {
                Files::locked($lock, static fn () => Files::remove($own));
            }
        } catch (RuntimeException) {
            // Said in PHP's error log by Files, which names the file: the other lists are next.
        }
        $names = is_dir($folder) ? @scandir($folder) : [];
        if ($names === false) {
            Files::say(Files::name($folder) . ' can\'t be read: a deleted account may still be on a list of contacts.');
            return;
        }
        foreach ($names as $name) {
            if (preg_match('/^[0-9a-f]{64}\.json\z/', $name) !== 1) {
                continue;
            }
            $file = $folder . '/' . $name;
            try {
                if (in_array($userId, array_column($this->read($file), 'user_id'), true)) {
                    Files::locked($lock, fn (): array => $this->taken($file, $userId));
                }
            } catch (RuntimeException) {
                // Said in PHP's error log by Files, which names the file: the next one.
            }
        }
    }

    /**
     * Takes somebody off a list, the lock held: written only when they were on it, and removed once it holds nobody.
     *
     * @return list<array{user_id: string, name: string, added: string}>
     */
    private function taken(string $file, string $userId): array
    {
        $contacts = $this->read($file);
        $kept = self::without($contacts, $userId);
        if ($kept === []) {
            Files::remove($file);
        } elseif (count($kept) !== count($contacts)) {
            Files::write($file, ['contacts' => $kept]);
        }
        return $kept;
    }

    /**
     * @param list<array{user_id: string, name: string, added: string}> $contacts
     * @return list<array{user_id: string, name: string, added: string}>
     */
    private static function without(array $contacts, string $userId): array
    {
        return array_values(array_filter($contacts, static fn (array $contact): bool => $contact['user_id'] !== $userId));
    }

    /**
     * Returns the list a file holds, none while it isn't there.
     *
     * @return list<array{user_id: string, name: string, added: string}>
     */
    private function read(string $file): array
    {
        return Files::read($file, $this->shape ??= new Schema(self::SHAPE, 'a list of contacts'))['contacts'] ?? [];
    }

    private function file(string $ownerId): string
    {
        return $this->folder . '/' . self::FOLDER . '/' . hash('sha256', $ownerId) . '.json';
    }
}
