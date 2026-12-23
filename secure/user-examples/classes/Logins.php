<?php
/**
 * The username of an account: assigned, never chosen, and private to its
 * owner.
 */

declare(strict_types=1);

namespace QuickSite\UserExamples;

use Closure;
use RuntimeException;

/**
 * Draws the username of a new account: four consonants, an underscore and six digits, drawn with random_int, and drawn again while another account has it or it is the display name in any case, DRAWS times at most.
 *
 * It is the account's login: what its owner signs in with, and nothing else.
 * Nobody chooses one, so nobody can guess one from a display name; it is
 * never shown to anyone but its owner, never used to invite, and never
 * stands for a user id. It holds no vowel, so that no draw spells a word.
 * 160 billion can be drawn: not a secret, the password is, only not
 * guessable. It is kept in lower case and typed in any.
 */
final class Logins
{
    /** The letters a username is drawn from: the twenty consonants, y left out. */
    private const LETTERS = 'bcdfghjklmnpqrstvwxz';

    /** How many usernames are drawn at most for one account: past them, every one refused, the call stops. */
    public const DRAWS = 5;

    /**
     * The shape of a username an account holds: 3 to 32 lowercase letters, digits, underscores and hyphens. A drawn one fits it, and so does one an account was given before usernames were drawn.
     */
    public const SHAPE = '^[a-z0-9_-]{3,32}\z';

    /**
     * Returns a username no account has and that isn't the display name in any case, drawn by $candidate, random_int's draw by default.
     *
     * @param list<string> $taken the usernames the accounts have
     * @param (Closure(): string)|null $candidate draws one username of the shape; a test gives its own
     * @throws RuntimeException when every draw was refused
     */
    public static function draw(array $taken, string $displayName, ?Closure $candidate = null): string
    {
        $candidate ??= self::random(...);
        $taken = array_fill_keys($taken, true);
        // A username is ASCII: a display name equals one only when its own letters are, so they alone are lowered.
        $name = strtolower($displayName);
        for ($draw = 0; $draw < self::DRAWS; $draw++) {
            $login = $candidate();
            if (!isset($taken[$login]) && $login !== $name) {
                return $login;
            }
        }
        Files::stop('no username could be drawn in ' . self::DRAWS . ' draws: each was taken, or was the display name.');
    }

    /**
     * Draws one username: four of LETTERS, an underscore and six digits, each from random_int.
     */
    public static function random(): string
    {
        $letters = '';
        for ($letter = 0; $letter < 4; $letter++) {
            $letters .= self::LETTERS[random_int(0, strlen(self::LETTERS) - 1)];
        }
        return $letters . '_' . sprintf('%06d', random_int(0, 999_999));
    }

    /**
     * Returns a username as it is compared: without the white space typed around it, in lower case, so that one username signs in however its case is typed.
     */
    public static function typed(string $login): string
    {
        return strtolower(trim($login));
    }
}
