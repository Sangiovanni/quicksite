<?php
/**
 * RegexPatterns - Centralized regex pattern management
 * 
 * Provides named, documented regex patterns for validation across the project.
 * Supports different character sets (Latin, Extended Latin, Cyrillic, etc.)
 * 
 * Usage:
 *   RegexPatterns::match('language_name', $value)
 *   RegexPatterns::getDescription('language_name')
 *   RegexPatterns::validationError('language_name', 'name', $value)
 * 
 * Adding a pattern:
 *   - A validator is anchored `^…$` AND carries the `D` modifier. Without `D`,
 *     `$` also matches just before a final newline, so `/^[a-z]+$/` accepts
 *     "home\n" — a value no legitimate input has.
 *   - Where a validated value may hold whitespace, the pattern names the
 *     whitespace it means: a plain space in a label, CSS whitespace (space,
 *     tab, LF, CR, FF) in CSS text. Not `\s`, which also matches a vertical
 *     tab and, under `u`, every Unicode space and line separator.
 *   - A detector searches anywhere in a value. It has no `^…$`, so `D` changes
 *     nothing, and a broad whitespace class in it widens what it refuses.
 *   - A pattern is added together with its caller. The catalogue holds only
 *     patterns something uses.
 */

class RegexPatterns
{
    /**
     * Pattern definitions
     * Each pattern has:
     * - 'pattern': The regex pattern
     * - 'description': Human-readable description for error messages
     * - 'examples': Valid examples
     */
    private static array $patterns = [
        // === IDENTIFIERS (strict ASCII) ===
        
        // The shape of a code in the installation's language list (languageRegistry.php): an ISO
        // 639 code as BCP 47 writes a primary language subtag. Whether a code may be USED is the
        // list's question, not this pattern's.
        'language_code' => [
            'pattern' => '/^[a-z]{2,3}$/D',
            'description' => '2 or 3 lowercase letters, an ISO 639 code',
            'examples' => ['en', 'fr', 'zh', 'fil']
        ],

        'identifier_alphanum' => [
            'pattern' => '/^[a-zA-Z0-9_-]+$/D',
            'description' => 'Letters, numbers, underscores, and hyphens',
            'examples' => ['myComponent', 'user-card', 'item_123']
        ],
        
        'component_name' => [
            'pattern' => '/^[a-zA-Z][a-zA-Z0-9_-]{0,63}$/D',
            'description' => 'Component reference: starts with a letter, then letters, numbers, hyphens and underscores (no path separators, no dots)',
            'examples' => ['lang-switch', 'feature-card', 'img-dynamic', 'my_card']
        ],
        
        'file_name_with_ext' => [
            'pattern' => '/^[a-zA-Z0-9_-]+\.[a-zA-Z0-9]+$/D',
            'description' => 'Filename with extension (alphanumeric name, dot, extension)',
            'examples' => ['image.png', 'my-file.pdf', 'document.json']
        ],
        
        'keyframe_name' => [
            'pattern' => '/^[a-zA-Z][a-zA-Z0-9_-]*$/D',
            'description' => 'CSS keyframe/animation name (starts with letter)',
            'examples' => ['fadeIn', 'slide-up', 'bounce_effect']
        ],
        
        // A frame key as CSS writes one: a percentage (decimals allowed), `from` or
        // `to`, or a comma-separated list mixing them. CSS whitespace around the
        // commas, not only a space: the stylesheet parser hands a frame list out
        // with its inner line breaks ("0%,\n    100%"), and the console sends it
        // back as it came.
        'keyframe_selector' => [
            'pattern' => '/^(?:from|to|(?:\d+(?:\.\d+)?|\.\d+)%)(?:[ \t\n\r\f]*,[ \t\n\r\f]*(?:from|to|(?:\d+(?:\.\d+)?|\.\d+)%))*$/iD',
            'description' => 'Keyframe selector: a percentage (decimals allowed), from, or to, or a comma-separated list of them',
            'examples' => ['0%', '12.5%', '100%', 'from', 'to', '0%, 50%, 100%', 'from, to']
        ],
        
        // === HUMAN-READABLE TEXT (Unicode support) ===
        
        // A name in the installation's language list. A combining mark (a vowel
        // sign, a virama) belongs to the letter before it: many scripts spell their
        // own names with them (हिन्दी, தமிழ், বাংলা), and a name made only of marks
        // is not a name. The typographic apostrophes, the parentheses and the
        // Tibetan syllable mark (U+0F0B) are there because the list's own names use
        // them (O‘zbek, Kurdî (kurmancî), བོད་སྐད་). At least one letter.
        'language_name' => [
            'pattern' => '/^(?=.*\p{L})(?:\p{L}\p{M}*|[ \-\'.()\x{2018}\x{2019}\x{0F0B}])+$/uD',
            'description' => 'Language name: letters with their combining marks, spaces, hyphens, apostrophes, dots, parentheses and the Tibetan syllable mark, with at least one letter',
            'examples' => ['English', 'Français', '日本語', 'हिन्दी', 'Kurdî (kurmancî)', 'O‘zbek', 'བོད་སྐད་']
        ],
        
        // === STRUCTURED DATA ===
        
        'node_id' => [
            'pattern' => '/^[0-9]+(\.[0-9]+)*$/D',
            'description' => 'Node identifier (dot-separated indices)',
            'examples' => ['0', '0.1', '0.1.2', '3.0.1']
        ],
        
        // === DATE/TIME ===
        
        'date_iso' => [
            'pattern' => '/^\d{4}-\d{2}-\d{2}$/D',
            'description' => 'ISO date format (YYYY-MM-DD)',
            'examples' => ['2024-12-17', '2025-01-01']
        ],
        
        // === SECURITY-SENSITIVE ===
        
        'url_alias' => [
            'pattern' => '/^\/[a-zA-Z0-9\/_-]*$/D',
            'description' => 'URL alias path (starts with /, alphanumeric)',
            'examples' => ['/app', '/v2/api', '/old-page']
        ],
        
        // === HTML/CSS SECURITY ===
        
        // `D` is load-bearing: without it `$` also matches before a final
        // newline, so `src\n` would pass while a browser reads it as `src`.
        'html_attribute_name' => [
            'pattern' => '/^[a-z0-9_:-]+$/iD',
            'description' => 'Valid HTML attribute name',
            'examples' => ['class', 'data-id', 'aria-label', 'xml:lang']
        ],
        
        'css_injection' => [
            'pattern' => '/[<>{}]|javascript:|expression\s*\(/i',
            'description' => 'Potentially dangerous CSS content (for blocking)',
            'examples' => ['javascript:alert(1)', 'expression(alert(1))', '<script>']
        ],
        
        // === MEDIA QUERY ===
        
        // Letters, digits and - _ ( ) : , . / < > = + *, which is everything a
        // media query is written with, ratios (16/9) and range syntax
        // (width >= 600px) included. CSS whitespace goes only between tokens, for
        // the reason given at keyframe_selector. `<` directly followed by `/` is
        // refused: no media query holds it, and it is how an HTML end tag begins.
        'media_query_chars' => [
            'pattern' => '/^(?![\s\S]*<\/)[\w\-():,.\/<>=+*]+([ \t\n\r\f]+[\w\-():,.\/<>=+*]+)*$/D',
            'description' => 'Media query: letters, digits and - _ ( ) : , . / < > = + *, with whitespace between words, and never < directly followed by /',
            'examples' => ['max-width: 768px', 'screen and (color)', 'print', 'screen and (width >= 768px)', '(min-aspect-ratio: 16/9)']
        ],
    ];
    
    /**
     * Test if a value matches a named pattern
     * 
     * Takes any value, as a request brings it. A number is read as its digits. What
     * is neither a text nor a number (a list, an object, true, null) matches no
     * pattern, so a caller refuses it with the answer it gives any wrong value.
     * 
     * ⚠ css_injection names what to refuse, not what to accept: false lets the value
     * through there, so its caller makes sure the value is a text first.
     * 
     * @param string $patternName The pattern identifier
     * @param mixed $value The value to test
     * @return bool True if it is a text or a number, and matches
     * @throws InvalidArgumentException If pattern doesn't exist
     */
    public static function match(string $patternName, $value): bool
    {
        if (!isset(self::$patterns[$patternName])) {
            throw new InvalidArgumentException("Unknown regex pattern: {$patternName}");
        }
        
        return (is_string($value) || is_int($value) || is_float($value))
            && preg_match(self::$patterns[$patternName]['pattern'], (string) $value) === 1;
    }
    
    /**
     * Get the human-readable description for error messages
     * 
     * @param string $patternName The pattern identifier
     * @return string The description
     * @throws InvalidArgumentException If pattern doesn't exist
     */
    public static function getDescription(string $patternName): string
    {
        if (!isset(self::$patterns[$patternName])) {
            throw new InvalidArgumentException("Unknown regex pattern: {$patternName}");
        }
        
        return self::$patterns[$patternName]['description'];
    }
    
    /**
     * Get examples of valid values
     * 
     * @param string $patternName The pattern identifier
     * @return array Valid examples
     * @throws InvalidArgumentException If pattern doesn't exist
     */
    public static function getExamples(string $patternName): array
    {
        if (!isset(self::$patterns[$patternName])) {
            throw new InvalidArgumentException("Unknown regex pattern: {$patternName}");
        }
        
        return self::$patterns[$patternName]['examples'];
    }
    
    /**
     * Validate and return formatted error data for API responses
     * 
     * @param string $patternName The pattern identifier
     * @param string $field The field name being validated
     * @param mixed  $value The value that failed validation. Deliberately NOT
     *        typed `string`: callers reach here precisely because the value was
     *        the wrong shape, and a `string` type would make the error path
     *        itself fatal when handed `?field[]=x`. Non-strings are rendered
     *        for display rather than echoed back raw.
     * @return array Error data array for API response
     */
    public static function validationError(string $patternName, string $field, $value): array
    {
        if (!is_string($value)) {
            $value = is_scalar($value) || $value === null
                ? var_export($value, true)
                : '(' . gettype($value) . ')';
        }
        return [
            'field' => $field,
            'value' => $value,
            'expected' => self::getDescription($patternName),
            'examples' => self::getExamples($patternName)
        ];
    }
}
