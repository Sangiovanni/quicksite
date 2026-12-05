<?php
/**
 * The user interface, its optional part about stars: the projects a person
 * starred, which the panel lists first.
 */

declare(strict_types=1);

namespace QuickSite;

/**
 * What an implementation of the user interface may keep of a person's stars: starProject(), starring or unstarring one of their projects, and stars(), answering the ones they starred.
 *
 * Optional: an implementation that keeps no stars doesn't implement it. A star
 * is a person's preference about their own lists, as the project they
 * selected is: it grants nothing, and the engine asks allowed() for each
 * command whatever is starred.
 */
interface UserStars
{
    /**
     * The schema of stars()'s answer: a list of projects' ids.
     *
     * A project not among the person's projects() is no wrong answer, a
     * project deleted or left makes it so, and neither is an id named twice:
     * the engine drops them, so that no reader meets them.
     */
    public const STARS = ['type' => 'array', 'items' => UserAccess::PROJECT];

    /**
     * Stars a project for a person, or with starred false takes the star back; starring one starred, or unstarring one that isn't, changes nothing. stars() answers it from then on.
     *
     * The engine asks it only for a person recognized, with a project among
     * the list projects() answered them.
     */
    public function starProject(string $userId, string $project, bool $starred): void;

    /**
     * Returns the projects a person starred, as STARS says, in any order: the engine orders a person's projects by their names, which are its own.
     *
     * @return list<string>
     */
    public function stars(string $userId): array;
}
