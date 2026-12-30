<?php
/**
 * The example's settings: the shipped file's values, each replaced by the
 * deployer's file's when it gives one.
 */

declare(strict_types=1);

namespace QuickSite\UserExamples;

use QuickSite\Schema;
use QuickSite\UserCapabilities;
use RuntimeException;

/**
 * Reads the example's settings: every key from the shipped file, each replaced by the deployer's file when it gives one, both files checked whole.
 *
 * Each file returns an array of settings by key. The shipped file gives
 * every key; the deployer's, when it is there, any of them. A key unknown,
 * a value of the wrong type or out of its range, in either file, stops the
 * call, and PHP's error log names the file and the key, never the value; so
 * does a file that leaves two keys that don't go together, naming both
 * (agreed()). A deployer's file that can't be told there or
 * absent, or can't be read, stops the call too: it never gives way to the
 * shipped one.
 */
final class Settings
{
    /** The shipped file, in the example's folder: read as the values that apply. */
    public const SHIPPED = 'settings/accounts.php.example';

    /** The deployer's file, in their own folder. */
    public const DEPLOYER = 'settings/accounts.php';

    /** Each key, with the type of its value and its range: a boolean; an integer from min, up to max when it has one; an address, null or an address of the contract's shape; or integers, a list of one to most of them, each from min to max. */
    public const KEYS = [
        'sign_in' => ['type' => 'bool'],
        'sign_in_elsewhere' => ['type' => 'address'],
        'account_elsewhere' => ['type' => 'address'],
        'register' => ['type' => 'bool'],
        'change_password' => ['type' => 'bool'],
        'delete_account' => ['type' => 'bool'],
        'password_min_length' => ['type' => 'int', 'min' => 1, 'max' => Passwords::MAX_BYTES],
        'max_accounts' => ['type' => 'int', 'min' => 0],
        'storage_bytes' => ['type' => 'int', 'min' => 0],
        'register_per_address_per_minute' => ['type' => 'int', 'min' => 0],
        'register_per_hour' => ['type' => 'int', 'min' => 0],
        'sign_in_failures_per_address' => ['type' => 'int', 'min' => 0],
        'sign_in_window_minutes' => ['type' => 'int', 'min' => 0],
        'find_people' => ['type' => 'bool'],
        'find_people_limit' => ['type' => 'int', 'min' => 0],
        'find_people_window_minutes' => ['type' => 'int', 'min' => 0],
        'session_idle_minutes' => ['type' => 'int', 'min' => 5, 'max' => 43200],
        'session_lifetime_hours' => ['type' => 'int', 'min' => 1, 'max' => 8760],
        'sweep_one_in' => ['type' => 'int', 'min' => 0],
        'agent_tokens' => ['type' => 'bool'],
        'agent_tokens_each' => ['type' => 'int', 'min' => 1, 'max' => 50],
        'agent_connect_minutes' => ['type' => 'int', 'min' => 1, 'max' => 60],
        'agent_idle_minutes' => ['type' => 'ints', 'min' => 5, 'max' => 43200, 'most' => 6],
        'agent_idle_minutes_chosen' => ['type' => 'int', 'min' => 5, 'max' => 43200],
        'agent_changes' => ['type' => 'int', 'min' => 0],
        'agent_changes_most' => ['type' => 'int', 'min' => 1],
        'agent_token_days' => ['type' => 'int', 'min' => 1, 'max' => 366],
    ];

    /**
     * Returns every setting, by key, in the order of KEYS: the deployer's file's value when it gives one, the shipped file's otherwise.
     *
     * @return array{sign_in: bool, sign_in_elsewhere: string|null, account_elsewhere: string|null, register: bool, change_password: bool, delete_account: bool, password_min_length: int, max_accounts: int, storage_bytes: int, register_per_address_per_minute: int, register_per_hour: int, sign_in_failures_per_address: int, sign_in_window_minutes: int, find_people: bool, find_people_limit: int, find_people_window_minutes: int, session_idle_minutes: int, session_lifetime_hours: int, sweep_one_in: int, agent_tokens: bool, agent_tokens_each: int, agent_connect_minutes: int, agent_idle_minutes: non-empty-list<int>, agent_idle_minutes_chosen: int, agent_changes: int, agent_changes_most: int, agent_token_days: int}
     * @throws RuntimeException when a file is wrong, or can't be read, or whether the deployer's is there can't be told
     */
    public static function read(string $shippedFile, string $deployerFile): array
    {
        $settings = self::checked($shippedFile);
        foreach (array_keys(self::KEYS) as $key) {
            if (!array_key_exists($key, $settings)) {
                Files::stop('the settings file ' . Files::name($shippedFile) . ' is wrong: it gives no value to the key ' . $key . '.');
            }
        }
        self::agreed($settings, $shippedFile);
        if (Files::present($deployerFile)) {
            $settings = self::checked($deployerFile) + $settings;
            self::agreed($settings, $deployerFile);
        }
        $ordered = [];
        foreach (array_keys(self::KEYS) as $key) {
            $ordered[$key] = $settings[$key];
        }
        return $ordered;
    }

    /**
     * Returns the settings a file gives, each key known and each value of its type and range.
     *
     * @return array<string, bool|int|string|list<int>|null>
     * @throws RuntimeException when the file is wrong, or can't be read
     */
    private static function checked(string $file): array
    {
        $settings = Files::load($file);
        if (!is_array($settings)) {
            Files::stop('the settings file ' . Files::name($file) . ' is wrong: it returns ' . get_debug_type($settings) . ', not an array of settings by key.');
        }
        foreach ($settings as $key => $value) {
            $rule = is_string($key) ? (self::KEYS[$key] ?? null) : null;
            if ($rule === null) {
                Files::stop('the settings file ' . Files::name($file) . ' is wrong: the key ' . Files::quote($key) . ' is no setting of the example.');
            }
            $fits = match ($rule['type']) {
                'bool' => is_bool($value),
                'address' => self::isAddress($value),
                'ints' => is_array($value) && array_is_list($value) && $value !== [] && count($value) <= $rule['most']
                    && array_filter($value, static fn (mixed $one): bool => !is_int($one) || $one < $rule['min'] || $one > $rule['max']) === [],
                default => is_int($value) && $value >= $rule['min'] && (!isset($rule['max']) || $value <= $rule['max']),
            };
            if (!$fits) {
                $range = match ($rule['type']) {
                    'bool' => 'true or false',
                    'address' => 'null or an address of at most 2048 characters: http:// or https:// and a host, or a path from /',
                    'ints' => 'a list of 1 to ' . $rule['most'] . ' integers, each from ' . $rule['min'] . ' to ' . $rule['max'],
                    default => 'an integer from ' . $rule['min'] . (isset($rule['max']) ? ' to ' . $rule['max'] : ''),
                };
                Files::stop('the settings file ' . Files::name($file) . ' is wrong: the key ' . $key . ' must be ' . $range . '.');
            }
        }
        return $settings;
    }

    /**
     * Stops the call when two settings, as a file leaves them, don't go together: sign_in on while sign_in_elsewhere gives an address, which is where people go when signing in isn't offered; or agent_idle_minutes_chosen none of agent_idle_minutes, the times offered.
     *
     * @param array<string, bool|int|string|list<int>|null> $settings
     * @throws RuntimeException when they don't
     */
    private static function agreed(array $settings, string $file): void
    {
        if ($settings['sign_in'] === true && $settings['sign_in_elsewhere'] !== null) {
            Files::stop('the settings file ' . Files::name($file) . ' is wrong: sign_in is true while sign_in_elsewhere gives an address, which is for when signing in is off: turn sign_in off, or set sign_in_elsewhere to null.');
        }
        if (!in_array($settings['agent_idle_minutes_chosen'], $settings['agent_idle_minutes'], true)) {
            Files::stop('the settings file ' . Files::name($file) . ' is wrong: agent_idle_minutes_chosen is none of the times agent_idle_minutes offers: give both.');
        }
    }

    /**
     * Tells whether a value is null or an address of the shape the contract gives, checked as the engine checks offers()'s answer.
     */
    private static function isAddress(mixed $value): bool
    {
        static $schema = null;
        $schema ??= new Schema(UserCapabilities::ADDRESS, 'an address in the example\'s settings');
        return $value === null || (is_string($value) && Schema::isUtf8($value) && $schema->check($value) === []);
    }
}
