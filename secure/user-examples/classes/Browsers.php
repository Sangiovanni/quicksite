<?php
/**
 * The two names a session keeps of the browser that signed in: the browser's
 * and the system's, read from the User-Agent header.
 */

declare(strict_types=1);

namespace QuickSite\UserExamples;

/**
 * Draws from a User-Agent header the name of its browser and the name of its system, each from a short list, or null when the header names none of them: a session keeps the two names, never the header nor any other part of it.
 *
 * The header is read as bytes, whatever it holds, for the marks each browser
 * and each system writes in it, in the order of the lists: the first name
 * one of whose marks the header holds is the header's. A browser built on
 * another writes the other's marks after its own, so it comes first: Edge's
 * and Opera's headers hold Chrome's marks, and every one of them Safari/;
 * Safari alone writes Version/ without the mark of another. A system writes
 * another's too: an iPhone's header holds Mac OS X, an Android's Linux.
 */
final class Browsers
{
    /** The browsers named, in the order they are looked for, each with its marks. */
    public const BROWSERS = [
        'Edge' => ['Edg/', 'EdgA/', 'EdgiOS/', 'Edge/'],
        'Opera' => ['OPR/', 'OPT/', 'OPiOS/', 'Opera'],
        'Firefox' => ['Firefox/', 'FxiOS/'],
        'Chrome' => ['Chrome/', 'CriOS/'],
        'Safari' => ['Version/'],
    ];

    /** The systems named, in the order they are looked for, each with its marks. */
    public const SYSTEMS = [
        'Windows' => ['Windows'],
        'iOS' => ['iPhone', 'iPad', 'iPod'],
        'Android' => ['Android'],
        'ChromeOS' => ['CrOS'],
        'macOS' => ['Macintosh', 'Mac OS X'],
        'Linux' => ['Linux'],
    ];

    /**
     * Returns the name of the browser a User-Agent header names, one of BROWSERS, or null for none, or no header.
     */
    public static function browser(?string $header): ?string
    {
        return self::named(self::BROWSERS, $header);
    }

    /**
     * Returns the name of the system a User-Agent header names, one of SYSTEMS, or null for none, or no header.
     */
    public static function system(?string $header): ?string
    {
        return self::named(self::SYSTEMS, $header);
    }

    /**
     * Returns the first name of a list one of whose marks the header holds, or null.
     *
     * @param array<string, list<string>> $names
     */
    private static function named(array $names, ?string $header): ?string
    {
        if ($header === null) {
            return null;
        }
        foreach ($names as $name => $marks) {
            foreach ($marks as $mark) {
                if (str_contains($header, $mark)) {
                    return $name;
                }
            }
        }
        return null;
    }
}
