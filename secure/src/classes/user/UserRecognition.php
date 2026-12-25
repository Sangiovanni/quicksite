<?php
/**
 * The user interface, its second part: who is calling, and the public face
 * of the people an implementation knows.
 */

declare(strict_types=1);

namespace QuickSite;

/**
 * Who calls, as an implementation of the user interface recognizes them, and the display names of the people it knows.
 *
 * Every implementation implements it. Its constants are also the shapes the
 * rest of the contract shares: a user id, a display name, a token, the
 * cookies an answer asks the engine to set or clear.
 */
interface UserRecognition
{
    /**
     * A user id: 1 to 255 characters, no control character, no white space at either end, opaque to the engine.
     *
     * A control character is one of Unicode's Cc, the newline among them;
     * white space is a control character's or Unicode's separators, Z, the
     * no-break space among them.
     */
    public const USER_ID = [
        'type' => 'string',
        'minLength' => 1,
        'maxLength' => 255,
        'pattern' => '^[^\p{Cc}\p{Z}]([^\p{Cc}]*[^\p{Cc}\p{Z}])?\z',
    ];

    /** A display name: 1 to 100 characters, no control character, no white space at either end. */
    public const DISPLAY_NAME = [
        'type' => 'string',
        'minLength' => 1,
        'maxLength' => 100,
        'pattern' => '^[^\p{Cc}\p{Z}]([^\p{Cc}]*[^\p{Cc}\p{Z}])?\z',
    ];

    /**
     * A token, what a page's script sends back as Authorization: Bearer, or null: at most 8000 of the characters a bearer token holds, letters, digits and - . _ ~ + /, then any number of =.
     *
     * The limit is what a request's header line carries, a default nginx or
     * Apache taking 8 KB of one: the engine's own transport's, no guess at an
     * implementation's token.
     */
    public const TOKEN = [
        'type' => ['string', 'null'],
        'maxLength' => 8000,
        'pattern' => '^[A-Za-z0-9._~+/-]+=*\z',
    ];

    /** The longest a cookie may live, in seconds: 400 days, the most a browser keeps a cookie; it shortens a longer one without a word. */
    public const COOKIE_MAX_AGE = 34_560_000;

    /** The most bytes of a cookie's Set-Cookie line, its name, its value and its attributes as the engine sends them, that every browser keeps: it drops a longer one without a word. */
    public const COOKIE_BYTES = 4096;

    /**
     * The cookies an answer asks the engine to set or clear: a list of {name, value, max_age}.
     *
     * A name is letters, digits, _ and -, so a name with the __Host- prefix
     * fits; a value is the characters a cookie's value may hold, from ! to
     * ~ without the double quote, the comma, the semicolon and the
     * backslash, none at all included; max_age is an integer from 0, which
     * clears the cookie, to COOKIE_MAX_AGE. The engine also refuses a
     * cookie a browser would drop: a line over COOKIE_BYTES, and a name
     * with the __Host- or __Secure- prefix on a request over plain HTTP.
     */
    public const COOKIES = [
        'type' => 'array',
        'items' => [
            'type' => 'object',
            'required' => ['name', 'value', 'max_age'],
            'properties' => [
                'name' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9_-]+\z'],
                'value' => ['type' => 'string', 'pattern' => '^[\x21\x23-\x2B\x2D-\x3A\x3C-\x5B\x5D-\x7E]*\z'],
                'max_age' => ['type' => 'integer', 'minimum' => 0, 'maximum' => self::COOKIE_MAX_AGE],
            ],
            'additionalProperties' => false,
        ],
    ];

    /** The schema of identify()'s answer: user_id, token, ends_in and cookies. */
    public const IDENTIFY = [
        'type' => 'object',
        'required' => ['user_id', 'token', 'ends_in', 'cookies'],
        'properties' => [
            'user_id' => ['type' => ['string', 'null']] + self::USER_ID,
            'token' => self::TOKEN,
            'ends_in' => ['type' => ['integer', 'null'], 'minimum' => 0],
            'cookies' => self::COOKIES,
        ],
        'additionalProperties' => false,
    ];

    /**
     * Returns who is calling, as IDENTIFY says: their user id, or null for nobody; the token a page served to them carries, or null: always null for nobody; the seconds left before they stop being recognized, or null; the cookies to set or clear.
     *
     * The engine asks it on every request, a page's and the API's, and hands it
     * what it passes on of the request, a UserRequest: its surface, whether it
     * came over HTTPS, its headers, its cookies and the client's address.
     * One place differs, a project's own host, where the installation declares
     * its hosts: a pass the engine made of an earlier answer says there who
     * reads, and this is not asked (Caller::fromPass()).
     *
     * ends_in, for someone recognized, is the seconds left before they stop
     * being recognized if no other request comes, an integer from 0, in
     * whole seconds rounded up. It is null for nobody, and for someone
     * recognized when the implementation can't tell or sets no limit.
     *
     * @return array<string, mixed>
     */
    public function identify(#[\SensitiveParameter] UserRequest $request): array;

    /** The schema of describe()'s answer: a list of {user_id, display_name}. */
    public const DESCRIBE = [
        'type' => 'array',
        'items' => [
            'type' => 'object',
            'required' => ['user_id', 'display_name'],
            'properties' => [
                'user_id' => self::USER_ID,
                'display_name' => self::DISPLAY_NAME,
            ],
            'additionalProperties' => false,
        ],
    ];

    /**
     * Returns the public face of the people asked about whom the implementation knows, as DESCRIBE says: each one's user id and display name, once; an id it doesn't know is left out.
     *
     * It answers from the ids alone: on a project's own host it is asked in a
     * request whose identify() was never asked, and somebody it leaves out
     * there reads nothing.
     *
     * @param list<string> $userIds
     * @return list<array<string, string>>
     */
    public function describe(array $userIds): array;
}
