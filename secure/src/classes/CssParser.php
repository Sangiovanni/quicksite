<?php
/**
 * CSS Parser Utility Class
 *
 * Parses and manipulates CSS content using a structured block-tree approach.
 * Instead of fragile regex patterns for brace matching, the parser tokenizes
 * the CSS content into top-level block descriptors (rules and at-rules) that
 * correctly handle nested braces, comments, and string literals.
 *
 * Supported operations:
 *  - Read / write CSS custom properties inside :root or [data-theme="dark"] scopes
 *  - Read / write / delete style rules (global scope and inside @media)
 *  - List all selectors in the stylesheet
 *  - Read / write / delete @keyframes animations
 *  - Extract all CSS rules relevant to a set of classes / IDs / tags
 */
class CssParser {

    public const ROOT_SCOPE = ':root';
    public const DARK_SCOPE = '[data-theme="dark"]';

    private string $content;

    /**
     * When the input is larger than the parser can process within the
     * install's memory_limit, every parse method degrades to empty/no-op instead
     * of allocating ~140-210x the input and fatally exhausting memory. This guards
     * the paths that land a stylesheet on disk WITHOUT going through the write cap
     * (importProject writes public/style/style.css directly), so a read command
     * like getRootVariables cannot be made to OOM by a planted oversized sheet.
     * The ceiling mirrors CSS_MAX_BYTES (utilsStyleManagement.php); the fallback
     * covers callers that don't load that helper.
     */
    private bool $tooLarge;

    public function __construct(string $content) {
        $this->content  = $content;
        $ceiling        = defined('CSS_MAX_BYTES') ? CSS_MAX_BYTES : 512 * 1024;
        $this->tooLarge = strlen($content) > $ceiling;
    }

    /**
     * Get the current CSS content (after any modifications).
     */
    public function getContent(): string {
        return $this->content;
    }

    // =========================================================================
    // Parse Tree Infrastructure (private)
    // =========================================================================

    /**
     * Skip over a CSS string literal starting at $pos (which must be a quote char).
     * Returns the position AFTER the closing quote.
     */
    private function skipString(int $pos): int {
        $quote = $this->content[$pos];
        $len   = strlen($this->content);
        $pos++;
        while ($pos < $len) {
            $ch = $this->content[$pos];
            if ($ch === '\\')   { $pos += 2; continue; }
            if ($ch === $quote) { $pos++;    break;     }
            $pos++;
        }
        return $pos;
    }

    /**
     * Find the next `{` starting at $from, skipping comments and string literals.
     * Returns false when no opening brace exists beyond $from.
     */
    private function findNextOpenBrace(int $from): int|false {
        $len = strlen($this->content);
        $pos = $from;
        while ($pos < $len) {
            $ch = $this->content[$pos];
            if ($ch === '/' && ($pos + 1) < $len && $this->content[$pos + 1] === '*') {
                $end = strpos($this->content, '*/', $pos + 2);
                $pos = ($end !== false) ? $end + 2 : $len;
                continue;
            }
            if ($ch === '"' || $ch === "'") { $pos = $this->skipString($pos); continue; }
            if ($ch === '{') return $pos;
            $pos++;
        }
        return false;
    }

    /**
     * Find the next `{` OR `;` starting at $from, skipping comments and
     * string literals. Used to distinguish a regular rule / block-at-rule
     * (which uses `{...}`) from a body-less at-rule like `@import url(...);`
     * or `@charset "utf-8";` which ends at `;`. Without this distinction,
     * the parser would treat `@import ... ; :root {...}` as a single
     * at-rule whose body is the `:root` block — and `findTopLevelBlock(':root')`
     * would then return null.
     */
    private function findNextBraceOrSemicolon(int $from): int|false {
        $len = strlen($this->content);
        $pos = $from;
        while ($pos < $len) {
            $ch = $this->content[$pos];
            if ($ch === '/' && ($pos + 1) < $len && $this->content[$pos + 1] === '*') {
                $end = strpos($this->content, '*/', $pos + 2);
                $pos = ($end !== false) ? $end + 2 : $len;
                continue;
            }
            if ($ch === '"' || $ch === "'") { $pos = $this->skipString($pos); continue; }
            if ($ch === '{' || $ch === ';') return $pos;
            $pos++;
        }
        return false;
    }

    /**
     * Given the position of `{`, find the position ONE PAST the matching `}`.
     * Properly handles nested braces, comments, and strings.
     */
    private function findMatchingClose(int $openPos): int {
        $len   = strlen($this->content);
        $depth = 1;
        $pos   = $openPos + 1;
        while ($pos < $len && $depth > 0) {
            $ch = $this->content[$pos];
            if ($ch === '/' && ($pos + 1) < $len && $this->content[$pos + 1] === '*') {
                $end = strpos($this->content, '*/', $pos + 2);
                $pos = ($end !== false) ? $end + 2 : $len;
                continue;
            }
            if ($ch === '"' || $ch === "'") { $pos = $this->skipString($pos); continue; }
            if ($ch === '{') $depth++;
            if ($ch === '}') $depth--;
            $pos++;
        }
        return $pos; // position AFTER the closing }
    }

    /**
     * Normalize a CSS selector or at-rule prelude for comparison:
     * collapses all whitespace and normalises single quotes to double quotes.
     */
    private function normalizeSelector(string $selector): string {
        $s = preg_replace('/\s+/', ' ', trim($selector));
        return str_replace("'", '"', $s);
    }

    /**
     * Parse the CSS content into an array of top-level block descriptors.
     *
     * Each entry contains:
     *   'type'       => 'rule' | 'atrule'
     *   'selector'   => string  (rules only)
     *   'keyword'    => string  (at-rules only, e.g. 'media', 'keyframes')
     *   'prelude'    => string  (at-rules only, e.g. '(max-width: 768px)')
     *   'start'      => int     byte offset of the first char of the prelude
     *   'end'        => int     byte offset ONE PAST the closing '}'
     *   'innerStart' => int     byte offset of the first char after '{'
     *   'innerEnd'   => int     byte offset of the closing '}'
     */
    private function parseTopLevelBlocks(): array {
        if ($this->tooLarge) return [];   // an oversized sheet: refuse before allocating the block tree
        $blocks = [];
        $len    = strlen($this->content);
        $pos    = 0;

        while ($pos < $len) {
            // Skip leading whitespace
            while ($pos < $len && ctype_space($this->content[$pos])) {
                $pos++;
            }
            if ($pos >= $len) break;

            // Skip comments
            if ($pos + 1 < $len && $this->content[$pos] === '/' && $this->content[$pos + 1] === '*') {
                $end = strpos($this->content, '*/', $pos + 2);
                $pos = ($end !== false) ? $end + 2 : $len;
                continue;
            }

            $blockStart = $pos;

            // Look for whichever comes first: `;` (body-less at-rule
            // terminator) or `{` (block opener). This handles
            // `@import url(...);` and `@charset "utf-8";` without
            // mistakenly merging them with the following rule.
            $terminator = $this->findNextBraceOrSemicolon($pos);
            if ($terminator === false) break;

            // Body-less at-rule: terminates at ';' with no '{...}' body.
            if ($this->content[$terminator] === ';') {
                $preludeRaw = trim(substr($this->content, $pos, $terminator - $pos));
                if ($preludeRaw !== '' && str_starts_with($preludeRaw, '@')) {
                    preg_match('/^@([\w-]+)\s*(.*)/s', $preludeRaw, $m);
                    $blocks[] = [
                        'type'       => 'atrule',
                        'keyword'    => $m[1] ?? '',
                        'prelude'    => trim($m[2] ?? ''),
                        'start'      => $blockStart,
                        'end'        => $terminator + 1,
                        'innerStart' => $terminator,   // no body
                        'innerEnd'   => $terminator,
                        'noBody'     => true,
                    ];
                }
                // Whether it was a real at-rule or just a stray ';', advance past it.
                $pos = $terminator + 1;
                continue;
            }

            // Otherwise it's a `{` — a regular rule or block at-rule.
            $bracePos = $terminator;
            $prelude  = trim(substr($this->content, $pos, $bracePos - $pos));
            if ($prelude === '') {
                // No prelude — malformed or an empty rule; skip past this brace
                $pos = $bracePos + 1;
                continue;
            }

            // Find matching closing brace
            $closePos = $this->findMatchingClose($bracePos); // ONE PAST '}'

            if (str_starts_with($prelude, '@')) {
                preg_match('/^@([\w-]+)\s*(.*)/s', $prelude, $m);
                $blocks[] = [
                    'type'       => 'atrule',
                    'keyword'    => $m[1] ?? '',
                    'prelude'    => trim($m[2] ?? ''),
                    'start'      => $blockStart,
                    'end'        => $closePos,
                    'innerStart' => $bracePos + 1,
                    'innerEnd'   => $closePos - 1,
                ];
            } else {
                $blocks[] = [
                    'type'       => 'rule',
                    'selector'   => $prelude,
                    'start'      => $blockStart,
                    'end'        => $closePos,
                    'innerStart' => $bracePos + 1,
                    'innerEnd'   => $closePos - 1,
                ];
            }

            $pos = $closePos;
        }

        return $blocks;
    }

    /**
     * Find a top-level rule block by selector (normalised comparison).
     * Returns the block descriptor array or null.
     */
    private function findTopLevelBlock(string $selector): ?array {
        $normalized = $this->normalizeSelector($selector);
        foreach ($this->parseTopLevelBlocks() as $block) {
            if ($block['type'] === 'rule'
                && $this->normalizeSelector($block['selector']) === $normalized) {
                return $block;
            }
        }
        return null;
    }

    /**
     * Find a top-level @-rule block by keyword and optional prelude.
     * If $prelude is non-empty it must match (normalised); otherwise any prelude matches.
     */
    private function findTopLevelAtrule(string $keyword, string $prelude = ''): ?array {
        $normPrelude = ($prelude !== '') ? $this->normalizeSelector($prelude) : null;
        foreach ($this->parseTopLevelBlocks() as $block) {
            if ($block['type'] !== 'atrule' || $block['keyword'] !== $keyword) continue;
            if ($normPrelude !== null
                && $this->normalizeSelector($block['prelude']) !== $normPrelude) continue;
            return $block;
        }
        return null;
    }

    // =========================================================================
    // Variable Scope Operations
    // =========================================================================

    /**
     * Extract all :root variables.
     *
     * @return array Associative array of variable name => value
     */
    public function getRootVariables(): array {
        return $this->getVariablesInScope(self::ROOT_SCOPE);
    }
    /**
     * Copy the current palette only into a stylesheet with no variables in either theme.
     */
    public function preservePaletteFrom(CssParser $current): bool {
        $scopes = [self::ROOT_SCOPE, self::DARK_SCOPE];
        foreach ($scopes as $scope) {
            if ($this->getVariablesInScope($scope) !== []) {
                return false;
            }
        }

        $light = $current->getRootVariables();
        $dark = $current->getVariablesInScope(self::DARK_SCOPE);
        if ($light !== [] && $dark !== []) {
            // A later light rule would undo dark mode. Leave the author's rules in place
            // and insert a light block before the dark declarations and the first media query.
            $root = $this->findTopLevelBlock(self::ROOT_SCOPE);
            $theme = $this->findTopLevelBlock(self::DARK_SCOPE);
            $at = $this->newBlockPoint();
            $darkAt = $theme['start'] ?? $at;
            if ($root !== null && $darkAt !== null && $root['start'] > $darkAt) {
                $block = new self('');
                $block->setVariablesInScope($light, self::ROOT_SCOPE);
                $before = $this->withCommentsAbove($darkAt);
                $this->content = $this->spliceBlock($block->getContent(), $at === null ? $before : min($at, $before));
                $light = [];
            }
        }
        if ($light !== []) $this->setVariablesInScope($light, self::ROOT_SCOPE);
        if ($dark !== []) $this->setVariablesInScope($dark, self::DARK_SCOPE);
        return $light !== [] || $dark !== [];
    }

    /**
     * Get CSS custom properties defined in a specific selector scope.
     *
     * @param string $selector CSS selector to search (e.g. ':root', '[data-theme="dark"]')
     * @return array Associative array of variable name => value
     */
    public function getVariablesInScope(string $selector): array {
        $block = $this->findTopLevelBlock($selector);
        if ($block === null) return [];

        $inner = substr($this->content, $block['innerStart'], $block['innerEnd'] - $block['innerStart']);
        $variables = [];
        foreach ($this->parseStyleDeclarations($inner) as $entry) {
            if (str_starts_with($entry['name'], '--')) {
                $variables[$entry['name']] = $entry['value'];
            }
        }
        return $variables;
    }

    /**
     * Set/update CSS custom properties in a specific selector scope.
     * Creates the scope block if it does not exist, where a new rule goes (addBlock()): before the first
     * top-level @media, and a new :root before an existing [data-theme="dark"] block.
     *
     * @param array  $variables Associative array of variable name => value
     * @param string $selector  CSS selector that owns the variables block
     * @return array Summary of changes: added, updated, total_changes
     */
    public function setVariablesInScope(array $variables, string $selector): array {
        $added   = [];
        $updated = [];

        $block = $this->findTopLevelBlock($selector);

        if ($block !== null) {
            $inner    = substr($this->content, $block['innerStart'], $block['innerEnd'] - $block['innerStart']);
            $newInner = $inner;

            foreach ($variables as $varName => $varValue) {
                if (!str_starts_with((string)$varName, '--')) {
                    $varName = '--' . $varName;
                }
                // Same optional-semicolon rule as the reader: a block's last
                // declaration may end at the block instead of at a ';'. Without
                // this the update found nothing, fell to the append branch, and
                // left TWO declarations of the same variable behind. The
                // trailing run of whitespace is captured and put back so the
                // line break before the closing brace survives the rewrite.
                $varPattern = '/(' . preg_quote($varName, '/') . '\s*:\s*)([^;]+?)(\s*)(;|$)/s';
                if (preg_match($varPattern, $newInner)) {
                    $safeValue  = str_replace(['\\', '$'], ['\\\\', '\\$'], $varValue);
                    $newInner   = preg_replace($varPattern, '${1}' . $safeValue . '${3}${4}', $newInner);
                    $updated[$varName] = $varValue;
                } else {
                    // Terminate the declaration we are appending after. If the
                    // block's last one had no semicolon, gluing a new line onto
                    // it produced a single declaration whose VALUE contained the
                    // new one — which the reader then returned as one mangled
                    // variable.
                    $newInner = rtrim($newInner);
                    if ($newInner !== '' && substr($newInner, -1) !== ';') {
                        $newInner .= ';';
                    }
                    $newInner        .= "\n    " . $varName . ': ' . $varValue . ";\n";
                    $added[$varName]  = $varValue;
                }
            }

            // Splice new inner content back into the full CSS using byte positions
            $this->content = substr($this->content, 0, $block['innerStart'])
                           . $newInner
                           . substr($this->content, $block['innerEnd']);
        } else {
            // Block doesn't exist — a new one, where a new rule goes (addBlock()). A new :root also goes before a
            // [data-theme="dark"] block the sheet already holds: the two selectors weigh the same, so the later one
            // wins, and a :root written after it would undo dark mode.
            $newBlock = $selector . " {\n";
            foreach ($variables as $varName => $varValue) {
                if (!str_starts_with((string)$varName, '--')) {
                    $varName = '--' . $varName;
                }
                $newBlock        .= "    " . $varName . ': ' . $varValue . ";\n";
                $added[$varName] = $varValue;
            }
            $newBlock .= "}";
            $at = $this->newBlockPoint();
            if ($this->normalizeSelector($selector) === $this->normalizeSelector(self::ROOT_SCOPE)) {
                $dark = $this->findTopLevelBlock(self::DARK_SCOPE);
                if ($dark !== null) {
                    $darkAt = $this->withCommentsAbove($dark['start']);
                    $at = $at === null ? $darkAt : min($at, $darkAt);
                }
            }
            $this->content = $this->spliceBlock($newBlock, $at);
        }

        return [
            'added'         => $added,
            'updated'       => $updated,
            'total_changes' => count($added) + count($updated),
        ];
    }

    /**
     * Get all selectors in the stylesheet.
     *
     * @return array List of ['selector' => string, 'mediaQuery' => string|null]
     */
    public function listSelectors(): array {
        $selectors = [];
        foreach ($this->parseTopLevelBlocks() as $block) {
            if ($block['type'] === 'atrule' && $block['keyword'] === 'media') {
                $mediaQuery   = $block['prelude'];
                $innerContent = substr($this->content, $block['innerStart'], $block['innerEnd'] - $block['innerStart']);
                $innerParser  = new self($innerContent);
                foreach ($innerParser->parseTopLevelBlocks() as $inner) {
                    if ($inner['type'] === 'rule') {
                        $sel = trim($inner['selector']);
                        if ($sel !== '' && !str_starts_with($sel, '/*')) {
                            $selectors[] = ['selector' => $sel, 'mediaQuery' => $mediaQuery];
                        }
                    }
                }
            } elseif ($block['type'] === 'rule') {
                $sel = trim($block['selector']);
                if ($sel !== ''
                    && !str_starts_with($sel, '/*')
                    && $sel !== ':root') {
                    $selectors[] = ['selector' => $sel, 'mediaQuery' => null];
                }
            }
        }
        return $selectors;
    }

    /**
     * At-rules that hold rules, read with their block: a rule inside one is a rule of the stylesheet.
     */
    private const GROUPING_AT_RULES = ['media', 'supports', 'layer', 'container', 'scope', 'document', '-moz-document'];

    /**
     * Every address the stylesheet names, in the order it names them, each with what holds it: a declaration's
     * `url()` (and the files an `image-set()` names as strings), and an `@import` (its `url()` or its string).
     * A rule inside a grouping at-rule (GROUPING_AT_RULES) is read with its block. `media` is the `@media` query
     * the address sits in (queries joined by " and " when one is inside another), null outside any. `atRule` says
     * what holds an address that no selector holds: `@import`, `@font-face` or another at-rule of declarations by
     * its name, and for a step of an animation `@keyframes <name>` (its `selector` the step).
     *
     * The addresses are as written, a `data:` one included: what an address leads to is its reader's question.
     *
     * @return array<int, array{address: string, selector: ?string, property: ?string, media: ?string, atRule: ?string}>
     */
    public function listAddresses(): array {
        return $this->addressesIn(null);
    }

    /** listAddresses() for this parser's text, inside $media (null: outside any `@media`). */
    private function addressesIn(?string $media): array {
        $found = [];
        foreach ($this->parseTopLevelBlocks() as $block) {
            $inner = substr($this->content, $block['innerStart'], $block['innerEnd'] - $block['innerStart']);
            if ($block['type'] === 'rule') {
                foreach (self::declarationAddresses($inner) as $address) {
                    $found[] = ['address' => $address['address'], 'selector' => trim($block['selector']),
                                'property' => $address['property'], 'media' => $media, 'atRule' => null];
                }
                continue;
            }
            $keyword = strtolower($block['keyword']);
            if (!empty($block['noBody'])) {
                $address = $keyword === 'import' ? self::importAddress($block['prelude']) : null;
                if ($address !== null) {
                    $found[] = ['address' => $address, 'selector' => null, 'property' => null, 'media' => $media, 'atRule' => '@import'];
                }
                continue;
            }
            if (in_array($keyword, self::GROUPING_AT_RULES, true)) {
                $innerMedia = $keyword === 'media'
                    ? ($media === null ? $block['prelude'] : $media . ' and ' . $block['prelude'])
                    : $media;
                foreach ((new self($inner))->addressesIn($innerMedia) as $entry) {
                    $found[] = $entry;
                }
            } elseif (preg_match('/^(?:-[a-z]+-)?keyframes$/', $keyword) === 1) {
                foreach ((new self($inner))->addressesIn($media) as $entry) {
                    $entry['atRule'] = '@keyframes ' . $block['prelude'];
                    $found[] = $entry;
                }
            } else {
                foreach (self::declarationAddresses($inner) as $address) {
                    $found[] = ['address' => $address['address'], 'selector' => null, 'property' => $address['property'],
                                'media' => $media, 'atRule' => '@' . $keyword];
                }
            }
        }
        return $found;
    }

    /**
     * The addresses a declaration list names, in order, each with its property (in lower case; a custom property's
     * name as written, as its letter case counts): a `url()`, quoted or not, and each string of an `image-set()`. A string anywhere else (a `content`, a font's `format()`) is
     * no address. An inline `style` is read by this too.
     *
     * @return array<int, array{property: string, address: string}>
     */
    public static function declarationAddresses(string $declarations): array {
        $found = [];
        foreach (self::readDeclarations($declarations)[1] as $declaration) {
            $colon = self::declarationColon($declaration);
            if ($colon === false) {
                continue;
            }
            $property = trim(substr($declaration, 0, $colon));
            if (strncmp($property, '--', 2) !== 0) {
                $property = strtolower($property);
            }
            foreach (self::valueAddresses(substr($declaration, $colon + 1)) as $address) {
                $found[] = ['property' => $property, 'address' => $address];
            }
        }
        return $found;
    }

    /** One value's addresses: each `url()`, and each string written right inside an `image-set()`. */
    private static function valueAddresses(string $value): array {
        $pattern = '~(?<![\w-])url\(\s*(?:"((?:[^"\\\\]|\\\\.)*)"|\'((?:[^\'\\\\]|\\\\.)*)\'|([^)"\']*))\s*\)'
                 . '|"((?:[^"\\\\]|\\\\.)*)"|\'((?:[^\'\\\\]|\\\\.)*)\''
                 . '|((?<![\w-])(?:-webkit-)?image-set\()|(\()|(\))~is';
        if (!preg_match_all($pattern, $value, $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL)) {
            return [];
        }
        $found = [];
        $open = [];   // the brackets open at this point: true for an image-set()
        foreach ($matches as $m) {
            if ($m[1] !== null || $m[2] !== null || $m[3] !== null) {
                $found[] = self::unescaped(trim((string) ($m[1] ?? $m[2] ?? $m[3])));
            } elseif ($m[4] !== null || $m[5] !== null) {
                if ($open !== [] && end($open) === true) {
                    $found[] = self::unescaped((string) ($m[4] ?? $m[5]));
                }
            } elseif ($m[6] !== null) {
                $open[] = true;
            } elseif ($m[7] !== null) {
                $open[] = false;
            } elseif ($open !== []) {
                array_pop($open);
            }
        }
        return array_values(array_filter($found, static fn(string $address): bool => $address !== ''));
    }

    /** An `@import`'s address: its `url()`, or the string it starts with; null when it names none. */
    private static function importAddress(string $prelude): ?string {
        $pattern = '~^\s*(?:url\(\s*(?:"((?:[^"\\\\]|\\\\.)*)"|\'((?:[^\'\\\\]|\\\\.)*)\'|([^)"\']*))\s*\)'
                 . '|"((?:[^"\\\\]|\\\\.)*)"|\'((?:[^\'\\\\]|\\\\.)*)\')~is';
        if (preg_match($pattern, $prelude, $m, PREG_UNMATCHED_AS_NULL) !== 1) {
            return null;
        }
        $address = self::unescaped(trim((string) ($m[1] ?? $m[2] ?? $m[3] ?? $m[4] ?? $m[5])));
        return $address === '' ? null : $address;
    }

    /** A CSS text with each escaped character as itself (`\"` is `"`); a code-point escape stays as written. */
    private static function unescaped(string $text): string {
        return (string) preg_replace('/\\\\([^0-9a-fA-F\r\n])/', '$1', $text);
    }
    
    /**
     * Get styles for a specific selector.
     *
     * @param string      $selector   CSS selector
     * @param string|null $mediaQuery Optional media query context
     * @return array|null ['selector', 'styles', 'mediaQuery'] or null if not found
     */
    public function getStyleRule(string $selector, ?string $mediaQuery = null): ?array {
        if ($mediaQuery !== null) {
            $mediaBlock = $this->findTopLevelAtrule('media', $mediaQuery);
            if ($mediaBlock === null) return null;

            $innerContent = substr($this->content, $mediaBlock['innerStart'], $mediaBlock['innerEnd'] - $mediaBlock['innerStart']);
            $innerParser  = new self($innerContent);
            $rule         = $innerParser->findTopLevelBlock($selector);
            if ($rule === null) return null;

            $inner = substr($innerContent, $rule['innerStart'], $rule['innerEnd'] - $rule['innerStart']);
            return ['selector' => $selector, 'styles' => trim($inner), 'mediaQuery' => $mediaQuery];
        }

        // Global scope
        $block = $this->findTopLevelBlock($selector);
        if ($block === null) return null;

        $inner = substr($this->content, $block['innerStart'], $block['innerEnd'] - $block['innerStart']);
        return ['selector' => $selector, 'styles' => trim($inner), 'mediaQuery' => null];
    }
    
    // =========================================================================
    // Declarations — read the way the CSS tokenizer reads them
    // =========================================================================

    /** The rule every declaration list a command writes into a stylesheet must meet. */
    public const DECLARATION_RULE = 'each declaration is property: value, and every quote, comment and bracket it opens is closed';

    /**
     * A property name, a colon, a value. A custom property (--name) may have an empty
     * value, as CSS allows; any other property may not.
     */
    private const DECLARATION = '/^(?:--(?:[A-Za-z0-9_-]|[\x80-\xFF]|\\\\.)*\s*:.*|-?(?:[A-Za-z_]|[\x80-\xFF]|\\\\.)(?:[A-Za-z0-9_-]|[\x80-\xFF]|\\\\.)*\s*:\s*\S.*)$/sD';

    /**
     * Split a declaration list at each `;` that ends a declaration: one outside a
     * string, a comment and brackets, so `content: "a;b"` and a data URI in url()
     * stay whole. A string ends at its closing quote or, as in CSS, at a line break;
     * a comment ends at its closing mark.
     *
     * @return array{0: string[], 1: string[], 2: ?string} the declarations as written;
     *   the same with each comment turned into a space; and what the text leaves open
     *   at its end ('quote', 'comment' or 'bracket'), or null when it closes everything
     */
    private static function readDeclarations(string $text): array {
        $len      = strlen($text);
        $raw      = [];
        $bare     = [];
        $open     = null;
        $brackets = [];
        $start    = 0;
        $buffer   = '';
        $i        = 0;
        while ($i < $len) {
            $ch = $text[$i];
            if ($ch === '/' && ($i + 1) < $len && $text[$i + 1] === '*') {
                $end = strpos($text, '*/', $i + 2);
                if ($end === false) {
                    $open = $open ?? 'comment';
                    break;
                }
                $buffer .= ' ';
                $i = $end + 2;
                continue;
            }
            if ($ch === '"' || $ch === "'") {
                $j = $i + 1;
                $closed = false;
                while ($j < $len) {
                    $c = $text[$j];
                    if ($c === '\\') { $j += 2; continue; }
                    if ($c === $ch) { $closed = true; $j++; break; }
                    if ($c === "\n" || $c === "\r" || $c === "\f") break;
                    $j++;
                }
                if (!$closed) {
                    $open = $open ?? 'quote';
                }
                $j = min($j, $len);
                $buffer .= substr($text, $i, $j - $i);
                $i = $j;
                continue;
            }
            if ($ch === '\\') {
                $buffer .= substr($text, $i, 2);
                $i += 2;
                continue;
            }
            if ($ch === '(' || $ch === '[') {
                $brackets[] = $ch === '(' ? ')' : ']';
            } elseif (($ch === ')' || $ch === ']') && $brackets && end($brackets) === $ch) {
                array_pop($brackets);
            } elseif ($ch === ';' && !$brackets) {
                $raw[]  = substr($text, $start, $i - $start);
                $bare[] = $buffer;
                $start  = $i + 1;
                $buffer = '';
                $i++;
                continue;
            }
            $buffer .= $ch;
            $i++;
        }
        $raw[]  = (string) substr($text, $start);
        $bare[] = $buffer;
        if ($brackets) {
            $open = $open ?? 'bracket';
        }
        return [$raw, $bare, $open];
    }

    /**
     * Why a declaration list cannot go into a stylesheet as it is, or null when it can
     * (DECLARATION_RULE). A quote, a comment or a bracket left open reads on into the
     * rules after it, in the browser and in this parser alike.
     *
     * @return string|null 'unclosed_quote', 'unclosed_comment', 'unclosed_bracket'
     *                     or 'not_a_declaration'
     */
    public static function declarationProblem(string $declarations): ?string {
        [, $bare, $open] = self::readDeclarations($declarations);
        if ($open !== null) {
            return 'unclosed_' . $open;
        }
        foreach ($bare as $declaration) {
            $declaration = trim($declaration);
            if ($declaration !== '' && !preg_match(self::DECLARATION, $declaration)) {
                return 'not_a_declaration';
            }
        }
        return null;
    }

    /**
     * The declarations of a list, in order, as the merge reads them. Each entry is
     * ['key' => string|null, 'lead' => string, 'name' => string, 'value' => string]:
     * the key compares the name (see declarationKey()); the lead is whatever is written
     * before the name, a comment and the space after it, kept as written; a comment that
     * stands alone, with no declaration after it, is an entry with a null key and its
     * text in lead. Anything else that is not a declaration is not kept.
     *
     * @param string $styles CSS declarations string
     * @return array<int, array{key: ?string, lead: string, name: string, value: string}>
     */
    private function parseStyleDeclarations(string $styles): array {
        $result = [];
        foreach (self::readDeclarations($styles)[0] as $declaration) {
            $declaration = trim($declaration);
            if ($declaration === '') continue;

            $colonPos = self::declarationColon($declaration);
            if ($colonPos === false) {
                if (trim((string) preg_replace('#/\*.*?\*/#s', '', $declaration)) === '') {
                    $result[] = ['key' => null, 'lead' => $declaration, 'name' => '', 'value' => ''];
                }
                continue;
            }

            $before = rtrim(substr($declaration, 0, $colonPos));
            $value  = trim(substr($declaration, $colonPos + 1));
            $lead   = '';
            while (preg_match('#^(\s*/\*.*?\*/\s*)#s', substr($before, strlen($lead)), $m)) {
                $lead .= $m[1];
            }
            $name = substr($before, strlen($lead));
            $key  = self::declarationKey($name);

            if ($key !== '' && $value !== '') {
                $result[] = ['key' => $key, 'lead' => $lead, 'name' => $name, 'value' => $value];
            } elseif ($lead !== '') {
                $result[] = ['key' => null, 'lead' => rtrim($lead), 'name' => '', 'value' => ''];
            }
        }

        return $result;
    }

    /**
     * Where a declaration's name ends: its first `:` outside a comment, a string and an
     * escape, or false when it has none.
     */
    private static function declarationColon(string $declaration): int|false {
        $len = strlen($declaration);
        for ($i = 0; $i < $len; $i++) {
            $ch = $declaration[$i];
            if ($ch === '/' && ($i + 1) < $len && $declaration[$i + 1] === '*') {
                $end = strpos($declaration, '*/', $i + 2);
                if ($end === false) return false;
                $i = $end + 1;
            } elseif ($ch === '"' || $ch === "'") {
                for ($i++; $i < $len && $declaration[$i] !== $ch; $i++) {
                    if ($declaration[$i] === '\\') $i++;
                }
            } elseif ($ch === '\\') {
                $i++;
            } elseif ($ch === ':') {
                return $i;
            }
        }
        return false;
    }

    /**
     * What two property names are compared by: the name without its comments, in ASCII
     * lowercase, because CSS property names ignore case. A custom property (--name) keeps
     * its case, because CSS compares those as written. The lowering never reads the
     * locale, so every PHP version compares the same.
     */
    private static function declarationKey(string $name): string {
        $name = trim((string) preg_replace('#/\*.*?\*/#s', '', $name));
        return str_starts_with($name, '--') ? $name : strtr($name, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz');
    }

    /**
     * Merge new styles into existing ones. A property sent replaces every declaration of
     * that property, in the place of the first, written as sent; every other declaration
     * stays as it is, a fallback written twice included. Properties are compared as
     * declarationKey() says. No comment is dropped: the one before a replaced or removed
     * declaration stays where it was.
     *
     * @param string $existingStyles Current CSS declarations
     * @param string $newStyles New CSS declarations to merge
     * @param array $removeProperties Properties to remove from the result
     * @param string $indent What each declaration line starts with: one level in from the selector
     * @return string Merged and formatted CSS declarations; empty when no declaration is left
     */
    private function mergeStyles(string $existingStyles, string $newStyles, array $removeProperties = [], string $indent = '    '): string {
        $existing = $this->parseStyleDeclarations($existingStyles);
        $new = $this->parseStyleDeclarations($newStyles);

        $sent = [];
        foreach ($new as $entry) {
            if ($entry['key'] !== null) $sent[$entry['key']][] = $entry;
        }
        $remove = [];
        foreach ($removeProperties as $prop) {
            $remove[self::declarationKey((string) $prop)] = true;
        }

        // A comment that stays where its declaration went.
        $commentOf = static fn(array $entry): array => ['key' => null, 'lead' => rtrim($entry['lead']), 'name' => '', 'value' => ''];

        $merged = [];
        $placed = [];
        foreach ($existing as $entry) {
            $key = $entry['key'];
            if ($key === null || !isset($sent[$key])) {
                $merged[] = $entry;
                continue;
            }
            if (!isset($placed[$key])) {
                foreach ($sent[$key] as $i => $replacement) {
                    // The comment written before the declaration stays; one sent with it is
                    // added, unless it is that same comment sent back.
                    if ($i === 0 && trim($replacement['lead']) !== trim($entry['lead'])) {
                        $replacement['lead'] = $entry['lead'] . $replacement['lead'];
                    } elseif ($i === 0) {
                        $replacement['lead'] = $entry['lead'];
                    }
                    $merged[] = $replacement;
                }
                $placed[$key] = true;
            } elseif ($entry['lead'] !== '') {
                $merged[] = $commentOf($entry);
            }
        }
        foreach ($new as $entry) {
            if ($entry['key'] === null || !isset($placed[$entry['key']])) {
                $merged[] = $entry;
            }
        }

        $lines = [];
        $declarations = 0;
        foreach ($merged as $entry) {
            if ($entry['key'] !== null && isset($remove[$entry['key']])) {
                if ($entry['lead'] !== '') $lines[] = $indent . $commentOf($entry)['lead'];
                continue;
            }
            if ($entry['key'] === null) {
                $lines[] = $indent . $entry['lead'];
                continue;
            }
            $lines[] = $indent . $entry['lead'] . $entry['name'] . ': ' . $entry['value'] . ';';
            $declarations++;
        }

        // A rule left with comments and no declaration is a rule with nothing in it.
        return $declarations === 0 ? '' : implode("\n", $lines);
    }

    /**
     * Set/update a style rule (merges with existing properties).
     *
     * @param string      $selector         CSS selector
     * @param string      $styles           CSS declarations
     * @param string|null $mediaQuery       Optional media query context
     * @param array       $removeProperties Properties to remove
     * @return array Operation result ['action', 'selector', 'mediaQuery']
     */
    public function setStyleRule(string $selector, string $styles, ?string $mediaQuery = null, array $removeProperties = []): array {
        $action = 'added';

        if ($mediaQuery !== null) {
            $mediaBlock = $this->findTopLevelAtrule('media', $mediaQuery);
            if ($mediaBlock !== null) {
                $innerContent = substr($this->content, $mediaBlock['innerStart'], $mediaBlock['innerEnd'] - $mediaBlock['innerStart']);
                $innerParser  = new self($innerContent);
                $rule         = $innerParser->findTopLevelBlock($selector);

                if ($rule !== null) {
                    // The rule's declarations one level in from its selector, its } at the selector's column
                    $indent         = self::lineIndent($innerContent, $rule['start']);
                    $existingStyles = substr($innerContent, $rule['innerStart'], $rule['innerEnd'] - $rule['innerStart']);
                    $mergedStyles   = $this->mergeStyles($existingStyles, $styles, $removeProperties, $indent . '    ');

                    if (trim($mergedStyles) === '') {
                        // Remove this rule from the media content, as deleteStyleRule() does
                        $newInnerContent = self::withoutBlock($innerContent, $rule);
                        if (trim($newInnerContent) === '') {
                            // Media query is now empty — remove entire block
                            $this->content = substr($this->content, 0, $mediaBlock['start'])
                                           . substr($this->content, $mediaBlock['end']);
                            $this->content = preg_replace('/\n{3,}/', "\n\n", $this->content);
                            return ['action' => 'deleted', 'selector' => $selector, 'mediaQuery' => $mediaQuery];
                        }
                        $newMediaContent = '@media ' . $mediaBlock['prelude'] . ' {' . $newInnerContent . '}';
                        $this->content   = substr($this->content, 0, $mediaBlock['start'])
                                         . $newMediaContent
                                         . substr($this->content, $mediaBlock['end']);
                        return ['action' => 'deleted', 'selector' => $selector, 'mediaQuery' => $mediaQuery];
                    }

                    // Update the rule in inner content
                    $newRule         = $rule['selector'] . " {\n" . $mergedStyles . "\n" . $indent . "}";
                    $newInnerContent = substr($innerContent, 0, $rule['start'])
                                     . $newRule
                                     . substr($innerContent, $rule['end']);
                    $action = 'updated';

                } else {
                    // Add new rule to existing media block, one level in and after one blank line,
                    // as a new global rule is written
                    $formattedStyles = $this->formatStyles($styles, '        ');
                    $newRule         = "    " . $selector . " {\n" . $formattedStyles . "\n    }";
                    $newInnerContent = rtrim($innerContent) . (trim($innerContent) === '' ? "\n" : "\n\n") . $newRule . "\n";
                }

                // The block's inner text keeps the line break that follows its brace, so
                // the brace is written alone: adding one more grew a blank line each time.
                $newMediaContent = '@media ' . $mediaBlock['prelude'] . ' {' . $newInnerContent . '}';
                $this->content   = substr($this->content, 0, $mediaBlock['start'])
                                 . $newMediaContent
                                 . substr($this->content, $mediaBlock['end']);
            } else {
                // Media query doesn't exist — create it, in its order among the width blocks (mediaBlockPoint())
                $formattedStyles = $this->formatStyles($styles, '        ');
                $newMediaBlock   = "@media " . $mediaQuery . " {\n    " . $selector . " {\n" . $formattedStyles . "\n    }\n}";
                $this->content   = $this->spliceBlock($newMediaBlock, $this->mediaBlockPoint($mediaQuery));
            }

        } else {
            // Global scope
            $block = $this->findTopLevelBlock($selector);

            if ($block !== null) {
                $existingStyles = substr($this->content, $block['innerStart'], $block['innerEnd'] - $block['innerStart']);
                $mergedStyles   = $this->mergeStyles($existingStyles, $styles, $removeProperties);

                if (trim($mergedStyles) === '') {
                    $this->content = substr($this->content, 0, $block['start'])
                                   . substr($this->content, $block['end']);
                    $this->content = preg_replace('/\n{3,}/', "\n\n", $this->content);
                    return ['action' => 'deleted', 'selector' => $selector, 'mediaQuery' => null];
                }

                $newBlock      = $block['selector'] . " {\n" . $mergedStyles . "\n}";
                $this->content = substr($this->content, 0, $block['start'])
                               . $newBlock
                               . substr($this->content, $block['end']);
                $action = 'updated';
            } else {
                // A new rule, before the first top-level @media (addBlock()), so it overrides no conditional block
                $formattedStyles = $this->formatStyles($styles);
                $newRule         = $selector . " {\n" . $formattedStyles . "\n}";
                $this->content   = $this->spliceBlock($newRule, $this->newBlockPoint());
            }
        }

        return ['action' => $action, 'selector' => $selector, 'mediaQuery' => $mediaQuery];
    }
    
    /**
     * Delete a style rule.
     *
     * @param string      $selector   CSS selector
     * @param string|null $mediaQuery Optional media query context
     * @return bool True if deleted, false if not found
     */
    public function deleteStyleRule(string $selector, ?string $mediaQuery = null): bool {
        if ($mediaQuery !== null) {
            $mediaBlock = $this->findTopLevelAtrule('media', $mediaQuery);
            if ($mediaBlock === null) return false;

            $innerContent = substr($this->content, $mediaBlock['innerStart'], $mediaBlock['innerEnd'] - $mediaBlock['innerStart']);
            $innerParser  = new self($innerContent);
            $rule         = $innerParser->findTopLevelBlock($selector);
            if ($rule === null) return false;

            $newInnerContent = self::withoutBlock($innerContent, $rule);

            if (trim($newInnerContent) === '') {
                // Media query is now empty — remove entire block
                $this->content = substr($this->content, 0, $mediaBlock['start'])
                               . substr($this->content, $mediaBlock['end']);
            } else {
                // The inner text keeps the line breaks inside its braces: they are written alone
                $newMediaBlock = '@media ' . $mediaBlock['prelude'] . ' {' . $newInnerContent . '}';
                $this->content = substr($this->content, 0, $mediaBlock['start'])
                               . $newMediaBlock
                               . substr($this->content, $mediaBlock['end']);
            }
            $this->content = preg_replace('/\n{3,}/', "\n\n", $this->content);
            return true;
        }

        // Global scope
        $block = $this->findTopLevelBlock($selector);
        if ($block === null) return false;

        $this->content = substr($this->content, 0, $block['start'])
                       . substr($this->content, $block['end']);
        $this->content = preg_replace('/\n{3,}/', "\n\n", $this->content);
        return true;
    }
    
    /**
     * The at-rules a @keyframes block may sit inside: CSS allows one in a
     * conditional group rule, and every @keyframes command reaches it there.
     */
    private const KEYFRAMES_HOSTS = ['media', 'supports', 'layer', 'container', 'document', 'scope'];

    /**
     * Every @keyframes block, in document order, with its name and byte range, read
     * by the block tree: a brace inside a string or a comment never ends one early,
     * and text inside a comment or a string is never one. The name is a single word
     * of letters, digits, `_` and `-`; any other prelude is not taken as a name.
     *
     * @param int $offset added to every position (the block's place in the content
     *                    of the parser this one was cut from)
     * @return array<int, array{name: string, start: int, end: int, innerStart: int, innerEnd: int}>
     */
    private function keyframesBlocks(int $offset = 0): array {
        $found = [];
        foreach ($this->parseTopLevelBlocks() as $block) {
            if ($block['type'] !== 'atrule' || !empty($block['noBody'])) continue;
            $keyword = strtolower($block['keyword']);
            if ($keyword === 'keyframes') {
                if (preg_match('/^[\w-]+$/D', $block['prelude'])) {
                    $found[] = [
                        'name'       => $block['prelude'],
                        'start'      => $offset + $block['start'],
                        'end'        => $offset + $block['end'],
                        'innerStart' => $offset + $block['innerStart'],
                        'innerEnd'   => $offset + $block['innerEnd'],
                    ];
                }
            } elseif (in_array($keyword, self::KEYFRAMES_HOSTS, true)) {
                $inner = substr($this->content, $block['innerStart'], $block['innerEnd'] - $block['innerStart']);
                foreach ((new self($inner))->keyframesBlocks($offset + $block['innerStart']) as $nested) {
                    $found[] = $nested;
                }
            }
        }
        return $found;
    }

    /**
     * Get all @keyframes animations
     * @return array List of keyframe names and their content
     */
    public function getKeyframes(): array {
        if ($this->tooLarge) return [];   // an oversized sheet: refuse before the block tree allocates
        $keyframes = [];
        foreach ($this->keyframesBlocks() as $block) {
            $framesContent = substr($this->content, $block['innerStart'], $block['innerEnd'] - $block['innerStart']);

            // The frames, read by the block tree like any other rule: a frame's key
            // is the prelude before its brace, trimmed and otherwise verbatim — a
            // decimal (`12.5%`), a keyword list (`from, to`) — so setKeyframes takes
            // back exactly what this returns.
            $frames = [];
            $frameParser = new self($framesContent);
            foreach ($frameParser->parseTopLevelBlocks() as $frame) {
                if ($frame['type'] === 'rule') {
                    $frames[$frame['selector']] = trim(substr($framesContent, $frame['innerStart'], $frame['innerEnd'] - $frame['innerStart']));
                }
            }

            $keyframes[$block['name']] = $frames;
        }
        return $keyframes;
    }

    /**
     * Set/update a @keyframes animation. Every block of that name is replaced; with
     * none, the animation is written where a new rule goes (addBlock()).
     * @param string $name Animation name
     * @param array $frames Associative array of frame => styles
     * @return array Operation result
     */
    public function setKeyframes(string $name, array $frames): array {
        // On an oversized sheet, leave content untouched (the write cap
        // rejects the oversized file downstream).
        if ($this->tooLarge) {
            return ['action' => 'unchanged', 'name' => $name, 'frames' => array_keys($frames)];
        }
        $action = 'added';

        // Build the keyframes content
        $framesContent = '';
        foreach ($frames as $key => $styles) {
            $formattedStyles = $this->formatStyles($styles, '        ');
            $framesContent .= "    " . $key . " {\n" . $formattedStyles . "\n    }\n";
        }

        $newKeyframes = "@keyframes " . $name . " {\n" . $framesContent . "}";

        $blocks = array_filter($this->keyframesBlocks(), static fn(array $block) => $block['name'] === $name);
        if ($blocks) {
            // The last block first, so the positions of the earlier ones still hold.
            foreach (array_reverse($blocks) as $block) {
                $this->content = substr($this->content, 0, $block['start'])
                               . $newKeyframes
                               . substr($this->content, $block['end']);
            }
            $action = 'updated';
        } else {
            // Where a new rule goes (addBlock()): nothing comes after the width blocks
            $this->content = $this->spliceBlock($newKeyframes, $this->newBlockPoint());
        }

        return [
            'action' => $action,
            'name' => $name,
            'frames' => array_keys($frames)
        ];
    }

    /**
     * Delete a @keyframes animation: every block of that name, with the whitespace
     * around each, which becomes one line break.
     * @param string $name Animation name
     * @return bool True if deleted, false if not found
     */
    public function deleteKeyframes(string $name): bool {
        if ($this->tooLarge) return false;   // an oversized sheet: refuse before the block tree allocates
        $blocks = array_filter($this->keyframesBlocks(), static fn(array $block) => $block['name'] === $name);
        if (!$blocks) {
            return false;
        }
        foreach (array_reverse($blocks) as $block) {
            $start = $block['start'];
            $end   = $block['end'];
            while ($start > 0 && ctype_space($this->content[$start - 1])) {
                $start--;
            }
            $length = strlen($this->content);
            while ($end < $length && ctype_space($this->content[$end])) {
                $end++;
            }
            $this->content = substr($this->content, 0, $start) . "\n" . substr($this->content, $end);
        }
        return true;
    }
    
    /**
     * $inner with $rule, one of its top-level blocks, taken out, leaving nothing where it was: the
     * space before the rule goes with it, so what followed it takes its place — and a first rule's
     * place starts after the line break that opens the block.
     */
    private static function withoutBlock(string $inner, array $rule): string {
        $before = substr($inner, 0, $rule['start']);
        $after  = substr($inner, $rule['end']);
        if (trim($before) !== '') {
            return rtrim($before) . $after;
        }
        return rtrim($before, " \t") . preg_replace('/^\s*\n/', '', $after);
    }

    /** The spaces and tabs the line holding byte $pos of $text starts with. */
    private static function lineIndent(string $text, int $pos): string {
        $lineStart = strrpos(substr($text, 0, $pos), "\n");
        $from = $lineStart === false ? 0 : $lineStart + 1;
        return preg_match('/^[ \t]*/', substr($text, $from, $pos - $from), $m) ? $m[0] : '';
    }

    /**
     * Format CSS styles with proper indentation.
     */
    private function formatStyles(string $styles, string $indent = '    '): string {
        $formatted = [];
        foreach (self::readDeclarations($styles)[0] as $declaration) {
            $declaration = trim($declaration);
            if ($declaration !== '') {
                $formatted[] = $indent . $declaration . ';';
            }
        }
        return implode("\n", $formatted);
    }

    // =========================================================================
    // Where a new top-level block goes
    // =========================================================================

    /**
     * Add one or several top-level blocks (a rule, a variables block, a @keyframes, a snippet's CSS) where a new
     * rule goes: before the first top-level @media block, and before the comments directly above it, so a block
     * written later never overrides a conditional one (a stylesheet's width blocks, its reduced-motion block). With
     * no @media, at the end. One blank line on each side. Returns the stylesheet, which this parser now holds.
     *
     * Every writer of a new top-level block goes through here or through mediaBlockPoint(): setStyleRule (a rule),
     * setVariablesInScope (a :root or a [data-theme="dark"] block), setKeyframes, and injectSnippetCss.
     */
    public function addBlock(string $block): string {
        $this->content = $this->spliceBlock($block, $this->newBlockPoint());
        return $this->content;
    }

    /**
     * Where a new top-level block goes: the first top-level @media block, the comments directly above it included;
     * null when the sheet holds none (or is too large to read: the end, as the write cap refuses it anyway).
     */
    private function newBlockPoint(): ?int {
        foreach ($this->parseTopLevelBlocks() as $block) {
            if ($block['type'] === 'atrule' && strtolower($block['keyword']) === 'media' && empty($block['noBody'])) {
                return $this->withCommentsAbove($block['start']);
            }
        }
        return null;
    }

    /**
     * Where a new @media block goes. A query naming one width (max-width or min-width, in px, rem or em) goes in its
     * order among the width blocks: a max-width before the first with a smaller one (a tablet's before a phone's), a
     * min-width before the first with a larger one; with none of those, after the last width block; with no width
     * block at all, where a new rule goes (newBlockPoint()). Any other query goes at the end. Null: the end.
     */
    private function mediaBlockPoint(string $query): ?int {
        $width = self::queryWidth($query);
        if ($width === null) {
            return null;
        }
        $afterLast = null;
        foreach ($this->parseTopLevelBlocks() as $block) {
            if ($block['type'] !== 'atrule' || strtolower($block['keyword']) !== 'media' || !empty($block['noBody'])) {
                continue;
            }
            $existing = self::queryWidth($block['prelude']);
            if ($existing === null) {
                continue;
            }
            if ($existing[0] === $width[0]
                && ($width[0] === 'max' ? $existing[1] < $width[1] : $existing[1] > $width[1])) {
                return $this->withCommentsAbove($block['start']);
            }
            $afterLast = $block['end'];
        }
        return $afterLast ?? $this->newBlockPoint();
    }

    /**
     * The one width a media query names, as [max|min, pixels], 1rem = 1em = 16px (the browsers' default size, which
     * scales both units alike); null for a query naming no width, several, or another unit.
     */
    private static function queryWidth(string $query): ?array {
        $q = strtolower($query);
        if (preg_match_all('/\(\s*(max|min)-width\s*:\s*(\d+(?:\.\d+)?|\.\d+)\s*(px|rem|em)\s*\)/', $q, $m, PREG_SET_ORDER) !== 1
            || substr_count($q, 'width') !== 1) {
            return null;
        }
        return [$m[0][1], (float) $m[0][2] * ($m[0][3] === 'px' ? 1 : 16)];
    }

    /**
     * $pos moved up over the comments directly above it: each starting its own line, with only whitespace between it
     * and what follows. A heading comment stays with its block, and a comment closing a rule's line stays with it.
     */
    private function withCommentsAbove(int $pos): int {
        $at = $pos;
        while (true) {
            $before = rtrim(substr($this->content, 0, $at));
            if (!str_ends_with($before, '*/')) {
                break;
            }
            $open = strrpos($before, '/*');
            if ($open === false) {
                break;
            }
            $lineStart = strrpos(substr($before, 0, $open), "\n");
            $lead = substr($before, $lineStart === false ? 0 : $lineStart + 1, $open - ($lineStart === false ? 0 : $lineStart + 1));
            if (trim($lead) !== '') {
                break;
            }
            $at = $open;
        }
        return $at;
    }

    /**
     * The stylesheet with $block written at byte $at (null: at the end), one blank line on each side: an empty
     * stylesheet starts with the block, and a stylesheet ends with one line break.
     */
    private function spliceBlock(string $block, ?int $at): string {
        $block  = trim($block, "\n");
        $before = rtrim($at === null ? $this->content : substr($this->content, 0, $at));
        $after  = $at === null ? '' : ltrim(substr($this->content, $at));
        return ($before === '' ? '' : $before . "\n\n") . $block . ($after === '' ? "\n" : "\n\n" . $after);
    }

    /**
     * Remove a rule from global scope (not inside @media).
     * Returns the updated CSS content string.
     * Kept as a public method for external callers (e.g. injectSnippetCss.php).
     *
     * @param string $selector CSS selector to remove
     * @return string Updated CSS content
     */
    public function removeGlobalRule(string $selector): string {
        $block = $this->findTopLevelBlock($selector);
        if ($block === null) return $this->content;

        $result = substr($this->content, 0, $block['start'])
                . substr($this->content, $block['end']);
        return preg_replace('/\n{3,}/', "\n\n", $result);
    }
    
    /**
     * Extract CSS rules that match a set of classes, IDs, and tags
     * @param array $classes List of CSS class names (without .)
     * @param array $ids List of element IDs (without #)
     * @param array $tags List of HTML tag names
     * @param bool $includeRelated Include related selectors (e.g., .class:hover, .class::before)
     * @return array CSS rules grouped by scope (global, media queries)
     */
    public function getCssForSelectors(array $classes = [], array $ids = [], array $tags = [], bool $includeRelated = true): array {
        $result = [
            'global' => [],
            'mediaQueries' => [],
            'keyframes' => [],
            'rootVariables' => []
        ];
        
        // Build match patterns
        $patterns = [];
        
        foreach ($classes as $class) {
            $class = ltrim($class, '.');
            // Match .class anywhere in selector
            $patterns[] = '\.' . preg_quote($class, '/') . '(?![a-zA-Z0-9_-])';
        }
        
        foreach ($ids as $id) {
            $id = ltrim($id, '#');
            $patterns[] = '#' . preg_quote($id, '/') . '(?![a-zA-Z0-9_-])';
        }
        
        foreach ($tags as $tag) {
            // Match tag at word boundaries (not preceded/followed by alphanumeric)
            $patterns[] = '(?<![a-zA-Z0-9_-])' . preg_quote($tag, '/') . '(?![a-zA-Z0-9_-])';
        }
        
        if (empty($patterns)) {
            return $result;
        }
        
        $combinedPattern = '/(' . implode('|', $patterns) . ')/i';
        
        // Get all selectors (returns flat array with 'selector' and 'mediaQuery' keys)
        $allSelectors = $this->listSelectors();
        
        // Process each selector
        foreach ($allSelectors as $selectorInfo) {
            $selector = $selectorInfo['selector'];
            $mediaQuery = $selectorInfo['mediaQuery'];
            
            if (preg_match($combinedPattern, $selector)) {
                $rule = $this->getStyleRule($selector, $mediaQuery);
                if ($rule !== null) {
                    if ($mediaQuery === null) {
                        // Global rule
                        $result['global'][$selector] = $rule['styles'];
                    } else {
                        // Media query rule
                        if (!isset($result['mediaQueries'][$mediaQuery])) {
                            $result['mediaQueries'][$mediaQuery] = [];
                        }
                        $result['mediaQueries'][$mediaQuery][$selector] = $rule['styles'];
                    }
                }
            }
        }
        
        // Check if any matched rules use animations
        $allCss = implode(' ', array_values($result['global']));
        foreach ($result['mediaQueries'] as $rules) {
            $allCss .= ' ' . implode(' ', array_values($rules));
        }
        
        // Extract animation names used
        if (preg_match_all('/animation(?:-name)?:\s*([a-zA-Z0-9_-]+)/i', $allCss, $animMatches)) {
            $keyframes = $this->getKeyframes();
            foreach (array_unique($animMatches[1]) as $animName) {
                if (isset($keyframes[$animName])) {
                    $result['keyframes'][$animName] = $keyframes[$animName];
                }
            }
        }
        
        // Extract CSS variables used
        if (preg_match_all('/var\((--[a-zA-Z0-9_-]+)\)/i', $allCss, $varMatches)) {
            $rootVars = $this->getRootVariables();
            foreach (array_unique($varMatches[1]) as $varName) {
                if (isset($rootVars[$varName])) {
                    $result['rootVariables'][$varName] = $rootVars[$varName];
                }
            }
        }
        
        return $result;
    }
    
    /**
     * Format extracted CSS as a string
     * @param array $cssData Output from getCssForSelectors
     * @return string Formatted CSS
     */
    public function formatExtractedCss(array $cssData): string {
        $output = '';
        
        // Root variables
        if (!empty($cssData['rootVariables'])) {
            $output .= ":root {\n";
            foreach ($cssData['rootVariables'] as $name => $value) {
                // $name already includes -- prefix
                $output .= "    {$name}: {$value};\n";
            }
            $output .= "}\n\n";
        }
        
        // Global rules
        foreach ($cssData['global'] as $selector => $styles) {
            $output .= "{$selector} {\n{$styles}\n}\n\n";
        }
        
        // Media queries
        foreach ($cssData['mediaQueries'] as $media => $rules) {
            $output .= "@media {$media} {\n";
            foreach ($rules as $selector => $styles) {
                // Indent styles
                $indentedStyles = preg_replace('/^/m', '    ', $styles);
                $output .= "    {$selector} {\n{$indentedStyles}\n    }\n";
            }
            $output .= "}\n\n";
        }
        
        // Keyframes
        foreach ($cssData['keyframes'] as $name => $frames) {
            $output .= "@keyframes {$name} {\n";
            foreach ($frames as $key => $styles) {
                $output .= "    {$key} {\n        {$styles}\n    }\n";
            }
            $output .= "}\n\n";
        }
        
        return trim($output);
    }
    
}