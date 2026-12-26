<?php
/**
 * previewHostsSetup.php — what setup.sh and setup.bat ask about the hosts of an installation (their item 14, Preview addresses,
 * and setup.sh's check).
 *
 * THE RULE IS qs_hosts_checked()'S ALONE (previewHosts.php), which every request is held to: a script that held the names to a
 * rule of its own could write a file the engine refuses, and a hosts.php that is wrong stops every request, the panel's too.
 * So a script holds what was typed to the characters a host can have, writes the text of the file itself, and asks here whether
 * what it wrote is right.
 *
 * Nothing here writes, and nothing of the engine calls it. Run as root, setup.sh asks as the account PHP runs as: an answer is
 * then that account's word, which setup shows and compares, and never writes.
 */

declare(strict_types=1);

require_once __DIR__ . '/previewHosts.php';

/**
 * One question of a setup script, and its answer: lines `name=value`, the first of them `is=…`.
 *
 *   file <path>                 what a hosts.php says: right, with panel= and projects= as it writes them; wrong, with key= and
 *                               must=, the key that is wrong and what it must hold; unread, when this account cannot read it
 *   panel <host>                right or wrong, for the panel's host alone
 *   hosts <host> <pattern>      right or wrong, for the two together
 *   answers <host> <path>       whether QuickSite's routes check answers there: answers, with at= the address; other, with at=
 *                               too, when something answers and it is no such answer; silent, when nothing does; unasked,
 *                               where PHP has nothing to ask with
 *
 * @param list<string> $asked the question, then its values
 */
function qs_hosts_setup(array $asked): string
{
    $first = (string) ($asked[1] ?? '');
    $second = (string) ($asked[2] ?? '');
    $answer = match ($asked[0] ?? '') {
        'file' => qs_hosts_setup_file($first),
        'panel' => qs_hosts_setup_said(qs_hosts_checked(['panel' => $first]), 'panel'),
        'hosts' => qs_hosts_setup_said(qs_hosts_checked(['panel' => $first, 'projects' => $second])),
        'answers' => qs_hosts_setup_answers($first, $second),
        default => [],
    };
    $lines = '';
    foreach ($answer as $name => $value) {
        $lines .= $name . '=' . preg_replace('/[\x00-\x1f\x7f]/', '?', $value) . "\n";
    }
    return $lines;
}

/**
 * What the rule answered, as a script reads it.
 *
 * @param array<string, mixed> $checked qs_hosts_checked()'s answer
 * @param string|null          $alone   the one key asked about: another that is wrong is then no fault
 * @return array<string, string>
 */
function qs_hosts_setup_said(array $checked, ?string $alone = null): array
{
    return isset($checked['hosts']) || ($alone !== null && $checked['key'] !== $alone)
        ? ['is' => 'right']
        : ['is' => 'wrong', 'key' => $checked['key'], 'must' => $checked['must']];
}

/**
 * What a hosts.php says, read as qs_hosts() reads it, and told where that one ends the request.
 *
 * @return array<string, string>
 */
function qs_hosts_setup_file(string $file): array
{
    if (!is_file($file) || !is_readable($file)) {
        return ['is' => 'unread'];
    }
    $returned = null;
    $brokenAt = null;
    ob_start(); // a file that is no PHP prints itself
    try {
        $returned = (static fn (): mixed => require $file)();
    } catch (\Throwable $fault) {
        $brokenAt = $fault->getLine();
    } finally {
        ob_end_clean();
    }
    if ($brokenAt !== null) {
        return ['is' => 'wrong', 'key' => '', 'must' => 'it is no PHP that can run, see its line ' . $brokenAt];
    }
    $said = qs_hosts_setup_said(qs_hosts_checked($returned));
    return $said['is'] === 'right' ? $said + ['panel' => $returned['panel'], 'projects' => $returned['projects']] : $said;
}

/**
 * Whether QuickSite's routes check answers at a host, asked over HTTPS and over HTTP side by side, a few seconds at most: which
 * scheme an installation is served under is the web server's to know.
 *
 * @param string $path the check's path, the URL space first when there is one
 * @return array<string, string>
 */
function qs_hosts_setup_answers(string $host, string $path): array
{
    if (!function_exists('curl_multi_init')) {
        return ['is' => 'unasked'];
    }
    $many = curl_multi_init();
    $asked = [];
    foreach (['https://', 'http://'] as $scheme) {
        $one = curl_init($scheme . $host . $path);
        curl_setopt_array($one, [CURLOPT_NOBODY => true, CURLOPT_HEADER => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROXY => '', CURLOPT_NOSIGNAL => true, CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 4]);
        curl_multi_add_handle($many, $one);
        $asked[$scheme . $host . $path] = $one;
    }
    do {
        $going = curl_multi_exec($many, $running);
        if ($running) {
            curl_multi_select($many, 0.2);
        }
    } while ($running && $going === CURLM_OK);
    $other = null;
    foreach ($asked as $address => $one) {
        $status = curl_getinfo($one, CURLINFO_RESPONSE_CODE);
        // A redirect to the other scheme is that scheme's to answer for.
        $other ??= $status > 0 && !in_array($status, [301, 302, 307, 308], true) ? $address : null;
        if ($status === 204 && preg_match('/^X-QuickSite-Routes: 1\r?$/mi', (string) curl_multi_getcontent($one)) === 1) {
            return ['is' => 'answers', 'at' => $address];
        }
    }
    return $other === null ? ['is' => 'silent'] : ['is' => 'other', 'at' => $other];
}
