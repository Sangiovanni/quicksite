<?php
/**
 * The user interface, its optional part about agents: what a program that
 * calls for a person may run, in which of their projects, and how it ends
 * itself.
 */

declare(strict_types=1);

namespace QuickSite;

/**
 * What an implementation of the user interface may answer of an agent, a program that calls for a person with a credential of that person's own account: agentAllowed(), the commands it may run; agentProjects(), the projects it is limited to; disconnectAgent(), ending it at its own request.
 *
 * Optional: an implementation whose people let no program call for them
 * doesn't implement it, and its identify() names no agent: naming one is then a
 * wrong answer.
 *
 * AN AGENT STAYS UNDER ITS PERSON, and the engine keeps it there. For a caller
 * that came with one it asks allowed() and projects() about the person, as for
 * any caller, and this part beside them. A command runs when the person may run
 * it, by allowed() or because it is open to anybody signed in, and agentAllowed()
 * names it too, in a project agentProjects() names. An implementation of this
 * part answers what the agent was given, and need not know what its person may
 * do today: a role lowered, a project left or deleted, need nothing told to
 * anybody. That the person's account still stands is identify()'s to say for a
 * command: one suspended or closed has no agents (UserRecognition). But
 * agentProjects() says it too, for the pages an agent reads, where identify() is
 * asked nothing about it: none, for an agent whose person's account is suspended
 * or closed, or whose agents have ended with a sign-out.
 *
 * WHAT NO ANSWER OF THIS PART OPENS, the engine closing it to an agent itself:
 *
 *   - the account door, but what the engine answers there itself of who calls,
 *     what the installation offers and what is left, and the agent's own end:
 *     operation() is never handed a request that came with one;
 *   - the member commands: membership() isn't either, but to be told that a
 *     project is deleted, by the person the agent calls for (UserMemberships);
 *   - the person's own snippets, the project they selected, their stars and
 *     their preferences;
 *   - the panel's JSON endpoint, and any pass to a preview but its own, below;
 *   - the panel's pages, and a project's own by its token: their requests are
 *     handed over with no Authorization, whatever it holds (UserRecognition);
 *   - a request a browser says a page of another origin sent, whatever the CORS
 *     settings allow, but one for `help`, which answers anybody.
 *
 * ITS PROJECTS' PAGES, IT READS BY A LINK. An agent that agentAllowed() lets run
 * getPreviewLink, a command that reads, is answered a link to a page of that
 * project: the engine opens it once, within a minute, and gives whoever opened it
 * a pass of its own making to that project's pages and files, to read, for an hour
 * at most and never past the ends_in of the request that asked. The pass holds the
 * person's user id and the agent's id, and nothing else of them. So at every page
 * and every file it asks for, projects() is asked about the person and
 * agentProjects() about the two, in a request whose identify() named nobody, or
 * was not asked: an agent that has ended, a project taken from it or from its
 * person, are refused from the next one.
 *
 * AN ID THAT GOES ON WITH ANOTHER CREDENTIAL. The engine knows an agent by its id
 * alone. An implementation that takes an agent's credential back and lets it go on
 * under the same id, with a new one, tells the engine in between, once the former
 * one is dead and before anybody has the next: qs_agent_previews_end(), a function
 * of the engine's (<secure>/src/functions/userInterface.php). It closes at once the
 * pages the former credential had opened. Without that word they open again from
 * the moment the new credential lives, for whoever held the former, until the
 * agent's first request with the new one: the engine reads the Authorization header
 * of each of an agent's requests, and closes then what another had opened. An agent
 * known by something else than that header has the word alone. One that ends needs
 * none. And of two credentials that live under one id, each closes what the other
 * had opened, as it comes: an agent has one at a time.
 *
 * AN AGENT'S TOKEN is the implementation's own, of any shape a bearer token
 * has. It is drawn at random, 128 bits at least, since the engine keeps a digest
 * of it for two hours after the agent calls (<secure>/tmp/preview-passes/).
 * The engine knows one thing of one shape, which any implementation may
 * take: a token that begins with AGENT_TOKEN_MARK ends with its check, six
 * characters, the first six hexadecimal ones, in lower case, of the SHA-256 of
 * all that stands before them. qs_agent_token_check(), a function of the
 * engine's (<secure>/src/functions/userInterface.php), gives them. Where nobody
 * is recognized, a command and the names of the door the engine answers itself
 * look at the bearer the request sent: one that begins so and doesn't end so was
 * copied wrongly, and is told so, 401 auth.token_miscopied, in place of their
 * usual 401. That is said from what was sent alone, so it tells nothing of a
 * token that exists; and identify() is asked first, and answers nobody for it.
 * A token of another shape loses that word and nothing else.
 *
 * An implementation that keeps this part, whatever the shape of its own agents'
 * tokens, reads a bearer that begins with the mark before any other credential
 * of the request, and alone: whether it lives, has ended or never was, a session's cookie sent beside it names nobody, and is neither
 * renewed nor cleared.
 */
interface UserAgentAccess
{
    /** What an agent's token begins with when it ends with its check. */
    public const AGENT_TOKEN_MARK = 'qsa_';

    /** How many characters that check is. */
    public const AGENT_TOKEN_CHECK = 6;

    /**
     * Returns which of the commands named an agent may run for its person, as UserAccess::ALLOWED says: in the project given, or globally with null.
     *
     * It is allowed()'s question, about the same commands, and never mixes
     * scopes either. With null it names one kind more: the commands open to
     * anybody signed in, of which allowed() is asked nothing. An agent has those
     * this answers, and no other.
     *
     * It is asked about a project agentProjects() names, never about another,
     * and never about a member command: both are refused before.
     *
     * It answers from the user id and the agent's id alone, as allowed() does
     * from the user id, never from what identify() saw of the request. An agent
     * it doesn't know, or one that has ended, is given nothing.
     *
     * It answers as things are when it is asked, as allowed() does: the engine
     * asks again once an edit had to wait for its project, and an agent ended
     * or narrowed meanwhile changes nothing there.
     *
     * @param array<string, string> $commands each command's name, with its category's name
     * @return list<string>
     */
    public function agentAllowed(string $userId, string $agent, ?string $project, array $commands): array;

    /**
     * The schema of agentProjects()'s answer: a list of projects' ids.
     *
     * One that isn't among the person's projects(), a project deleted or left,
     * is no wrong answer: the engine lists it to nobody, and allowed() is asked
     * about the person whatever this says.
     */
    public const AGENT_PROJECTS = ['type' => 'array', 'items' => UserAccess::PROJECT];

    /**
     * Returns the projects an agent is limited to, as AGENT_PROJECTS says: always a list, never a word for all of them, so that a project its person makes or joins later is out of its reach until this names it.
     *
     * It answers from the user id and the agent's id alone, as things are when
     * it is asked, as agentAllowed() does. An agent it doesn't know, or one that
     * has ended, has none; and so has one whose person's account is suspended or
     * closed. This is what closes the pages it had opened, at the next of them
     * (above): nothing else is asked there of whether the agent lives.
     *
     * @return list<string>
     */
    public function agentProjects(string $userId, string $agent): array;

    /**
     * Ends an agent, at its own request: from then on identify() names it no more, and a request that carries its credential is nobody's.
     *
     * The engine asks it at one name of the account door, disconnect, which it
     * keeps for itself, and hands it the two ids identify() answered for this
     * very request, never one a client sent: an agent ends itself and no other.
     * For one it doesn't know, or one ended already, it changes nothing. How a
     * person ends an agent of theirs is an operation of the implementation's own.
     */
    public function disconnectAgent(string $userId, string $agent): void;
}
