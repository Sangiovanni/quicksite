<?php
/**
 * The user interface, its third part: which commands a person may run, what
 * it is told and asked about projects, and each person's selected project.
 */

declare(strict_types=1);

namespace QuickSite;

/**
 * What each person may run, as an implementation of the user interface decides it: which of the commands named a person may run, the projects it is told of as they are created and deleted, the projects a person belongs to, and the one they selected among them.
 *
 * Every implementation implements it, one that keeps no memberships too: all
 * of this is required. The engine never learns what a role is, nor how an
 * implementation decides: it hands over a person, a project or none, and
 * commands with their categories.
 */
interface UserAccess
{
    /** A command's name, as a command's file is named: letters and digits, starting with a letter. */
    public const COMMAND = ['type' => 'string', 'pattern' => People::COMMAND_NAME];

    /** The schema of allowed()'s answer: a list of commands' names. */
    public const ALLOWED = ['type' => 'array', 'items' => self::COMMAND];

    /**
     * Returns which of the commands named a person may run, as ALLOWED says: in the project given, or globally with null.
     *
     * The engine's question never mixes scopes: with a project it names only
     * project commands, with none only global ones. It names only commands
     * that need a grant.
     *
     * It answers from the user id alone, as projects() does: on a project's own
     * host, where the installation declares its hosts, both are asked in a
     * request whose identify() was never asked (Caller::fromPass()), and
     * everywhere, for a page an agent of theirs reads, in one whose identify()
     * named nobody (Caller::takePass()).
     *
     * And it answers for the person, whole, whoever calls for them. An agent
     * identify() names is no business of this method's nor of projects()':
     * neither is told of it, and neither narrows its answer by something
     * identify() remembered. The engine asks UserAgentAccess beside them, and
     * keeps the lower of the two answers.
     *
     * It answers as things are when it is asked: the engine keeps each answer
     * for its request, and asks the same again only once it had to wait before
     * it changes a project, since rights go while it waits.
     *
     * @param array<string, string> $commands each command's name, with its category's name
     * @return list<string>
     */
    public function allowed(string $userId, ?string $project, array $commands): array;

    /**
     * Is told that a project was created by a person, who becomes the implementation's data.
     *
     * The person was recognized as the request began, and may have been
     * deleted since: an implementation that deletes people throws here rather
     * than keep a project whose owner is nobody. The project is then undone.
     */
    public function projectCreated(string $project, string $userId): void;

    /**
     * Is told that a project is gone: the implementation forgets what it holds about it; an id it holds nothing about changes nothing.
     *
     * This decides nothing about who may delete it: that is allowed()'s answer,
     * asked before as for any command.
     *
     * An implementation may be the one that deletes: with a person, the
     * projects they own (UserAccounts::operation() shows the order). It calls
     * qs_projects_delete($projects, $deletedBy), a function of the engine's
     * (<secure>/src/functions/projectDeletion.php), which asks nobody whether
     * it may: whoever calls it has decided it, on what is so at that moment.
     * None goes before all are set aside. `outcome` is `deleted`; `busy`, with
     * the project in use, none of them deleted; `failed` when this method, or
     * membership(), threw, those told before being gone and named; or
     * `refused` for what is no project's id. It never ends the request.
     *
     * So this method, and membership('deleteProject') when `$deletedBy` names
     * somebody, may be called while the implementation is answering
     * operation(). A lock it holds there that this one takes would be waited
     * for by whoever holds it: hold none of these, or know that it is held.
     * Until this method returns, the project's name may still be read:
     * qs_project_name_in(qs_project_removing_path($project)).
     */
    public function projectDeleted(string $project): void;

    /** A project's id: letters, digits and hyphens. */
    public const PROJECT = ['type' => 'string', 'pattern' => People::PROJECT_ID];

    /**
     * The schema of projects()'s answer: projects, a list of projects' ids; selected, the project the person selected, or null.
     *
     * The engine reads the selected project only with the list, which checks
     * it: one not among the list is no wrong answer, a project deleted or left
     * makes it so, and the engine hands it to nobody.
     */
    public const PROJECTS = [
        'type' => 'object',
        'required' => ['projects', 'selected'],
        'properties' => [
            'projects' => ['type' => 'array', 'items' => self::PROJECT],
            'selected' => ['type' => ['string', 'null']] + self::PROJECT,
        ],
        'additionalProperties' => false,
    ];

    /**
     * Returns every project a person belongs to, unpaged, with the one they selected, or null, as PROJECTS says: a project's name is the engine's, so the engine sorts and cuts the page.
     *
     * It answers from the user id alone, as allowed() does, and for the same reasons:
     * an agent's projects are the engine's to cut from these.
     *
     * @return array{projects: list<string>, selected: string|null}
     */
    public function projects(string $userId): array;

    /**
     * Saves the project a person selects, which the engine has found among their projects(); projects() answers it from then on.
     *
     * The engine asks it only for a person recognized, with a project among
     * the list projects() answered them. The selection grants nothing: the
     * engine asks allowed() for each command, whatever is selected.
     */
    public function selectProject(string $userId, string $project): void;
}
