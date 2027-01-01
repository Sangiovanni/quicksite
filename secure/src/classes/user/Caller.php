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
 * It changes once at most, and one way: takePass(), on an installation of one
 * address, puts the agent a pass stands for in the place of the nobody that
 * identify() has just answered, for a page of a project. Never from somebody:
 * whoever the user interface recognized is the caller to the end.
 *
 * AN AGENT. identify() may name, beside the person, a program that calls for
 * them: agent holds it then, and userId is still the person's. Whoever reads
 * userId alone takes the agent for its person, whole. So what is the person's
 * own asks for the agent first (qs_caller_agent()), and which commands and which
 * projects are the caller's is read from the two functions that count it
 * (qs_caller_allowed(), qs_caller_projects()). A pass made for an agent says so
 * beside the user id, and one that doesn't say whether it was makes no caller.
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
     * @param bool $byPass whether the caller is known by a pass of the engine's own (fromPass(), takePass()): it reads one project's preview, and makes no other pass
     * @param array{id: string, name: string, budget: int|null}|null $agent the agent identify() answered beside the user id, or null when a person calls. Of one known by a pass, its id alone: no name, and a budget of 0, since it reads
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
     * Keeps as the caller of a request at a project's own host whom a pass of the engine's stands for, a person or an agent that reads for them, or nobody: checks the implementation, asks what it offers the request, then takes the ids the pass holds, and never asks who calls. Asked again, it answers the caller it made.
     *
     * No token, and no seconds left: a page of a project carries neither.
     * Whether the project is still theirs is not said here: it is asked of
     * the user interface at every request, as of any caller.
     *
     * @param \Closure(): (array{user_id: string, agent: string|null}|null) $holder whom the request's pass stands for (qs_pass_holder()), or null when it carries none that lives; called once the implementation has answered
     * @throws UserContractException when the implementation can't be used, or an answer is wrong
     * @throws \LogicException when the pass doesn't say whether an agent reads by it
     */
    public static function fromPass(People $people, #[\SensitiveParameter] UserRequest $userRequest, \Closure $holder): self
    {
        if (self::$current !== null) {
            return self::$current;
        }
        $people->check();
        $offers = $people->offers($userRequest);
        return self::$current = self::byPass($holder(), $offers, $people, $userRequest);
    }

    /**
     * Makes the agent a pass of the engine's stands for the caller of a request identify() has named nobody in, and answers it: the one step there is from a caller to another. It is for a page of a project on an installation of one address, where the user interface is asked first and speaks first.
     *
     * Whether the agent lives, and the project is its own and its person's, is
     * not said here, as in fromPass().
     *
     * @param array{user_id: string, agent: string|null} $holder whom the request's pass stands for (qs_pass_holder())
     * @throws \LogicException when the user interface recognized somebody or wasn't asked, when a pass has spoken already, or when this one is no agent's
     */
    public static function takePass(array $holder): self
    {
        $nobody = self::$current;
        if ($nobody === null || $nobody->userId !== null || $nobody->byPass || !isset($holder['agent'])) {
            throw new \LogicException('A pass speaks for an agent alone here, and only where the user interface has just named nobody.');
        }
        return self::$current = self::byPass($holder, $nobody->offers, $nobody->people, $nobody->userRequest);
    }

    /**
     * Returns the caller a pass makes: the person, or the agent for them, or nobody for a pass that is none, for ids that are not of the contract's shape, and for an agent where the implementation that runs now knows none.
     *
     * @param array{user_id: string, agent: string|null}|null $holder
     * @throws \LogicException when $holder doesn't say whether an agent reads: taken for its person, it would read all that is theirs
     */
    private static function byPass(?array $holder, array $offers, People $people, #[\SensitiveParameter] UserRequest $userRequest): self
    {
        if ($holder !== null && !array_key_exists('agent', $holder)) {
            throw new \LogicException('A pass says whether an agent reads by it, and this one does not.');
        }
        $userId = $holder['user_id'] ?? null;
        $agent = $holder['agent'] ?? null;
        if (!People::isUserId($userId) || ($agent !== null && (!People::isAgentId($agent) || !$people->keepsAgentAccess()))) {
            return new self(null, null, null, $offers, $people, $userRequest, true);
        }
        return new self($userId, null, null, $offers, $people, $userRequest, true, $agent === null ? null : ['id' => $agent, 'name' => '', 'budget' => 0]);
    }

    /**
     * Returns the caller of the request being answered, or null when the user interface has not been asked: a tool or a script that answers no request.
     */
    public static function current(): ?self
    {
        return self::$current;
    }
}
