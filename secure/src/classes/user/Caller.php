<?php
/**
 * The caller: who calls this request, as the user interface recognized them.
 */

declare(strict_types=1);

namespace QuickSite;

/**
 * Who calls the request being answered, as the user interface recognized them, with what it offers the request and the way back to it: the engine's People and the UserRequest it built.
 *
 * Only the user interface's answer makes one: the constructor is private,
 * and identify() asks the implementation. So a caller's user id is always
 * what the user interface answered, never a value a client sent or a
 * command chose. A request has one caller: the first identify() of a
 * request makes it, and current() answers it from then on, to a command, a
 * page, or a command run inside the engine.
 */
final class Caller
{
    /** The caller of the request being answered, once identify() has made it. */
    private static ?self $current = null;

    /**
     * @param string|null $userId the user id identify() answered, or null for nobody
     * @param string|null $token the token identify() answered for a page served to them, or null
     * @param int|null $endsIn the seconds identify() answered as left before the caller stops being recognized, or null
     * @param array{operations: list<string>, first_run: bool, sign_in_elsewhere: string|null, login_chosen: bool, account_elsewhere: string|null} $offers what offers() answered the request
     * @param People $people the user interface's caller the request is answered with
     * @param UserRequest $userRequest what the engine hands the user interface about the request
     */
    private function __construct(
        public readonly ?string $userId,
        #[\SensitiveParameter] public readonly ?string $token,
        public readonly ?int $endsIn,
        public readonly array $offers,
        public readonly People $people,
        #[\SensitiveParameter] public readonly UserRequest $userRequest,
    ) {
    }

    /**
     * Asks the user interface about a request, once: checks the implementation, asks what it offers the request, then who calls, each answer checked, and keeps the caller for the rest of the request. Asked again, it answers the caller it made.
     *
     * @throws UserContractException when the implementation can't be used, or an answer is wrong
     */
    public static function identify(People $people, #[\SensitiveParameter] UserRequest $userRequest): self
    {
        if (self::$current !== null) {
            return self::$current;
        }
        $people->check();
        $offers = $people->offers($userRequest);
        $identified = $people->identify($userRequest);
        return self::$current = new self($identified['user_id'], $identified['token'], $identified['ends_in'], $offers, $people, $userRequest);
    }

    /**
     * Returns the caller of the request being answered, or null when the user interface has not been asked: a tool or a script that answers no request.
     */
    public static function current(): ?self
    {
        return self::$current;
    }
}
