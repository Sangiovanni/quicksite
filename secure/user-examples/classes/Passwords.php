<?php
/**
 * Passwords, as the example keeps them: within their bounds and with no NUL
 * character, hashed with bcrypt at the cost of one constant, and checked
 * against a dummy hash of that cost when no account has the username sent.
 */

declare(strict_types=1);

namespace QuickSite\UserExamples;

/**
 * The example's passwords: their rules, at least the settings' minimum of characters, at most the bytes bcrypt reads, and no NUL character; their hash, bcrypt at the cost of COST, made again when a hash of another cost is checked; their check, in the same time whatever is sent; and the dummy hash of that cost, which signing in checks for a username no account has.
 *
 * A password is never kept, logged or shown: only its hash is stored.
 * bcrypt reads a password only up to its first NUL character: a password
 * holding one is refused when it is made, and never checked against a hash,
 * which would take it for the part before its NUL.
 */
final class Passwords
{
    /**
     * The bcrypt cost of every hash the example makes, never PASSWORD_DEFAULT's: signing in with an unknown username checks a hash built at this cost, which takes as long as a real one only while every hash shares it, and PASSWORD_DEFAULT's cost changes with PHP's version (10 before 8.4, 12 since).
     */
    public const COST = 12;

    /** The most bytes a password holds: all bcrypt reads, which would cut a longer one without a word. */
    public const MAX_BYTES = 72;

    /**
     * Returns the refusal of a password to make that breaks the rules, or null when it keeps them: password_invalid when it holds a NUL character, which bcrypt can't read; password_too_short, with min_length, under the minimum of characters, each a Unicode code point; password_too_long, with max_bytes, over MAX_BYTES.
     *
     * @return array{refused: string, detail?: array<string, int>}|null
     */
    public static function refusal(#[\SensitiveParameter] string $password, int $minLength): ?array
    {
        if (str_contains($password, "\0")) {
            return ['refused' => 'password_invalid'];
        }
        if ((int) preg_match_all('/./su', $password) < $minLength) {
            return ['refused' => 'password_too_short', 'detail' => ['min_length' => $minLength]];
        }
        if (strlen($password) > self::MAX_BYTES) {
            return ['refused' => 'password_too_long', 'detail' => ['max_bytes' => self::MAX_BYTES]];
        }
        return null;
    }

    /**
     * Tells whether a password sent is the one a hash was made from; false for no hash, a username no account has, and for a password holding a NUL character, each after a check of the dummy hash, so that every answer takes the time of one check at COST.
     *
     * A password holding a NUL is never handed to password_verify(), which
     * would read it only up to its NUL: the dummy hash is checked in its
     * place, against an empty password, which it never matches. So a known
     * username and an unknown one answer such a password alike, and in the
     * same time as any wrong password.
     */
    public static function verify(#[\SensitiveParameter] string $password, #[\SensitiveParameter] ?string $hash): bool
    {
        if (str_contains($password, "\0")) {
            password_verify('', self::dummyHash());
            return false;
        }
        return password_verify($password, $hash ?? self::dummyHash());
    }

    /**
     * Returns a password's hash: bcrypt, at COST.
     */
    public static function hash(#[\SensitiveParameter] string $password): string
    {
        return password_hash($password, PASSWORD_BCRYPT, ['cost' => self::COST]);
    }

    /**
     * Tells whether a hash is to be made again: one of another cost than COST, or of another algorithm.
     *
     * Checking a hash of a lower cost takes less time, which would tell an
     * account that has one apart from an unknown username: a sign-in makes it
     * again at COST.
     */
    public static function needsRehash(#[\SensitiveParameter] string $hash): bool
    {
        return password_needs_rehash($hash, PASSWORD_BCRYPT, ['cost' => self::COST]);
    }

    /**
     * Returns a hash no password matches, bcrypt at COST: what signing in checks when no account has the username sent, so that it takes as long as a wrong password.
     *
     * Built from COST, never written out, so that it can't drift from the
     * cost of the hashes the example makes: checking a bcrypt hash takes 2 to
     * the power of its cost rounds, whatever its salt and digest say. Those
     * two are fixed text in bcrypt's alphabet, a salt of 22 characters and a
     * digest of 31.
     */
    public static function dummyHash(): string
    {
        return sprintf('$2y$%02d$', self::COST) . 'QuickSiteTimingDummy..' . 'NoPasswordEverVerifiesAgainstIt';
    }
}
