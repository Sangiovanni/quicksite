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
 * cookies an answer asks the engine to set or clear, an agent.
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
     * A token, what a page's script sends back as Authorization: Bearer, or null. From an implementation that knows agents (UserAgentAccess) it never begins with AGENT_TOKEN_MARK. It is at most 8000 of the characters a bearer token holds, letters, digits and - . _ ~ + /, then any number of =.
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

    /** An agent's id: 1 to 64 letters, digits, underscores and hyphens, opaque to the engine. */
    public const AGENT_ID = ['type' => 'string', 'pattern' => '^[A-Za-z0-9_-]{1,64}\z'];

    /**
     * An agent, a program that calls for a person: its id; its name, 1 to 64 characters of a display name's shape; its budget, how much it may spend in all, an integer from 0, or null for no figure of its own.
     *
     * The implementation says the budget and the engine counts: what each of the
     * agent's commands weighs, 1 for one that isn't a read, kept under the agent's id
     * for as long as it is used, beside what its person's own rate counts. Reached, it
     * is refused every change, and reads. So one raised, lowered or taken away is true
     * at the next request, and an id that comes back finds what it had spent.
     *
     * The id and the name are written in the line of each command the agent sent, in
     * the project's history, and stay there once it has ended; the security trail
     * holds the id alone. So a new agent has a new id, never one that was used; and one
     * that goes on under its id with another credential is told to the engine
     * (UserAgentAccess).
     */
    public const AGENT = [
        'type' => 'object',
        'required' => ['id', 'name', 'budget'],
        'properties' => [
            'id' => self::AGENT_ID,
            'name' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 64, 'pattern' => self::DISPLAY_NAME['pattern']],
            'budget' => ['type' => ['integer', 'null'], 'minimum' => 0],
        ],
        'additionalProperties' => false,
    ];

    /** The schema of identify()'s answer: user_id, token, ends_in and cookies always; agent when it names one. */
    public const IDENTIFY = [
        'type' => 'object',
        'required' => ['user_id', 'token', 'ends_in', 'cookies'],
        'properties' => [
            'user_id' => ['type' => ['string', 'null']] + self::USER_ID,
            'token' => self::TOKEN,
            'ends_in' => ['type' => ['integer', 'null'], 'minimum' => 0],
            'cookies' => self::COOKIES,
            'agent' => ['type' => ['object', 'null']] + self::AGENT,
        ],
        'additionalProperties' => false,
    ];

    /**
     * Returns who is calling, as IDENTIFY says: their user id, or null for nobody; the token a page served to them carries, or null: always null for nobody; the seconds left before they stop being recognized, or null; the cookies to set or clear; and the agent that calls for them, when one does.
     *
     * The engine asks it on every request, a page's and the API's, and hands it
     * what it passes on of the request, a UserRequest: its surface, whether it
     * came over HTTPS, its headers, its cookies and the client's address.
     * One place differs, a project's own host, where the installation declares
     * its hosts: a pass the engine made of an earlier answer says there who
     * reads, and this is not asked (Caller::fromPass()). Elsewhere this is asked
     * first, and speaks first: where it names nobody, and there alone, a page of
     * a project may be read by an agent's pass (UserAgentAccess).
     *
     * ends_in, for someone recognized, is the seconds left before they stop
     * being recognized if no other request comes, an integer from 0, in
     * whole seconds rounded up. It is null for nobody, and for someone
     * recognized when the implementation can't tell or sets no limit.
     *
     * agent may be left out, or be null: a person calls. It is an AGENT when
     * what the request carried is a credential a person gave a program to call
     * for them with, and which may do less than they may: user_id is then that
     * person's, and ends_in the credential's own. It is said in this answer and
     * nowhere else, so that the two never part: an agent the engine isn't told
     * of is its person, whole. So an implementation that hands the request on to
     * another hands it on as it came, and the answer back as it is, agent with
     * it, never written again from the members it knows. With one, any of these is a wrong answer:
     *
     *   - nobody in user_id;
     *   - a token: it is what a page's script sends back, and no page is served
     *     to an agent;
     *   - a cookie to set or clear: no answer turns such a credential into a
     *     session;
     *   - a request on the surface page: an agent is named on api alone;
     *   - an implementation that doesn't keep UserAgentAccess.
     *
     * And from one that keeps it, so is a person with no agent for a request on
     * api whose bearer begins with AGENT_TOKEN_MARK: such a bearer is read first
     * and alone, so an agent was left out of the answer.
     *
     * For that caller the engine then asks UserAgentAccess beside UserAccess
     * and keeps the lower of the two answers, refuses whatever is the person's
     * own, their account first, and makes no pass to a preview but one that says
     * it is that agent's.
     *
     * NO PAGE IS DECIDED BY AN AUTHORIZATION HEADER. On the surface page the
     * request holds none, whoever sent it and of whatever scheme: one web server
     * hands it on there and another doesn't, and it is what a program sends its
     * credential in, which on a page is nobody's. Who asks for a page is known by
     * a cookie; what signs people in before the panel, a proxy, names them by a
     * cookie or by a header of another name. Should an agent's credential reach a
     * page some other way, answer nobody for it, and never its person with agent
     * left out: the engine would take that for the person themselves, and serve
     * the program the panel and every project of theirs.
     *
     * AN AGENT ENDS WITH ITS PERSON, and for a command only this method can say
     * so. The engine asks what the person may do, never whether their account
     * still stands: when it is suspended or closed, and their own sessions are
     * nobody's, answer nobody for their agents too. Whether they also end when the
     * person signs out everywhere is the implementation's to choose, and to tell
     * the person. For a page an agent reads, this method is asked nothing about it:
     * UserAgentAccess::agentProjects() says the same there.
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
     * request whose identify() was never asked, and for a page an agent reads
     * in one whose identify() named nobody. Somebody it leaves out there reads
     * nothing, nor does their agent.
     *
     * @param list<string> $userIds
     * @return list<array<string, string>>
     */
    public function describe(array $userIds): array;
}
