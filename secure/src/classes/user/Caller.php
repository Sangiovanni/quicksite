<?php
/**
 * The caller: who calls this request, as the user interface recognized them, then or a moment ago.
 */

declare(strict_types=1);

namespace QuickSite;

/**
 * Who calls the request being answered, as the user interface recognized them, with what it offers the request and the way back to it: the engine's People and the UserRequest it built.
 *
 * Only the user interface's answer makes one: the constructor is private,
 * and there are two ways to it. identify() asks the implementation who
 * calls. fromPass(), on a project's own host, which the panel's session
 * never reaches, takes the user id identify() answered a moment ago at the
 * panel's, kept by the engine in the meantime (previewPass.php), and never
 * asks who calls. So a caller's user id is always what the user interface
 * answered, never a value a client sent or a command chose. A request has
 * one caller: the first of the two makes it, and current() answers it from
 * then on, to a command, a page, or a command run inside the engine.
 *
 * AN AGENT. identify() may name, beside the person, a program that calls for
 * them: agent holds it then, and userId is still the person's. Whoever reads
 * userId alone takes the agent for its person, whole. So what is the person's
 * own asks for the agent first (qs_caller_agent()), and which commands and which
 * projects are the caller's is read from the two functions that count it
 * (qs_caller_allowed(), qs_caller_projects()).
 */
final class Caller
{
    /** The caller of the request being answered, once it is made. */
    private static ?self $current = null;

    /**
     * @param string|null $userId the user id identify() answered, or null for nobody
     * @param string|null $token the token identify() answered for a page served to them, or null
     * @param int|null $endsIn the seconds identify() answered as left before the caller stops being recognized, or null
     * @param array{operations: list<string>, first_run: bool, sign_in_elsewhere: string|null, login_chosen: bool, account_elsewhere: string|null} $offers what offers() answered the request
     * @param People $people the user interface's caller the request is answered with
     * @param UserRequest $userRequest what the engine hands the user interface about the request
     * @param bool $byPass whether the caller is known by a pass of the engine's own (fromPass()): it reads one project's preview, and makes no other pass
     * @param array{id: string, name: string, budget: int|null}|null $agent the agent identify() answered beside the user id, or null when a person calls
     */
    private function __construct(
        public readonly ?string $userId,
        #[\SensitiveParameter] public readonly ?string $token,
        public readonly ?int $endsIn,
        public readonly array $offers,
        public readonly People $people,
        #[\SensitiveParameter] public readonly UserRequest $userRequest,
        public readonly bool $byPass = false,
        public readonly ?array $agent = null,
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
        return self::$current = new self($identified['user_id'], $identified['token'], $identified['ends_in'], $offers, $people, $userRequest, agent: $identified['agent']);
    }

    /**
     * Keeps as the caller of a request at a project's own host the person a pass of the engine's stands for, or nobody: checks the implementation, asks what it offers the request, then takes the user id the pass holds, and never asks who calls. Asked again, it answers the caller it made.
     *
     * No token, and no seconds left: a page of a project carries neither. No
     * agent: the engine makes a pass for none (qs_ticket_make()).
     * Whether the project is still theirs is not said here: it is asked of
     * the user interface at every request, as of any caller.
     *
     * @param \Closure(): (string|null) $holder the user id of the request's pass, or null when it carries none that lives; called once the implementation has answered
     * @throws UserContractException when the implementation can't be used, or an answer is wrong
     */
    public static function fromPass(People $people, #[\SensitiveParameter] UserRequest $userRequest, \Closure $holder): self
    {
        if (self::$current !== null) {
            return self::$current;
        }
        $people->check();
        $offers = $people->offers($userRequest);
        $userId = $holder();
        return self::$current = new self(People::isUserId($userId) ? $userId : null, null, null, $offers, $people, $userRequest, true);
    }

    /**
     * Returns the caller of the request being answered, or null when the user interface has not been asked: a tool or a script that answers no request.
     */
    public static function current(): ?self
    {
        return self::$current;
    }
}
