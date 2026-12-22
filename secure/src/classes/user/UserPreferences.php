<?php
/**
 * The user interface, its optional part about preferences: what a person
 * chose of the panel itself, such as the menu it draws for them.
 */

declare(strict_types=1);

namespace QuickSite;

/**
 * What an implementation of the user interface may keep of a person's preferences: setPreference(), keeping one value under a name, and preferences(), answering what they chose.
 *
 * Optional: an implementation that keeps none doesn't implement it, and the
 * panel then draws its whole menu, with no choice of menu to make. The engine
 * declares every name and the values each takes; the implementation stores
 * short text under a short name, and holds no list and no rule. A preference
 * grants nothing, as a star and a selected project grant nothing: the engine
 * asks allowed() for each command and each page, whatever is chosen.
 */
interface UserPreferences
{
    /** A preference's name: lowercase letters, digits and underscores, starting with a letter, 64 characters at most. */
    public const NAME = ['type' => 'string', 'pattern' => '^[a-z][a-z0-9_]{0,63}\z'];

    /** A preference's value: text of 64 characters at most. */
    public const VALUE = ['type' => 'string', 'maxLength' => 64];

    /**
     * The schema of preferences()'s answer: a list of {name, value}, each name once; a person who chose nothing answers an empty list.
     *
     * A name the engine does not declare, and a value its name does not take,
     * are no wrong answer: the engine drops them, and that preference reads as
     * not chosen, so that an older engine and a newer one may share an
     * implementation's data. A name named twice is a wrong answer.
     */
    public const PREFERENCES = [
        'type' => 'array',
        'items' => [
            'type' => 'object',
            'required' => ['name', 'value'],
            'properties' => ['name' => self::NAME, 'value' => self::VALUE],
            'additionalProperties' => false,
        ],
    ];

    /**
     * Keeps one value under a name for a person, in place of the one before; preferences() answers it from then on.
     *
     * The engine asks it only for a person recognized, with a name it declares
     * and a value that name takes: the implementation checks neither.
     */
    public function setPreference(string $userId, string $name, string $value): void;

    /**
     * Returns what a person chose, as PREFERENCES says, in any order.
     *
     * @return list<array{name: string, value: string}>
     */
    public function preferences(string $userId): array;
}
