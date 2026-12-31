<?php
/**
 * Which agents are changing a project now, for whoever has it open in the visual editor: programs that people let call
 * for them (qs_caller_agent()).
 *
 * Nobody has to say that they begin, or that they have done: a project's command log holds each change with the agent that
 * made it. The end of that log is read, and no other file is kept for this.
 *
 * ⚠ IT IS ANSWERED TO EVERY MEMBER OF THE PROJECT, AND A LINE OF THE LOG IS NOT: the history is for whom the user interface
 * grants it to. So what leaves here is an agent's name, its person's and how long ago: never a command, what was sent, nor the
 * id of a line, an agent or a person. Whoever asks all day sees when each change was made.
 *
 * It is a courtesy and no guard: a member who writes a great deal in the log within two minutes hides an agent behind it,
 * until its next change.
 */

declare(strict_types=1);

require_once __DIR__ . '/userInterface.php';
require_once __DIR__ . '/LoggingManagement.php';
require_once __DIR__ . '/quota.php';

/** How long an agent is at work after a change of its own, in seconds. */
const QS_AGENT_AT_WORK_SECONDS = 120;

/** How much of the end of a day's log is read, in bytes: some thousands of ordinary lines. A change further back is not known here. */
const QS_AGENT_WORK_READ_BYTES = 1048576;

if (!function_exists('qs_agents_at_work')) {
    /**
     * The agents at work in a project, and its last change by any agent.
     *
     *   working  each agent whose last change is less than QS_AGENT_AT_WORK_SECONDS old and that has not said since that it
     *            has done (`disconnect`), the last to have changed something first: its name as it was then; its person's as
     *            it is now, null once their account is gone; whether that person is the caller; and for how many seconds
     *            more it is said to work when it changes nothing else, 1 or more, so that whoever asks and is answered no
     *            more knows when to stop saying it
     *   changed  the last change of any agent, at work or not: how many seconds ago, and a mark that tells it from the one
     *            before; null when the ends of today's log and of yesterday's hold none
     *
     * A change is a line that names an agent, that succeeded, and whose command the write rate counts (qs_command_weight()),
     * a backup or an export among them. Yesterday is read too, where today holds no older change than two minutes: for the
     * minutes after midnight, and for a page left open since the evening.
     *
     * An agent whose person has left the project since is said for the rest of its two minutes, though it is refused
     * already: whose a project is, is asked of the user interface for the caller alone.
     *
     * @param string $project one of the caller's projects, which is the asker's to have looked at
     * @return array{working: list<array{name: string, person: string|null, yours: bool, left: int}>, changed: array{ago: int, mark: string}|null}
     */
    function qs_agents_at_work(string $project, int $now): array
    {
        $changed = null;
        $last = [];
        foreach (qs_agent_changes($project, $now) as $change) {
            $ago = max(0, $now - $change['at']);
            $changed ??= ['ago' => $ago, 'mark' => $change['mark']];
            if ($ago >= QS_AGENT_AT_WORK_SECONDS) {
                break;
            }
            $last[$change['person'] . ' ' . $change['id']] ??= $change + ['left' => QS_AGENT_AT_WORK_SECONDS - $ago];
        }

        $names = qs_person_names(array_column($last, 'person'));
        $rates = [];
        $working = [];
        foreach ($last as $change) {
            $person = $change['person'];
            $ended = qs_rate_agent_entry($rates[$person] ??= qs_rate_store_read($person), $change['id'])['ended'];
            if ($ended === null || $ended < $change['at']) {
                $working[] = ['name' => $change['name'], 'person' => $names[$person], 'yours' => $person === qs_caller_id(), 'left' => $change['left']];
            }
        }
        return ['working' => $working, 'changed' => $changed];
    }
}

if (!function_exists('qs_agent_changes')) {
    /**
     * The changes agents made to a project, the last first, from the ends of today's log and of yesterday's. A line dated later
     * than now was written before the clock was set back, and says nothing of when.
     *
     * @return Generator<int, array{at: int, id: string, name: string, person: string, mark: string}>
     */
    function qs_agent_changes(string $project, int $now): Generator
    {
        // Most lines name no agent: those are not read further.
        $read = static function (string $line): ?array {
            $entry = str_contains($line, '"agent":{') ? qs_log_line_ends($line) : null;
            return $entry === null ? null : ['line' => $line] + $entry;
        };
        $met = [];
        foreach ([$now, strtotime('yesterday', $now)] as $day) {
            $file = getLogFilePath(date('Y-m-d', $day), $project);
            if ($file === null) {
                return;
            }
            foreach (qs_log_read_day_back($file, QS_AGENT_WORK_READ_BYTES, $read) as $entry) {
                $agent = $entry['publisher']['agent'] ?? null;
                $person = $entry['publisher']['user_id'] ?? null;
                $status = $entry['result']['http_status'] ?? null;
                $at = strtotime((string) ($entry['timestamp'] ?? ''));
                if (!is_string($agent['id'] ?? null) || !is_string($agent['name'] ?? null) || !is_string($person) || $at === false || $at > $now + 1
                    || !is_int($status) || $status < 200 || $status >= 300 || qs_command_weight((string) ($entry['command'] ?? '')) === 0) {
                    continue;
                }
                // An agent is believed once a line that names it is whole: one cut short may name whom its writer chose.
                if (!isset($met[$person . ' ' . $agent['id']]) && !json_validate($entry['line'])) {
                    continue;
                }
                $met[$person . ' ' . $agent['id']] = true;
                yield ['at' => $at, 'id' => $agent['id'], 'name' => $agent['name'], 'person' => $person,
                    // Four characters: one change in 65,536 has those of the one before, and they are too few to find the line's id from.
                    'mark' => substr(hash('sha256', (string) ($entry['id'] ?? '')), 0, 4)];
            }
        }
    }
}
