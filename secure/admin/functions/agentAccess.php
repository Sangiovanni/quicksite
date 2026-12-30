<?php
/**
 * The agents of the person a page is drawn for, as the panel shows them: programs they let call for them, each with a
 * credential of its own that counts for less than they do.
 *
 * They are kept behind the user interface, which offers a person their list as an operation of the account door,
 * listAgentTokens. The panel asks it in the process, once for each page and before its first byte
 * (AdminRouter::agentAccess()): the Agent access page draws from it, and every page's header says while an agent lives.
 * What each agent has spent is not in that list: the engine counts it (quota.php), and it stands beside it here.
 *
 * ⚠ NOTHING OF THIS STOPS A PAGE. The list is the implementation's own answer, whose shape the engine doesn't check
 * beyond the door's: each value is looked at before it is used, one that is not there is not drawn, a name is cut at the
 * contract's length, and a refusal or a fault is no list at all. A slow answer holds the page, as any other of the user
 * interface's does.
 */

declare(strict_types=1);

require_once SECURE_FOLDER_PATH . '/src/functions/userInterface.php';

/** The longest name of an agent, in characters, as the contract has it (UserRecognition::AGENT): a longer one is cut there. */
const QS_ADMIN_AGENT_NAME_MAX = 64;

if (!function_exists('qs_admin_agents_offered')) {
    /** Whether the user interface offers this person the list of their agents: no page, no entry of the menu and no mark without it. */
    function qs_admin_agents_offered(): bool
    {
        return qs_caller_id() !== null && qs_user_offered('listAgentTokens');
    }
}

if (!function_exists('qs_admin_agents')) {
    /**
     * The person's agents, as listAgentTokens answers them (its whole `data`); null where it is not offered, refuses or fails.
     *
     * A fault is written in PHP's error log and ends nothing: qs_user_ask() would answer the crash page, and a list
     * that can't be read must not close the panel to its person.
     *
     * @return array<string, mixed>|null
     */
    function qs_admin_agents(): ?array
    {
        if (!qs_admin_agents_offered()) {
            return null;
        }
        $caller = \QuickSite\Caller::current();
        $sent = count($caller->people->cookies($caller->userRequest));
        try {
            $answer = $caller->people->operation('listAgentTokens', [], $caller->userId, $caller->userRequest);
            qs_user_cookies_send($caller, $sent);
        } catch (\Throwable $fault) {
            error_log('QuickSite: ' . qs_user_fault_line($fault));
            return null;
        }
        $data = $answer['data'] ?? null;
        return ($answer['status'] ?? null) === 200 && is_array($data['agents'] ?? null) && array_is_list($data['agents']) ? $data : null;
    }
}

if (!function_exists('qs_admin_agents_spent')) {
    /**
     * What each agent of a list has spent of its number of changes, by its id: the engine's own count (qs_agent_pace()), read once for them all.
     *
     * @param array<string, mixed>|null $list as qs_admin_agents() answers it
     * @return array<string, int>
     */
    function qs_admin_agents_spent(?array $list): array
    {
        $spent = [];
        if ($list !== null) {
            require_once SECURE_FOLDER_PATH . '/src/functions/quota.php';
            $data = qs_rate_store_read((string) qs_caller_id());
            foreach ($list['agents'] as $agent) {
                if (is_string($agent['id'] ?? null)) {
                    $spent[$agent['id']] = qs_agent_pace('', ['id' => $agent['id'], 'name' => '', 'budget' => null], $data)['spent'];
                }
            }
        }
        return $spent;
    }
}

if (!function_exists('qs_admin_agent_mark')) {
    /**
     * What the header says of a person's agents, the first that is true, or null when none of it is:
     *
     *   asks     a program asks to connect, and waits for its person's word
     *   doubt    one that lives was connected with a code somebody else came with too (qs_admin_agent_doubted())
     *   reached  one that lives has made the changes it was allowed; one allowed none only reads, and is never that
     *   lives    one or more are connected
     *
     * js/core/agents.js says the same after a change that no reload follows.
     *
     * @param array<string, mixed>|null $list  as qs_admin_agents() answers it
     * @param array<string, int> $spent        as qs_admin_agents_spent() answers it
     * @return array{kind: string, name: string, count: int, ago: int|null}|null name: the agent it is about, the last to
     *         have sent something for `lives`, and every one doubted for `doubt` (qs_admin_agent_names()); count: how many are connected; ago: the seconds since the last request of any of them
     */
    function qs_admin_agent_mark(?array $list, array $spent): ?array
    {
        $asks = $reached = $last = null;
        $doubted = [];
        $waits = is_int($list['allows']['connect_minutes'] ?? null) ? $list['allows']['connect_minutes'] : null;
        $count = 0;
        foreach ($list['agents'] ?? [] as $agent) {
            if (!is_string($agent['name'] ?? null) || !is_string($agent['id'] ?? null)) {
                continue;
            }
            $state = $agent['state'] ?? null;
            if ($state === 'asked') {
                $asks ??= $agent;
            } elseif ($state === 'connected') {
                $count++;
                if (qs_admin_agent_doubted($agent, $waits)) {
                    $doubted[] = $agent;
                }
                $changes = $agent['changes'] ?? null;
                if (is_int($changes) && $changes > 0 && ($spent[$agent['id']] ?? 0) >= $changes) {
                    $reached ??= $agent;
                }
                if ($last === null || qs_admin_agent_last_use($agent) > qs_admin_agent_last_use($last)) {
                    $last = $agent;
                }
            }
        }
        $said = $asks ?? $doubted[0] ?? $reached ?? $last;
        if ($said === null) {
            return null;
        }
        $used = $last === null ? 0 : qs_admin_agent_last_use($last);
        return [
            'kind'  => match (true) { $asks !== null => 'asks', $doubted !== [] => 'doubt', $reached !== null => 'reached', default => 'lives' },
            'name'  => $asks === null && $doubted !== [] ? qs_admin_agent_names($doubted) : qs_admin_agent_names([$said]),
            'count' => $count,
            'ago'   => $used > 0 && is_int($list['now'] ?? null) ? max(0, $list['now'] - $used) : null,
        ];
    }
}

if (!function_exists('qs_admin_agent_names')) {
    /** Agents by their names, each cut at the contract's length, the three first of them when there are more. */
    function qs_admin_agent_names(array $agents): string
    {
        $names = array_map(static fn (array $agent): string => mb_strlen($agent['name'], 'UTF-8') > QS_ADMIN_AGENT_NAME_MAX ? mb_substr($agent['name'], 0, QS_ADMIN_AGENT_NAME_MAX, 'UTF-8') . '…' : $agent['name'], array_slice($agents, 0, 3));
        return implode(', ', $names) . (count($agents) > 3 ? '…' : '');
    }
}

if (!function_exists('qs_admin_agent_doubted')) {
    /**
     * Whether an agent that lives may not be its person's own: somebody else came with its code while the code could still be of use to them, up to so many minutes after it connected, the ones the installation says it waits; whenever it was, where it doesn't say.
     *
     * The one who came first was given the token: if that was a stranger, the
     * person's own program is the one that came second. Whoever reads the text
     * later can do nothing with it, and nothing is said of them.
     */
    function qs_admin_agent_doubted(array $agent, ?int $minutes): bool
    {
        [$second, $connected] = [$agent['second']['at'] ?? null, $agent['connected']['at'] ?? null];
        return is_int($second) && is_int($connected) && ($minutes === null || $second <= $connected + 60 * $minutes);
    }
}

if (!function_exists('qs_admin_agent_last_use')) {
    /** When an agent sent something last, in seconds since 1970; 0 where the list doesn't say. */
    function qs_admin_agent_last_use(array $agent): int
    {
        $at = $agent['connected']['last_used_at'] ?? null;
        return is_int($at) ? $at : 0;
    }
}
