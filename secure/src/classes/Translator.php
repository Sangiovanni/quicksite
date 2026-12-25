<?php

// The single point that answers "what language is this request, for this
// project?" — see the file's header for why it is not a method here.
require_once __DIR__ . '/../functions/projectLanguage.php';

class Translator {
    /** What translate() answers for a key it cannot resolve starts with this; the key and a closing brace follow. */
    public const MISSING_PREFIX = '{translation missing: ';

    private static $translations = null;
    private static $lang = null;

    /**
     * Whether a text is translate()'s answer for a key it could not resolve — any key, or
     * one starting with $keyPrefix ('page.titles.' asks about a page title).
     */
    public static function isMissing(string $text, string $keyPrefix = ''): bool {
        return strpos($text, self::MISSING_PREFIX . $keyPrefix) === 0;
    }

    /**
     * Whether a value a translation file holds is a word: a text, or a number, which is drawn as it is written. A yes, a
     * no and a null are none: a key that holds one is a missing word. What writes a word asks it too
     * (qs_translation_keep_words()).
     */
    public static function isWord(mixed $value): bool {
        return is_string($value) || is_int($value) || is_float($value);
    }

    /**
     * Whether a translated attribute's value (an `alt`, a `title`, a `placeholder`…) is a translation
     * key: segments of letters, digits and underscores joined by dots, two at least (`menu.home`).
     * Any other value is text, shown as written. THE ONE TEST: the renderer and the compiler read a
     * translated attribute by it, the link preview a picture's description (qs_social_picture_alt(),
     * which a build carries, as it carries this class), the site-keys reader the keys a site uses.
     * Its twin in the panel is QSSiteWords.isAttributeKey() (core/site-words.js), for Media and the
     * snippet preview: a change to one is made to the other.
     */
    public static function isAttributeKey(string $value): bool {
        return preg_match('/^[a-z0-9_]+(\.[a-z0-9_]+)+$/iD', $value) === 1;
    }

    /**
     * The text a key holds in the loaded language, or null when it holds none (absent, empty, or not
     * a text) — answered QUIETLY. translate() logs every key it cannot resolve; a key a page may leave
     * out on purpose, its description (`page.descriptions.<route>`), is no missing translation, and a
     * page without one must not write a log line on every view. Same file, same path rule.
     */
    public static function lookup(string $key): ?string {
        if (self::$translations === null) {
            self::loadTranslations();
        }
        $current = self::$translations;
        foreach (explode('.', $key) as $segment) {
            if (!is_array($current) || !isset($current[$segment])) {
                return null;
            }
            $current = $current[$segment];
        }
        if (!self::isWord($current) || (string) $current === '') {
            return null;
        }
        return (string) $current;
    }

    /**
     * @param string|null $langFromRouter The language the router already
     *                                    resolved, if any. Null (or a code the
     *                                    project does not declare) falls
     *                                    through to the shared detector rather
     *                                    than being trusted.
     */
    public function __construct($langFromRouter = null) {
        $resolved = qs_resolve_project_language(is_string($langFromRouter) ? $langFromRouter : null);

        // The loaded table belongs to the language it was loaded for. Drop it
        // when the language changes, or the first language served in a request
        // wins every lookup after it. That ordering is real: on the per-project
        // view the artifact regeneration calls translate() statically before
        // the page template constructs its own Translator.
        if ($resolved !== self::$lang) {
            self::$translations = null;
        }
        self::$lang = $resolved;
    }

    public static function loadTranslations() {
        // Reached with self::$lang unset whenever translate() is called
        // statically and no Translator was constructed in this request —
        // ApiEndpointManager and CallTransformer both do that. Resolving from
        // the shared detector is what makes those paths work; they used to
        // call a method that did not exist and took the whole request down.
        if (self::$lang === null || self::$lang === '') {
            self::$lang = qs_resolve_project_language();
        }
        $lang = self::$lang;

        $fileTranslate = PROJECT_PATH . "/translate/{$lang}.json";
        if(!MULTILINGUAL_SUPPORT){
            $fileTranslate = PROJECT_PATH . "/translate/default.json";
        }
        if (!file_exists($fileTranslate)) {
             $fileTranslate = PROJECT_PATH . "/translate/default.json";
        }

        $json = @file_get_contents($fileTranslate);
        if ($json === false) {
             error_log('Failed to read translation file: ' . $fileTranslate);
             self::$translations = [];
             return;
        }

        $translations = json_decode($json, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            error_log('Failed to decode translation file: ' . $fileTranslate . ' Error: ' . json_last_error_msg());
            $translations = [];
        }

        self::$translations = $translations;
    }

    /**
     * Retrieves a translation string using dot notation (e.g., 'footer.language').
     * Supports i18next-style interpolation with {{variable}} syntax.
     * 
     * @param string $key The key to lookup.
     * @param array $params Optional parameters for interpolation (e.g., ['name' => 'John'])
     * @return string The translated string or the key/default if not found.
     */
    public static function translate(string $key, array $params = []): string {
        if (self::$translations === null) {
            self::loadTranslations();
        }

        // Split the key by dot to navigate the nested array
        $keys = explode('.', $key);
        $current = self::$translations;

        foreach ($keys as $segment) {
            if (!is_array($current) || !isset($current[$segment])) {
                // Log missing translation for debugging
                error_log("Missing translation key: {$key} for language: " . self::$lang);
                
                // Return key itself wrapped in marker if no default provided
                return self::MISSING_PREFIX . $key . '}';
            }
            $current = $current[$segment];
        }

        // Defensive: path resolved to no word (an array of nested keys, a yes
        // or a no). Most i18n systems disallow a key being
        // both a leaf and a branch; setTranslationKeys rejects writes
        // that would create the collision, but we can't assume the file
        // is well-formed — older data + manual edits + foreign imports
        // can all leave the collision in place. Return missing-marker
        // so the renderer stays safe (no `(string) $array` → "Array"
        // crashes, no leaked subtree of keys in the page output).
        if (!self::isWord($current)) {
            error_log(
                "Translator: key '{$key}' holds " . get_debug_type($current) . ", which is no word "
                . "(an array is likely a string-vs-nested collision in the translation file). "
                . "Lang: " . self::$lang
            );
            return self::MISSING_PREFIX . $key . '}';
        }

        $result = (string) $current;

        // Empty string is considered "untranslated" - treat like missing
        if ($result === '') {
            error_log("Empty translation for key: {$key} for language: " . self::$lang);
            return self::MISSING_PREFIX . $key . '}';
        }
        
        // Handle i18next-style interpolation: {{variable}}
        if (!empty($params)) {
            $result = preg_replace_callback('/\{\{(\w+)\}\}/', function($matches) use ($params) {
                $paramKey = $matches[1];
                return $params[$paramKey] ?? $matches[0]; // Keep original if param not found
            }, $result);
        }

        return $result;
    }
}