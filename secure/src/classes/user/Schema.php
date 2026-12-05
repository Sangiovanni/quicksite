<?php
/**
 * The validator of the user interface's answers: a schema, in the part of
 * JSON Schema the contract's schemas use, checked when it is built, that
 * answers every error of a value.
 */

declare(strict_types=1);

namespace QuickSite;

use InvalidArgumentException;
use LogicException;

/**
 * A schema of the contract, checked when it is built, that checks a value and answers every error it has, each as a JSON Pointer and a code, never a word of the value.
 *
 * Its keywords mean what JSON Schema, draft 2020-12, says they mean, and are
 * the ten the contract's schemas use: type, required, properties,
 * additionalProperties (false alone), items, minLength, maxLength, minimum,
 * maximum and pattern. A schema that names any other is refused when it is
 * built: that is a fault of the engine's own code, never of an answer.
 *
 * A value is held as PHP holds a JSON value: null, a boolean, an integer, a
 * finite float, a UTF-8 string, or an array, read as json_encode writes it:
 * a list when its keys are 0, 1, 2… in order, an empty array included, an
 * object otherwise. An object of any class is no JSON value.
 */
final class Schema
{
    /** The types the keyword type names. */
    private const TYPES = ['string', 'integer', 'number', 'boolean', 'array', 'object', 'null'];

    /**
     * The delimiter put around a pattern: a byte that never occurs in UTF-8,
     * so no pattern holds it, and the pattern reaches PCRE exactly as it is
     * written. A slash in a pattern is a slash, never the pattern's end.
     */
    private const DELIMITER = "\xFF";

    /** @var array<string, mixed> the schema's keywords in their order, each with its value made ready for the check */
    private readonly array $rules;

    /**
     * Builds a schema from its value, a PHP array, and checks it before anything else.
     *
     * @param mixed $schema the schema, as the contract's constants hold one
     * @param string $name the name its problems give it
     * @throws LogicException when the schema isn't valid: a keyword this validator doesn't take, a keyword with a value of the wrong kind, a pattern that doesn't compile
     */
    public function __construct(mixed $schema, public readonly string $name)
    {
        $problems = [];
        $rules = self::prepare($schema, '', $problems);
        if ($problems !== []) {
            throw new LogicException('The schema of ' . $name . ' is not valid: ' . implode('; ', $problems) . '.');
        }
        $this->rules = $rules;
    }

    /**
     * Checks a value against the schema, and returns every error it has, in the schema's order; none when the value fits.
     *
     * The errors come in the order of the schema's keywords; within
     * properties, in the order of its members; within items, in the order of
     * the value's items. Each error is {field, code}: a JSON Pointer to the
     * value that fails ("" for the value itself), and validation.<keyword>
     * with the keyword in lowercase snake case. An error holds no sentence:
     * nothing the validator answers is made from the value.
     *
     * @return list<array{field: string, code: string}>
     * @throws InvalidArgumentException when the value isn't a JSON value: a string that isn't UTF-8, a number JSON can't hold, an object of any class
     */
    public function check(mixed $value): array
    {
        if (self::firstNotJson($value) !== null) {
            throw new InvalidArgumentException('A schema checks JSON values only.');
        }
        $errors = [];
        self::checkValue($this->rules, $value, '', $errors);
        return $errors;
    }

    /**
     * Returns the pointer to the first value that isn't JSON's, at any depth, or null when there is none: a string that isn't UTF-8, a number JSON can't hold, an object of any class; a member's name that isn't UTF-8 is pointed to by the value that holds it.
     */
    public static function firstNotJson(mixed $value, string $field = ''): ?string
    {
        if ($value === null || is_bool($value) || is_int($value)) {
            return null;
        }
        if (is_float($value)) {
            return is_finite($value) ? null : $field;
        }
        if (is_string($value)) {
            return self::isUtf8($value) ? null : $field;
        }
        if (!is_array($value)) {
            return $field;
        }
        foreach ($value as $name => $item) {
            if (is_string($name) && !self::isUtf8($name)) {
                return $field;
            }
            $found = self::firstNotJson($item, $field . '/' . self::escape((string) $name));
            if ($found !== null) {
                return $found;
            }
        }
        return null;
    }

    /**
     * Tells whether a text is valid UTF-8: overlong forms, encoded surrogates and code points above U+10FFFF are not.
     */
    public static function isUtf8(string $text): bool
    {
        return preg_match('//u', $text) === 1;
    }

    /**
     * Returns a member's name as a JSON Pointer writes it: ~ as ~0, / as ~1.
     */
    public static function escape(string $name): string
    {
        return str_replace(['~', '/'], ['~0', '~1'], $name);
    }

    /**
     * Checks a schema's keywords, in their order, and returns them ready for the check; each problem found is added to $problems.
     *
     * @param list<string> $problems
     * @return array<string, mixed>
     */
    private static function prepare(mixed $schema, string $path, array &$problems): array
    {
        if (!is_array($schema) || ($schema !== [] && array_is_list($schema))) {
            $problems[] = '"' . $path . '" must be a schema, an array of keywords';
            return [];
        }
        $rules = [];
        foreach ($schema as $keyword => $value) {
            $keyword = (string) $keyword;
            $at = $path . '/' . self::escape($keyword);
            $problem = null;
            switch ($keyword) {
                case 'type':
                    $types = is_string($value) ? [$value] : $value;
                    if (!is_array($types) || $types === [] || !array_is_list($types) || !self::areDistinctStrings($types)
                        || array_diff($types, self::TYPES) !== []) {
                        $problem = 'must be one of the types string, integer, number, boolean, array, object and null, or a list of them, each named once';
                        break;
                    }
                    $rules[$keyword] = $types;
                    break;
                case 'required':
                    if (!is_array($value) || !array_is_list($value) || !self::areDistinctStrings($value)) {
                        $problem = 'must be a list of member names, each named once';
                        break;
                    }
                    $rules[$keyword] = $value;
                    break;
                case 'properties':
                    if (!is_array($value) || ($value !== [] && array_is_list($value))) {
                        $problem = 'must be an array whose members are schemas';
                        break;
                    }
                    $rules[$keyword] = [];
                    foreach ($value as $name => $member) {
                        $rules[$keyword][$name] = self::prepare($member, $at . '/' . self::escape((string) $name), $problems);
                    }
                    break;
                case 'additionalProperties':
                    if ($value !== false) {
                        $problem = 'must be false, the only value this validator takes';
                        break;
                    }
                    $rules[$keyword] = false;
                    break;
                case 'items':
                    $rules[$keyword] = self::prepare($value, $at, $problems);
                    break;
                case 'minLength':
                case 'maxLength':
                    if (!is_int($value) || $value < 0) {
                        $problem = 'must be an integer, 0 or more';
                        break;
                    }
                    $rules[$keyword] = $value;
                    break;
                case 'minimum':
                case 'maximum':
                    if (!is_int($value)) {
                        $problem = 'must be an integer';
                        break;
                    }
                    $rules[$keyword] = $value;
                    break;
                case 'pattern':
                    if (!is_string($value)) {
                        $problem = 'must be a string';
                        break;
                    }
                    // A backslash at the very end would escape the delimiter
                    // added after the pattern.
                    if ((strlen($value) - strlen(rtrim($value, '\\'))) % 2 === 1) {
                        $problem = 'ends with a backslash that escapes nothing';
                        break;
                    }
                    $regex = self::DELIMITER . $value . self::DELIMITER . 'u';
                    if (!self::compiles($regex)) {
                        $problem = 'does not compile';
                        break;
                    }
                    $rules[$keyword] = $regex;
                    break;
                default:
                    $problem = 'is not a keyword of this validator';
            }
            if ($problem !== null) {
                $problems[] = '"' . $at . '" ' . $problem;
            }
        }
        return $rules;
    }

    /**
     * Checks a value against a schema's rules, keyword by keyword in their order, and adds each error found to $errors.
     *
     * A keyword that concerns one type says nothing about a value of another:
     * minLength passes a number, required passes a string.
     *
     * @param array<string, mixed> $rules
     * @param list<array{field: string, code: string}> $errors
     */
    private static function checkValue(array $rules, mixed $value, string $field, array &$errors): void
    {
        $kind = self::kind($value);
        $members = $kind === 'object' ? $value : [];
        foreach ($rules as $keyword => $rule) {
            switch ($keyword) {
                case 'type':
                    if (!self::isOfType($value, $kind, $rule)) {
                        $errors[] = ['field' => $field, 'code' => 'validation.type'];
                    }
                    break;
                case 'required':
                    foreach ($kind === 'object' ? $rule : [] as $name) {
                        if (!array_key_exists($name, $members)) {
                            $errors[] = ['field' => $field . '/' . self::escape($name), 'code' => 'validation.required'];
                        }
                    }
                    break;
                case 'properties':
                    foreach ($rule as $name => $memberRules) {
                        if (array_key_exists($name, $members)) {
                            self::checkValue($memberRules, $members[$name], $field . '/' . self::escape((string) $name), $errors);
                        }
                    }
                    break;
                case 'additionalProperties':
                    foreach ($members as $name => $member) {
                        if (!array_key_exists($name, $rules['properties'] ?? [])) {
                            $errors[] = ['field' => $field . '/' . self::escape((string) $name), 'code' => 'validation.additional_properties'];
                        }
                    }
                    break;
                case 'items':
                    foreach ($kind === 'array' ? $value : [] as $index => $item) {
                        self::checkValue($rule, $item, $field . '/' . $index, $errors);
                    }
                    break;
                case 'minimum':
                    if ($kind === 'number' && $value < $rule) {
                        $errors[] = ['field' => $field, 'code' => 'validation.minimum'];
                    }
                    break;
                case 'maximum':
                    if ($kind === 'number' && $value > $rule) {
                        $errors[] = ['field' => $field, 'code' => 'validation.maximum'];
                    }
                    break;
                case 'minLength':
                    if ($kind === 'string' && self::length($value) < $rule) {
                        $errors[] = ['field' => $field, 'code' => 'validation.min_length'];
                    }
                    break;
                case 'maxLength':
                    if ($kind === 'string' && self::length($value) > $rule) {
                        $errors[] = ['field' => $field, 'code' => 'validation.max_length'];
                    }
                    break;
                case 'pattern':
                    // A match PCRE fails to run, at its backtrack or recursion
                    // limit, answers false: never a match.
                    if ($kind === 'string' && preg_match($rule, $value) !== 1) {
                        $errors[] = ['field' => $field, 'code' => 'validation.pattern'];
                    }
                    break;
            }
        }
    }

    /**
     * Tells whether a pattern, delimited, compiles; PCRE's own warning is kept out of the output.
     */
    private static function compiles(string $regex): bool
    {
        set_error_handler(static fn (): bool => true);
        try {
            return preg_match($regex, '') !== false;
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Returns the JSON kind of a value: null, boolean, number, string, array (a list) or object.
     */
    private static function kind(mixed $value): string
    {
        return match (true) {
            $value === null => 'null',
            is_bool($value) => 'boolean',
            is_int($value), is_float($value) => 'number',
            is_string($value) => 'string',
            default => array_is_list($value) ? 'array' : 'object',
        };
    }

    /**
     * Tells whether a value has one of the types named; an integer is a number too, and JSON Schema counts as an integer any number whose fraction is zero, 2.0 included: the caller refuses every float after this check.
     *
     * @param list<string> $types
     */
    private static function isOfType(mixed $value, string $kind, array $types): bool
    {
        foreach ($types as $type) {
            if ($type === $kind || ($type === 'integer' && (is_int($value) || (is_float($value) && floor($value) === $value)))) {
                return true;
            }
        }
        return false;
    }

    /**
     * Counts the characters of a UTF-8 text: its Unicode code points, not its bytes.
     */
    private static function length(string $text): int
    {
        // Every byte of UTF-8 starts a character except a continuation byte,
        // from 0x80 to 0xBF.
        return strlen($text) - (int) preg_match_all('/[\x80-\xBF]/', $text);
    }

    /**
     * Tells whether a list holds only strings, each once.
     *
     * @param array<array-key, mixed> $list
     */
    private static function areDistinctStrings(array $list): bool
    {
        foreach ($list as $item) {
            if (!is_string($item)) {
                return false;
            }
        }
        return count(array_unique($list, SORT_STRING)) === count($list);
    }
}
