<?php
/**
 * What an agent reads to work here: GET /management/account/guide, which the account door answers itself, to a program
 * that calls for a person (qs_caller_agent()) and to nobody else.
 *
 * The text is one tracked file, the same on every installation (secure/admin/texts/agent-guide.md). Its places are filled
 * at each request with what is true at that moment: who the agent calls for, the projects it reaches and what it may run
 * in each, when it ends, the changes it has left. So an agent that lost its way reads it again and is told how things are.
 *
 * WHAT IT MAY RUN IS ASKED OF THE ONE CHECK, qs_caller_allowed(), command by command, as a call is, and so is what a
 * command asks for besides (QS_COMMANDS_ASK_BESIDES): the guide names no role, which the engine knows nothing of, and lists
 * no command whose call would be refused for want of a right.
 *
 * ⚠ A NAME IS WHAT SOMEBODY TYPED, and an agent reads this text as its instructions. So each name (the person's, the
 * agent's, a project's) is written between quotes as a JSON string, cut at a length, where no line of it can end nor begin
 * another and nothing of it is out of sight, and the text says that what stands there is a name and no order.
 */

declare(strict_types=1);

require_once __DIR__ . '/userInterface.php';
require_once __DIR__ . '/AuthManagement.php';
require_once __DIR__ . '/projectIdentity.php';
require_once __DIR__ . '/quota.php';

/** The guide's text, in the secure folder. */
const QS_AGENT_GUIDE_FILE = '/admin/texts/agent-guide.md';

/** How much of a name the text holds, in characters: more than any name the engine and the shipped implementation let somebody give. */
const QS_AGENT_GUIDE_NAME_MAX = 100;

if (!function_exists('qs_agent_guide')) {
    /**
     * The guide of the agent that calls, and the same facts for a program.
     *
     * session says what may be run without repeating a list: families holds each category once, with every command of it that
     * the agent may run somewhere; a project, and anywhere for the commands of no project, name their families. A project
     * where a family's list is shorter says what is missing from it, in without.
     *
     * @return array{guide: string, session: array<string, mixed>}
     * @throws RuntimeException when the text can't be read
     */
    function qs_agent_guide(\QuickSite\Caller $caller): array
    {
        $text = @file_get_contents(SECURE_FOLDER_PATH . QS_AGENT_GUIDE_FILE);
        if ($text === false) {
            throw new RuntimeException('the guide of the agents can\'t be read');
        }
        $may = [];
        foreach (qs_caller_projects()['projects'] as $id) {
            $may[$id] = qs_agent_guide_may('project', $id);
        }
        $anywhere = qs_agent_guide_may('global', null);
        $families = [];
        foreach (loadCategoriesConfig() as $category => $its) {
            $lists = array_filter(array_map(static fn (array $some): array => $some[$category] ?? [], [...array_values($may), $anywhere]));
            if ($lists !== []) {
                $families[$category] = array_values(array_intersect($its['commands'], array_merge(...$lists)));
            }
        }
        $projects = [];
        foreach ($may as $id => $its) {
            $projects[] = [
                'id'       => (string) $id,
                'name'     => qs_project_display_name((string) $id),
                'families' => array_keys($its),
                'without'  => array_merge(...array_values(array_map(static fn (string $family): array => array_values(array_diff($families[$family], $its[$family])), array_keys($its)))),
            ];
        }
        $session = [
            'person'   => qs_person_ref($caller->userId),
            'agent'    => ['id' => $caller->agent['id'], 'name' => $caller->agent['name']],
            'projects' => $projects,
            'anywhere' => array_keys($anywhere),
            'families' => (object) $families,
            'ends_in'  => $caller->endsIn,
            'changes'  => qs_agent_pace($caller->userId, $caller->agent),
        ];
        return ['guide' => strtr($text, qs_agent_guide_places($session)), 'session' => $session];
    }
}

if (!function_exists('qs_agent_guide_may')) {
    /**
     * The commands of a scope the caller may run, with a project or with none, by category; a category with none is left out.
     *
     * @return array<string, list<string>>
     */
    function qs_agent_guide_may(string $scope, ?string $project): array
    {
        $commands = [];
        foreach (loadCategoriesConfig() as $category => $its) {
            if ($its['scope'] === $scope) {
                $commands[$category] = $its['commands'];
            }
        }
        $allowed = array_filter(
            qs_caller_allowed(array_merge(...array_values($commands)), $project),
            static fn (string $command): bool => !isset(QS_COMMANDS_ASK_BESIDES[$command]) || qs_caller_may(QS_COMMANDS_ASK_BESIDES[$command], $project)
        );
        return array_filter(array_map(static fn (array $its): array => array_values(array_intersect($its, $allowed)), $commands));
    }
}

if (!function_exists('qs_agent_guide_name')) {
    /**
     * A name as the text holds it: a JSON string, cut at QS_AGENT_GUIDE_NAME_MAX. What is not seen is written out (a mark that turns the direction of what follows, a space of no width, a line's end), so that the name reads as it is.
     */
    function qs_agent_guide_name(string $name): string
    {
        $name = mb_scrub($name, 'UTF-8');
        if (mb_strlen($name, 'UTF-8') > QS_AGENT_GUIDE_NAME_MAX) {
            $name = mb_substr($name, 0, QS_AGENT_GUIDE_NAME_MAX, 'UTF-8') . '…';
        }
        $json = (string) json_encode($name, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return (string) preg_replace_callback('/[\p{C}\p{Zl}\p{Zp}]/u', static fn (array $m): string => trim((string) json_encode($m[0]), '"'), $json);
    }
}

if (!function_exists('qs_agent_guide_places')) {
    /**
     * What each place of the text holds, for a session as qs_agent_guide() tells it.
     *
     * @param array<string, mixed> $session
     * @return array<string, string>
     */
    function qs_agent_guide_places(array $session): array
    {
        $projects = [];
        foreach ($session['projects'] as $project) {
            $projects[] = '- `' . $project['id'] . '` ' . qs_agent_guide_name($project['name']) . ': ' . ($project['families'] === [] ? 'nothing' : implode(', ', $project['families']))
                . ($project['without'] === [] ? '' : '; but not ' . implode(', ', $project['without']));
        }
        $families = [];
        foreach ((array) $session['families'] as $family => $commands) {
            $families[] = "- $family: " . implode(', ', $commands);
        }
        ['budget' => $budget, 'spent' => $spent, 'left' => $left] = $session['changes'];
        return [
            '{person}'   => $session['person']['name'] === null ? 'the person who connected you' : qs_agent_guide_name($session['person']['name']),
            '{agent}'    => qs_agent_guide_name($session['agent']['name']),
            '{address}'  => rtrim(BASE_URL, '/') . '/management/',
            '{projects}' => $projects === [] ? '- none: what you were given is no longer this person\'s. Tell them, and disconnect.' : implode("\n", $projects),
            '{anywhere}' => $session['anywhere'] === [] ? 'nothing' : implode(', ', $session['anywhere']),
            '{families}' => $families === [] ? '- none' : implode("\n", $families),
            '{ends}'     => $session['ends_in'] === null ? 'when you or its person end it' : 'in ' . qs_agent_guide_time($session['ends_in']) . ' if you send nothing more',
            '{changes}'  => match (true) {
                $budget === null => "No number of changes was set for you: you have made $spent.",
                $budget === 0    => 'You were given no change to make: you only read.',
                default          => "You were given $budget changes to make in all: you have made $spent, and $left are left.",
            },
        ];
    }
}

if (!function_exists('qs_agent_guide_time')) {
    /** A time in English, never longer than it is: "3 hours 59 minutes". Seconds are said under a minute alone. */
    function qs_agent_guide_time(int $seconds): string
    {
        $said = [];
        $left = $seconds < 60 ? max(1, $seconds) : $seconds - $seconds % 60;
        foreach (['day' => 86400, 'hour' => 3600, 'minute' => 60, 'second' => 1] as $unit => $length) {
            $n = intdiv($left, $length);
            $left -= $n * $length;
            if ($n > 0) {
                $said[] = $n . ' ' . $unit . ($n === 1 ? '' : 's');
            }
        }
        return implode(' ', $said);
    }
}
