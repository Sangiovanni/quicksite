<?php
/**
 * The example's roles: the six there are, in order, and the categories of
 * commands each grants, as the shipped file and the deployer's give them; and
 * what an agent may be given at all.
 */

declare(strict_types=1);

namespace QuickSite\UserExamples;

use QuickSite\People;
use RuntimeException;

/**
 * The roles a person may hold in a project, and what each grants: the six and their order are fixed here; the categories each grants are read from the shipped file, each list replaced by the deployer's file's when it gives one, both files checked whole.
 *
 * Each file returns an array of lists of categories' names, by key: the
 * roles; signed_in, which is no role but everyone signed in, for what
 * concerns no project; and agents, which is none either, but what an agent, a
 * program that calls for a person, may be given at all: a role grants it the
 * categories of its own list that are in that one too. The shipped file gives
 * every key; the deployer's, when
 * it is there, any of them. The owner's role is always given every category,
 * '*', and no other key may be. A key unknown, or another value, in either
 * file, stops the call, and PHP's error log names the file and the key, never
 * the value. A deployer's file that can't be told there or absent, or can't
 * be read, stops the call too: it never gives way to the shipped one.
 */
final class Roles
{
    /** The shipped file, in the example's folder: read as the lists that apply. */
    public const SHIPPED = 'settings/roles.php.example';

    /** The deployer's file, in their own folder. */
    public const DEPLOYER = 'settings/roles.php';

    /** The roles, the lowest first: their order is their rank. */
    public const NAMES = ['viewer', 'editor', 'designer', 'developer', 'admin', self::OWNER];

    /** The role a project's owner holds, one person in each project: the highest, which grants everything. */
    public const OWNER = 'owner';

    /** The key of what everyone signed in may run that concerns no project: it is no role. */
    public const SIGNED_IN = 'signed_in';

    /** The key of what an agent may be given at all, whatever its role: it is no role. A category missing from it is no agent's, one the engine gains later included. */
    public const AGENTS = 'agents';

    /** The categories that had another name: what a deployer's file still calls by it is told the new one, and grants nothing by the old. */
    public const RENAMED = ['asset.write' => 'media.write'];

    /** What the owner's role is given in place of a list: every category, one added later included. */
    public const EVERY_CATEGORY = '*';

    /**
     * @param array<string, list<string>|string> $lists what each key is given: signed_in and agents, then the roles, the lowest first
     * @param list<string> $deployers the keys whose list the deployer's file gives
     */
    private function __construct(private readonly array $lists, private readonly array $deployers)
    {
    }

    /**
     * Returns the roles as the two files give them: the deployer's file's list when it gives one, the shipped file's otherwise.
     *
     * @param string|null $deployerFile the deployer's file, which may be absent; null for the roles as shipped
     * @throws RuntimeException when a file is wrong, or can't be read, or whether the deployer's is there can't be told
     */
    public static function read(string $shippedFile, ?string $deployerFile): self
    {
        $given = self::checked($shippedFile);
        foreach ([self::SIGNED_IN, self::AGENTS, ...self::NAMES] as $key) {
            if (!array_key_exists($key, $given)) {
                Files::stop('the roles file ' . Files::name($shippedFile) . ' is wrong: it gives nothing to the key ' . $key . '.');
            }
        }
        $own = $deployerFile !== null && Files::present($deployerFile) ? self::checked($deployerFile) : [];
        $given = $own + $given;
        $lists = [];
        foreach ([self::SIGNED_IN, self::AGENTS, ...self::NAMES] as $key) {
            $lists[$key] = $given[$key];
        }
        return new self($lists, array_map(strval(...), array_keys($own)));
    }

    /**
     * Tells whether a role grants a category: the owner's grants every one, and what is no role grants none.
     */
    public function grants(string $role, string $category): bool
    {
        if (self::rank($role) === 0) {
            return false;
        }
        $list = $this->lists[$role];
        return $list === self::EVERY_CATEGORY || in_array($category, $list, true);
    }

    /**
     * Tells whether everyone signed in is given a category that concerns no project.
     */
    public function signedIn(string $category): bool
    {
        return in_array($category, $this->lists[self::SIGNED_IN], true);
    }

    /**
     * Tells whether an agent may be given a category at all: what its role grants besides is no agent's.
     */
    public function agents(string $category): bool
    {
        return in_array($category, $this->lists[self::AGENTS], true);
    }

    /**
     * Returns the names the deployer's file gives that are no category of the engine's, each with the keys that give it: each grants nothing. The shipped file is not looked at.
     *
     * @param list<string> $categories every category the engine has
     * @return array<string, list<string>>
     */
    public function unknown(array $categories): array
    {
        $unknown = [];
        foreach ($this->deployers as $key) {
            if ($key !== self::OWNER) {
                foreach (array_diff($this->lists[$key], $categories) as $name) {
                    $unknown[$name][] = $key;
                }
            }
        }
        return $unknown;
    }

    /**
     * Returns what each key is given: signed_in and agents, then the roles, the lowest first, each with its categories, or EVERY_CATEGORY.
     *
     * @return array<string, list<string>|string>
     */
    public function lists(): array
    {
        return $this->lists;
    }

    /**
     * Returns a role's rank: 1 for the lowest, one more for each role above it, and 0 for what is no role.
     */
    public static function rank(?string $role): int
    {
        $place = array_search($role, self::NAMES, true);
        return $place === false ? 0 : $place + 1;
    }

    /**
     * Tells whether a role is above another, both being roles: never above itself.
     */
    public static function outranks(string $role, string $other): bool
    {
        return self::rank($other) > 0 && self::rank($role) > self::rank($other);
    }

    /**
     * Returns the lowest role.
     */
    public static function lowest(): string
    {
        return self::NAMES[0];
    }

    /**
     * Returns the role just below the owner's.
     */
    public static function belowOwner(): string
    {
        return self::NAMES[self::rank(self::OWNER) - 2];
    }

    /**
     * Returns the roles a person of one role may choose among, each list with the highest first; for what is no role, null included, nothing to grant and nothing to propose.
     *
     *   grant    those they may give: to a member, with an invitation, by
     *            approving a request. Below their own
     *   propose  those they may propose somebody for: at most their own, and
     *            never the owner's
     *   keep     those an owner may keep once the project is another's: every
     *            one but the owner's, whoever asks
     *   former   the one of `keep` they keep when they name none
     *
     * @return array{grant: list<string>, propose: list<string>, keep: list<string>, former: string}
     */
    public static function choices(?string $role): array
    {
        $below = array_reverse(array_slice(self::NAMES, 0, self::rank(self::OWNER) - 1));
        return [
            'grant' => array_values(array_filter($below, static fn (string $other): bool => self::outranks((string) $role, $other))),
            'propose' => array_values(array_filter($below, static fn (string $other): bool => self::rank($other) <= self::rank($role))),
            'keep' => $below,
            'former' => self::belowOwner(),
        ];
    }

    /**
     * Returns what a file gives, each key known and each value what the key takes.
     *
     * @return array<string, list<string>|string>
     * @throws RuntimeException when the file is wrong, or can't be read
     */
    private static function checked(string $file): array
    {
        $given = Files::load($file);
        if (!is_array($given)) {
            Files::stop('the roles file ' . Files::name($file) . ' is wrong: it returns ' . get_debug_type($given) . ', not an array of lists of categories, by role.');
        }
        foreach ($given as $key => $value) {
            if ($key !== self::SIGNED_IN && $key !== self::AGENTS && self::rank((string) $key) === 0) {
                Files::stop('the roles file ' . Files::name($file) . ' is wrong: the key ' . Files::quote($key) . ' is none of the roles, ' . implode(', ', self::NAMES) . ', nor ' . self::SIGNED_IN . ' nor ' . self::AGENTS . '.');
            }
            if ($key === self::OWNER && $value !== self::EVERY_CATEGORY) {
                Files::stop('the roles file ' . Files::name($file) . ' is wrong: the key ' . $key . ' must be \'' . self::EVERY_CATEGORY . '\', every category.');
            }
            if ($key !== self::OWNER && !self::isList($value)) {
                Files::stop('the roles file ' . Files::name($file) . ' is wrong: the key ' . $key . ' must be a list of categories\' names.');
            }
        }
        return $given;
    }

    /**
     * Tells whether a value is a list of categories' names, each of the shape the engine gives one.
     */
    private static function isList(mixed $value): bool
    {
        if (!is_array($value) || !array_is_list($value)) {
            return false;
        }
        foreach ($value as $category) {
            if (!is_string($category) || preg_match('/' . People::CATEGORY_NAME . '/', $category) !== 1) {
                return false;
            }
        }
        return true;
    }
}
