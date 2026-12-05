<?php
/**
 * The user interface, its first part: the version of the contract an
 * implementation keeps, and what it offers a request.
 *
 * The contract is QuickEngine's, at its version 2: the same methods, the same
 * fields handed over and the same answers, under QuickSite's own names.
 */

declare(strict_types=1);

namespace QuickSite;

/**
 * What an implementation of the user interface keeps and offers: the contract's version, the operations on now, the first run, where to sign in elsewhere, whether registering asks for a login, where a person's account is elsewhere.
 *
 * Every implementation implements it, with UserRecognition and UserAccess.
 * Each answer is a plain PHP array, which the engine checks against the
 * schema declared next to its method before it reads it.
 */
interface UserCapabilities
{
    /**
     * An address offers() gives, or null: at most 2048 characters, http:// or https://, a host, an optional port, then an optional path, query and fragment; or a path from /, never //, which would name another host.
     *
     * Either holds only the characters an address may hold, and % only before
     * two hexadecimal digits. The one shape of sign_in_elsewhere and
     * account_elsewhere.
     */
    public const ADDRESS = [
        'type' => ['string', 'null'],
        'maxLength' => 2048,
        'pattern' => '^(https?://(\[[0-9A-Fa-f:.]+\]|[A-Za-z0-9.-]+)(:[0-9]{1,5})?([/?#]([A-Za-z0-9._~!$&\'()*+,;=:@/?#-]|%[0-9A-Fa-f]{2})*)?'
            . '|/(([A-Za-z0-9._~!$&\'()*+,;=:@?#-]|%[0-9A-Fa-f]{2})([A-Za-z0-9._~!$&\'()*+,;=:@/?#-]|%[0-9A-Fa-f]{2})*)?)\z',
    ];

    /**
     * An operation's name, as offers() lists it and the account door reads it: letters and digits, starting with a letter, as a command's name, 64 characters at most.
     *
     * A name has this shape alone: the names are free, a deployer adding an
     * operation writing its own.
     */
    public const OPERATION_NAME = ['type' => 'string', 'maxLength' => 64, 'pattern' => People::COMMAND_NAME];

    /** The schema of offers()'s answer: operations, first_run, sign_in_elsewhere, login_chosen and account_elsewhere. */
    public const OFFERS = [
        'type' => 'object',
        'required' => ['operations', 'first_run', 'sign_in_elsewhere', 'login_chosen', 'account_elsewhere'],
        'properties' => [
            'operations' => ['type' => 'array', 'items' => self::OPERATION_NAME],
            'first_run' => ['type' => 'boolean'],
            'sign_in_elsewhere' => self::ADDRESS,
            'login_chosen' => ['type' => 'boolean'],
            'account_elsewhere' => self::ADDRESS,
        ],
        'additionalProperties' => false,
    ];

    /**
     * Returns the version of the contract the implementation keeps; the engine runs it only when it is People::CONTRACT.
     */
    public function contract(): int;

    /**
     * Returns what the implementation offers this request, as OFFERS says.
     *
     * operations lists the operations on now, by the names the account door
     * answers them under, each of OPERATION_NAME's shape. first_run is true
     * while the implementation has no account and takes a first one.
     * sign_in_elsewhere is where a person nobody recognizes is sent when
     * signIn isn't offered, or null. login_chosen tells whether registering
     * asks for a login. account_elsewhere is where a person's account is,
     * when it isn't on the panel's Account page, or null.
     *
     * @return array<string, mixed>
     */
    public function offers(#[\SensitiveParameter] UserRequest $request): array;
}
