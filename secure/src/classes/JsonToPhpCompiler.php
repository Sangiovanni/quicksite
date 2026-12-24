<?php

require_once __DIR__ . '/../functions/qsVerbCatalog.php';
require_once __DIR__ . '/../functions/componentPolicy.php';
require_once __DIR__ . '/../functions/nodeParamPolicy.php'; // qs_node_to_draw()
require_once __DIR__ . '/Translator.php';
require_once __DIR__ . '/UrlPolicy.php';
require_once __DIR__ . '/CallTransformer.php';
require_once __DIR__ . '/TagRegistry.php';
// qs_holds_language_switch(): a language switch is recognised here, before the page fills it, as the renderer
// recognises it. The page's own fill is the same file's qs_fill_placeholders(), which a build carries.
require_once __DIR__ . '/../functions/runtimePlaceholders.php';

/**
 * JsonToPhpCompiler
 *
 * Compiles JSON page structures into static PHP code for production builds.
 * Converts JSON nodes into PHP string concatenation with translator calls.
 */
class JsonToPhpCompiler {

    /** What is being compiled, for the log: a page as its route names it. */
    private string $drawnName = '';

    /** The component whose nodes are being compiled, '' on the page itself. */
    private string $drawnComponent = '';

    /** How much of nodePath is the address of the node that calls that component: the rest is the element's own, inside it. */
    private int $drawnComponentAt = 0;

    /** The elements of a wrong shape met so far (wrongElements()). */
    private array $wrongElements = [];

    /**
     * Set while compiling a structure that contains an <iframe>, so the
     * generated page requires IframeSandbox only when it has one to police.
     */
    private bool $needsIframeSandbox = false;

    /**
     * Set while compiling a structure that writes a translatable call argument
     * as a request-time lookup, so the generated file requires the runtime
     * handoff (which holds the lookup) only when it calls it.
     */
    private bool $needsRuntimeHandoff = false;

    /** How many elements that cannot show formatting (TagRegistry::PLAIN_TEXT_TAGS) hold the node being compiled. */
    private int $plainTextDepth = 0;
    private int $repeatDepth = 0;
    private array $rowEnums = [];
    private array $nodePath = [];

    /**
     * Compile a full page JSON structure to PHP code
     * 
     * @param array $structure The page JSON structure
     * @param string $pageTitle The page title key for translation
     * @param bool $showMenu Whether to show the menu (default: true)
     * @param bool $showFooter Whether to show the footer (default: true)
     * @return string The compiled PHP code
     */
    public function compilePage(array $structure, string $pageTitle, bool $showMenu = true, bool $showFooter = true, array $pageEvents = [], array $stateStores = []): string {
        $this->drawnName = $pageTitle;
        $this->needsIframeSandbox = false;
        $this->needsRuntimeHandoff = false;
        $output = "<?php\n\n";
        $output .= "require_once SECURE_FOLDER_PATH . '/src/classes/TrimParameters.php';\n";
        $output .= "\$trimParameters = new TrimParameters();\n";
        $output .= "require_once SECURE_FOLDER_PATH . '/src/classes/Translator.php';\n";
        $output .= "\$translator = new Translator(\$trimParameters->lang());\n";
        $output .= "\$lang = \$trimParameters->lang();\n";
        // {{param:}}, {{resolved:}} and the system placeholders are REQUEST-time
        // values — the URL being served, the data the resolver fetched for it, the
        // page's own address and language — so a compiled page cannot fold them in
        // the way it folds a translation key. It calls the function the live
        // renderer calls (qs_fill_placeholders()), with this request's params.
        $output .= "require_once SECURE_FOLDER_PATH . '/src/functions/runtimePlaceholders.php';\n";
        // UrlPolicy vets a URL attribute AFTER its placeholders are
        // substituted, so it has to be present at request time.
        $output .= "require_once SECURE_FOLDER_PATH . '/src/classes/UrlPolicy.php';\n";
        $output .= "\$__routeParams = \$trimParameters->routeParams();\n\n";
        
        // Add system variables for placeholders
        $output .= $this->generateSystemVariables();
        
        // Generate title from translation using page title parameter.
        //
        // SECURITY: the key goes through var_export, never
        // INTERPOLATED into a single-quoted PHP literal — interpolated, a title
        // carrying `'` would close the literal and make the rest executable
        // PHP. Route names are gated on write (addRoute allows only lowercase
        // alphanumerics, hyphens and `:param` segments), so nothing stored
        // reaches it; leaning on that alone would mean trusting a validator two
        // files away rather than emitting a literal the compiler controls.
        // var_export is what every other key in this file uses; see
        // compileTextNode.
        $output .= "// Get page title from translation\n";
        $output .= "\$pageTitle = \$translator->translate("
                 . var_export('page.titles.' . $pageTitle, true) . ");\n\n";
        $output .= "\$content = '';\n";
        // Normalize: if structure is a single node (associative array), wrap in array
        if (!empty($structure) && !array_is_list($structure)) {
            $structure = [$structure];
        }
        // Compiled BEFORE it is appended, because compiling is what discovers
        // whether this page needs the iframe-sandbox runtime, or the runtime
        // handoff for a translatable call argument.
        $hasRepeat = qs_structure_has_repeat($structure);
        if ($hasRepeat) {
            $output .= "require_once SECURE_FOLDER_PATH . '/src/functions/repeatRuntime.php';\n";
            $output .= '$__repeat = new QsRepeatContext(qs_get_resolved_vars(), '
                . var_export($pageTitle, true) . ', false, $GLOBALS[\'__qs_repeat_unavailable\'] ?? []);' . "\n";
        }
        $nodesOutput = $this->compileNodes($structure);

        // Compile page-level events (onload, onresize, onscroll) into a script tag
        $pageEventsPhp = $this->compilePageEvents($pageEvents);

        $output .= $this->iframeSandboxRequire();
        $output .= $this->runtimeHandoffRequire();
        $output .= $nodesOutput;
        if ($hasRepeat) {
            $output .= '$__repeat->sendHeader();' . "\n";
        }

        // Pass layout settings to Page constructor
        $showMenuStr = $showMenu ? 'true' : 'false';
        $showFooterStr = $showFooter ? 'true' : 'false';

        // The state stores travel as DATA, not as a ready-made <script> tag.
        // The tag is written by the shared runtime handoff, which also needs the
        // stores in array form to match them against this route's resolvers for
        // skip-fetch hydration — a tag it could only re-parse.
        $stateStoresLiteral = var_export($stateStores, true);

        $output .= "\nrequire_once SECURE_FOLDER_PATH . '/src/classes/Page.php';\n";
        $output .= "\$page = new Page(\$pageTitle, \$content, \$lang, {$showMenuStr}, {$showFooterStr}, {$pageEventsPhp}, {$stateStoresLiteral});\n";
        $output .= "\$page->render();\n";
        
        return $output;
    }
    

    /**
     * Compile page-level events into a <script> tag
     *
     * Converts page-events.json entries for a single route into JavaScript event listeners.
     * - onload → document.addEventListener("DOMContentLoaded", ...)
     * - onresize → window.addEventListener("resize", ...)
     * - onscroll → window.addEventListener("scroll", ...)
     * 
     * A translatable call argument is looked up when the page is served on a
     * multilingual site (see callSegmentsToPhp()), so what this returns is PHP.
     *
     * @param array $events The events for one page route, e.g. ['onload' => ['{{call:show:#modal}}']]
     * @return string A PHP expression giving the <script> tag, or '' (the empty
     *                string's literal) if no events
     */
    public function compilePageEvents(array $events): string {
        if (empty($events)) {
            return "''";
        }
        
        $eventScripts = [];
        
        // Map event names to their JS listener wrappers
        $eventMap = [
            'onload' => ['target' => 'document', 'event' => 'DOMContentLoaded'],
            'onresize' => ['target' => 'window', 'event' => 'resize'],
            'onscroll' => ['target' => 'window', 'event' => 'scroll'],
        ];
        
        foreach ($eventMap as $eventName => $listener) {
            if (!empty($events[$eventName]) && is_array($events[$eventName])) {
                // ⚠ JOIN FIRST, TRANSFORM ONCE — the same rule the live render
                // follows. Transforming each entry separately gives every call
                // its own isolated async IIFE, so a later step runs before an
                // awaited earlier one has resolved. That silently breaks
                // exactly the chains that need ordering: an onload
                // exchangeMagicLink → saveToken → redirect would redirect
                // before the token was ever saved. The awaitable-verb detection
                // can only see a chain it is handed whole.
                $chain = implode('', $events[$eventName]);
                $segments = CallTransformer::transformSegments($chain);
                $transformed = CallTransformer::resolveSegments($segments);
                // Keep any transformed result — a real QS.* call, or the
                // console.warn CallTransformer emits for an unknown verb. Skip
                // only when nothing was transformed at all.
                if ($transformed && $transformed !== $chain) {
                    $eventScripts[] = array_merge(
                        [$listener['target'] . '.addEventListener("' . $listener['event'] . '",function(){'],
                        $segments,
                        ['});']
                    );
                }
            }
        }
        
        if (empty($eventScripts)) {
            return "''";
        }
        
        return $this->callSegmentsToPhp(
            array_merge(['<script>'], array_merge(...$eventScripts), ['</script>']),
            fn(string $js) => "'" . addcslashes($js, "'\\") . "'"
        );
    }
    
    /**
     * Call segments (CallTransformer::transformSegments()) as one PHP expression.
     *
     * ⚠ A MULTILINGUAL build writes each translatable argument as a lookup the
     * page makes when it is served: build.php compiles each route once, so an
     * argument translated now would be served in the build's language to every
     * language of the site. qs_translated_call_argument() is the function the
     * live render calls, so a built page writes the argument exactly as the
     * preview does, in the visitor's language. A single-language build has one
     * answer, so it writes the argument now.
     *
     * ⚠ EVERY build writes a target on this site (a value starting with one '/')
     * as a composition the page makes when it is served (callTargetPhp()): the
     * base is where the site is deployed and the language is the request's, the
     * same two things its links are composed with. A chain with neither compiles
     * to one literal, exactly as it did.
     *
     * @param callable $quote string → the PHP literal the caller has always used
     */
    private function callSegmentsToPhp(array $segments, callable $quote): string {
        $multilingual = defined('MULTILINGUAL_SUPPORT') && MULTILINGUAL_SUPPORT;
        $parts = [];
        $pending = null;
        foreach ($segments as $segment) {
            if (!is_string($segment) && !isset($segment['target']) && !$multilingual) {
                // A single-language build has one answer for a translation: written now.
                $segment = CallTransformer::resolveSegments([$segment]);
            }
            if (is_string($segment)) {
                $pending = ($pending ?? '') . $segment;
                continue;
            }
            if ($pending !== null) {
                $parts[] = $quote($pending);
                $pending = null;
            }
            $parts[] = isset($segment['target'])
                ? 'qs_call_argument_js(' . $this->callTargetPhp($segment['target'], $segment['kind']) . ')'
                : 'qs_translated_call_argument(' . var_export($segment['arg'], true)
                    . ', ' . var_export($segment['keyword'], true) . ')';
            $this->needsRuntimeHandoff = true;
        }
        if ($pending !== null || empty($parts)) {
            $parts[] = $quote($pending ?? '');
        }
        return implode(' . ', $parts);
    }

    /**
     * A call's target on this site, as the PHP a built page evaluates when it is
     * served: a page through the compiled processUrl() — the build's base and the
     * request's language, as its links have — and a resource (a fetch's URL)
     * against the base alone. The live render composes the same way
     * (JsonToHtmlRenderer::composeCallTarget()).
     */
    private function callTargetPhp(string $url, string $kind): string {
        return $kind === 'page'
            ? 'processUrl(' . var_export($url, true) . ', $__lang)'
            : "(defined('BASE_URL') ? BASE_URL : '/') . " . var_export(ltrim($url, '/'), true);
    }

    /**
     * Compile menu/footer JSON structure to PHP code
     */
    public function compileMenuOrFooter(array $structure): string {
        $this->drawnName = 'menu or footer';
        $this->needsIframeSandbox = false;
        $this->needsRuntimeHandoff = false;
        $output = "<?php\n";
        $output .= "// This file is auto-generated by build command\n\n";
        
        // Add translator context
        $output .= "require_once SECURE_FOLDER_PATH . '/src/classes/TrimParameters.php';\n";
        $output .= "\$trimParameters = new TrimParameters();\n";
        $output .= "require_once SECURE_FOLDER_PATH . '/src/classes/Translator.php';\n";
        $output .= "\$translator = new Translator(\$trimParameters->lang());\n";
        $output .= "\$lang = \$trimParameters->lang();\n";
        // {{param:}}, {{resolved:}} and the system placeholders are REQUEST-time
        // values — the URL being served, the data the resolver fetched for it, the
        // page's own address and language — so a compiled page cannot fold them in
        // the way it folds a translation key. It calls the function the live
        // renderer calls (qs_fill_placeholders()), with this request's params.
        $output .= "require_once SECURE_FOLDER_PATH . '/src/functions/runtimePlaceholders.php';\n";
        // UrlPolicy vets a URL attribute AFTER its placeholders are
        // substituted, so it has to be present at request time.
        $output .= "require_once SECURE_FOLDER_PATH . '/src/classes/UrlPolicy.php';\n";
        $output .= "\$__routeParams = \$trimParameters->routeParams();\n\n";
        
        // Add system variables for placeholders
        $output .= $this->generateSystemVariables();
        
        $nodesOutput = $this->compileNodes($structure, true);
        $output .= $this->iframeSandboxRequire();
        $output .= $this->runtimeHandoffRequire();
        $output .= $nodesOutput;
        return $output;
    }
    
    /**
     * The require line a compiled structure needs for its iframes, or ''.
     *
     * Emitted only when compiling found an <iframe>: IframeSandbox is a sizable
     * class, and a page with no iframe should not parse it on every request.
     */
    private function iframeSandboxRequire(): string {
        return $this->needsIframeSandbox
            ? "require_once SECURE_FOLDER_PATH . '/src/classes/IframeSandbox.php';\n"
            : '';
    }

    /**
     * The require line for a structure that looks a call argument up when it is
     * served (callSegmentsToPhp()), or ''. Only such a structure needs it, so
     * every other compiled file stays as it was.
     */
    private function runtimeHandoffRequire(): string {
        return $this->needsRuntimeHandoff
            ? "require_once SECURE_FOLDER_PATH . '/src/functions/runtimeHandoff.php';\n"
            : '';
    }

    /**
     * The PHP a compiled file starts with for its addresses: the language they are composed in, processUrl() and
     * buildLanguageSwitchUrl(). The system placeholders themselves ({{__lang}} and friends) are filled where they
     * stand, in one pass with the others (qs_fill_placeholders()).
     */
    private function generateSystemVariables(): string {
        // ⚠ ASKED AT REQUEST TIME, FROM THE SOURCE THE RENDERER USES.
        //
        // The derivation is NOT generated into each page. A per-page copy — a
        // regex to strip the URL space, another to strip a language prefix
        // built by interpolating CONFIG's language list, a hardcoded `(en|fr)`
        // fallback for when CONFIG is absent — is three ways to get the same
        // answer slightly wrong, none of them the way the renderer gets it, and
        // a built page and a preview would disagree about what page they are on.
        //
        // projectLanguage.php travels into a build, so the language question has
        // one answer on both surfaces and there is nothing left to interpolate.
        $output  = "// The language this file's addresses are composed in (processUrl())\n";
        $output .= "\$__lang = qs_system_placeholders(['lang' => \$lang])['__lang'];\n\n";
        // Add processUrl helper function WITH function_exists check
        $output .= <<<'PHP'
    // Helper function to process URLs (add language prefix, handle absolute URLs)
    if (!function_exists('processUrl')) {
        function processUrl($url, $lang) {
            // Don't modify absolute URLs (http://, https://, //)
            if (preg_match('/^(https?:)?\/\//i', $url)) {
                return $url;
            }
            
            // Block dangerous protocols
            if (preg_match('/^(javascript|data|vbscript):/i', $url)) {
                return '#';
            }
            
            // Don't modify anchors, mailto, tel, etc.
            if (preg_match('/^(#|mailto:|tel:)/i', $url)) {
                return $url;
            }
            
            // Don't add language to asset paths
            if (preg_match('/^\/(assets|style)\//i', $url)) {
                return (defined('BASE_URL') ? BASE_URL : '') . ltrim($url, '/');
            }
            
            // Build URL with language prefix
            $fullUrl = defined('BASE_URL') ? BASE_URL : '';
            if (defined('MULTILINGUAL_SUPPORT') && MULTILINGUAL_SUPPORT && !empty($lang)) {
                // Don't add language if URL already starts with one of the project's
                // language codes (qs_project_languages(): its list, or its default
                // language when its config has none)
                $supportedLangs = qs_project_languages();
                $__prefixQuoted = [];
                foreach ($supportedLangs as $__sl) {
                    $__prefixQuoted[] = preg_quote((string) $__sl, '/');
                }
                $langPattern = '/^\\/(' . implode('|', $__prefixQuoted) . ')(\\/|$)/';
                if (!preg_match($langPattern, $url)) {
                    $fullUrl .= $lang . '/';
                }
            }
            $fullUrl .= ltrim($url, '/');
            
            // If URL is now empty (was "/" for home), fullUrl already has proper ending
            if (empty(ltrim($url, '/'))) {
                // fullUrl already ends with trailing slash (from BASE_URL or lang/)
                return $fullUrl;
            }
            
            // Ensure trailing slash if URL is just a language code. The codes are
            // the PROJECT's own (projectLanguage.php travels into the build and is
            // already loaded by the page's TrimParameters require), not a fixed
            // pair — a built site that speaks es/de gets the same treatment en/fr
            // used to get for free. Empty on a mono-language build, where a URL
            // that looks like a language code is an ordinary route.
            $__langCodes = qs_project_languages();
            if (!empty($__langCodes)) {
                $__quoted = [];
                foreach ($__langCodes as $__lc) {
                    $__quoted[] = preg_quote((string) $__lc, '/');
                }
                if (preg_match('/^(' . implode('|', $__quoted) . ')$/i', ltrim($url, '/'))) {
                    $fullUrl .= '/';
                }
            }

            return $fullUrl;
        }
    }
    
    // Helper function to build language switch URLs
    if (!function_exists('buildLanguageSwitchUrl')) {
        function buildLanguageSwitchUrl($targetLang) {
            // Use TrimParameters to parse current URL and generate proper URL
            require_once SECURE_FOLDER_PATH . '/src/classes/TrimParameters.php';
            $trimParams = new TrimParameters();
            
            // Check if current page is valid (not 404)
            if ($trimParams->page() === '404') {
                // Invalid route - redirect to home in target language
                $url = defined('BASE_URL') ? BASE_URL : '';
                if (defined('MULTILINGUAL_SUPPORT') && MULTILINGUAL_SUPPORT) {
                    $url .= $targetLang . '/';
                }
                return $url;
            }
            
            // Valid route - use TrimParameters to build URL with target language
            return $trimParams->samePageUrl($targetLang);
        }
    }

    PHP;
        
        return $output;
    }
    
    /**
     * Compile an array of nodes to PHP code
     */
    private function compileNodes(array $nodes, bool $echo = false): string {
        $output = '';
        foreach ($nodes as $index => $node) {
            $this->nodePath[] = $index;
            try {
                $output .= $this->compileNode($node, $echo);
            } finally {
                array_pop($this->nodePath);
            }
        }
        return $output;
    }
    
    /** What is wrong with a stored node that is drawn without a part, or not at all: once, however many pages use its component. */
    private function noteWrongElement($stored): void {
        $address = implode('.', array_slice($this->nodePath, $this->drawnComponentAt));
        $in = $this->drawnComponent === '' ? [] : ['component' => $this->drawnComponent];
        foreach (qs_node_shape_errors($stored) as [$fault, $part, $reason]) {
            $this->wrongElements[($in === [] ? "page {$this->drawnName}" : "component {$this->drawnComponent}") . " {$address} {$part}"]
                ??= ['page' => $this->drawnName] + $in + ['element' => $address, 'fault' => $fault, 'part' => $part, 'reason' => $reason];
        }
    }

    /**
     * The elements of a wrong shape among all this compiler compiled: the page (the first one, for a component's), the
     * component when it is in one, the element's address in that page or component, `fault` ('node' or 'text': the element is left out; 'list': the
     * part is read as empty; 'attribute': it is dropped), the part at fault and why, in words.
     *
     * @return list<array{page: string, component?: string, element: string, fault: string, part: string, reason: string}>
     */
    public function wrongElements(): array {
        return array_values($this->wrongElements);
    }

    /**
     * Compile a single node to PHP code
     */
    private function compileNode($node, bool $echo = false): string {
        $stored = $node;
        $node = qs_node_to_draw($node, $this->drawnName . ($this->drawnComponent === '' ? '' : ", component {$this->drawnComponent},"), $this->nodePath);
        if ($node !== $stored) {
            $this->noteWrongElement($stored);
        }
        if ($node === null) {
            return "// Invalid node (see the error log)\n";
        }

        // Handle component node
        if (isset($node['component'])) {
            return $this->compileComponent($node, $echo);
        }
        
        // Handle text node
        if (isset($node['textKey'])) {
            return $this->compileTextNode($node, $echo);
        }
        
        if (isset($node['repeat'], $node['tag']) && !$echo) {
            $repeat = $node['repeat'];
            $alias = var_export($repeat['as'], true);
            $depth = ++$this->repeatDepth;
            $row = '$__row' . $depth;
            $path = var_export(implode('.', $this->nodePath), true);
            try {
                $body = $this->compileTagNode($node, $echo);
            } finally {
                --$this->repeatDepth;
            }
            $declaration = var_export($repeat, true);
            $tag = var_export($node['tag'], true);
            return '$__repeat->append($content, $__repeat->notice(' . "{$declaration}, {$tag}, " . '$lang));' . "\n"
                . 'foreach ($__repeat->entries(' . $declaration . ", {$path}) as {$row}) {\n"
                . '$__repeat->push(' . "{$alias}, {$row});\ntry {\n"
                . $body . '} finally { $__repeat->pop(' . $alias . "); }\n}\n";
        }

        // Handle tag node
        if (isset($node['tag'])) {
            return $this->compileTagNode($node, $echo);
        }
        
        return "// Unknown node type\n";
    }
    
    /**
     * Compile a text node to PHP code
     */
    private function compileTextNode(array $node, bool $echo = false): string {
        $textKey = $node['textKey'];
        if ($this->rowEnums !== [] && is_string($textKey)) {
            $raw = str_starts_with($textKey, '__RAW__');
            $marker = $raw ? substr($textKey, 7) : $textKey;
            if (isset($this->rowEnums[$marker])) {
                $choice = $this->rowEnums[$marker];
                $code = 'switch (' . $this->rowEnumIndexExpr($choice) . ") {\n";
                foreach ($choice['options'] as $index => $option) {
                    $node['textKey'] = ($raw ? '__RAW__' : '') . (string) $option;
                    $code .= "case {$index}:\n" . $this->compileTextNode($node, $echo) . "break;\n";
                }
                return $code . "}\n";
            }
        }
        if (empty($textKey)) {
            return '';
        }
        $prefix = $echo ? 'echo ' : '$content .= ';
        $suffix = ';' . "\n";
        if ($this->repeatDepth > 0) {
            $prefix = '$__repeat->append($content, ';
            $suffix = ');' . "\n";
        }

        // __RAW__ marks raw text, as in the renderer (renderTextNode()): shown as
        // written, never looked up.
        if (strpos($textKey, '__RAW__') === 0) {
            // Raw text. A literal is fully known here, so the substitution call
            // is emitted ONLY when the text actually carries a placeholder —
            // most raw text does not, and a built page should not pay for a
            // scan that can never match. Every kind is filled in one pass, as
            // the renderer fills it (fillCall()).
            $rawText = substr($textKey, 7);
            $expr = var_export($rawText, true);
            if ($this->repeatDepth > 0 && str_contains($rawText, '{{row:')) {
                $expr = 'qs_fill_placeholders(' . $expr . ', [\'lang\' => $lang], $__routeParams, null, null, '
                    . 'static fn(string $r): string => $__repeat->scalar($r, '
                    . var_export(implode('.', $this->nodePath), true) . ') ?? \'\')';
            } elseif ($this->hasPlaceholder($rawText)) {
                $expr = $this->fillCall($expr, false);
            }
            return $prefix . 'htmlspecialchars(' . $expr . ', ENT_QUOTES | ENT_HTML5, \'UTF-8\')' . $suffix;
        } elseif (qs_component_is_lone_slot($textKey)) {
            // A slot nothing filled: shown as written, as the renderer shows it
            // (renderTextNode()), never looked up. Written as a single-quoted PHP
            // literal (var_export), where `{{` and `$` are plain characters; nothing
            // is filled in it, as the renderer fills nothing in it.
            return $prefix . 'htmlspecialchars(' . var_export($textKey, true) . ', ENT_QUOTES | ENT_HTML5, \'UTF-8\')' . $suffix;
        } else {
            // Translation key. The TRANSLATED string is what may carry a
            // placeholder ("Welcome, {{param:slug}}!"), and which translation
            // file is read depends on the request's language — so unlike raw
            // text this cannot be decided at compile time and the call is
            // always emitted. qs_fill_placeholders() fast-paths on a strpos when
            // there is nothing to substitute, and fills every kind in one pass.
            // The word's markers are read when the page is served, by the call the
            // renderer makes (qs_text_node_html(), textMarkers.php): before any
            // placeholder is filled, each run of words between them then filled and
            // escaped; inside an element that cannot show formatting, removed.
            return $prefix . 'qs_text_node_html($translator->translate(' . var_export($textKey, true) . '), '
                   . var_export($textKey, true) . ', ' . ($this->plainTextDepth > 0 ? 'true' : 'false')
                   . ', static fn(string $t): string => ' . $this->fillCall('$t', false) . ')' . $suffix;
        }
    }

    /**
     * Does this literal carry a placeholder a page fills when it is served: an
     * address's value (`{{param:}}`), the resolver's (`{{resolved:}}`), a
     * system one (`{{__lang}}` and friends) or, in an attribute, a word of the
     * site in the page's language (`{{word:}}`)? A literal with none is written
     * as it is, with no call; one with any is filled and only then checked.
     */
    private function hasPlaceholder(string $text): bool {
        return strpos($text, '{{param:') !== false
            || strpos($text, '{{resolved:') !== false
            || strpos($text, '{{__') !== false
            || strpos($text, '{{word:') !== false;
    }

    /**
     * The call a built page fills a text's or an attribute's placeholders with:
     * every kind in one pass, from the value as written, no value read again —
     * the call the renderer makes (qs_fill_placeholders(), runtimePlaceholders.php),
     * with this request's language, address values and resolver stash. In an
     * attribute, `{{__current_page;lang=xx}}` is this page's address in that
     * language (buildLanguageSwitchUrl()); in a text it stays as written.
     */
    private function fillCall(string $expr, bool $attribute): string {
        return 'qs_fill_placeholders(' . $expr . ', [\'lang\' => $lang], $__routeParams'
            . ($attribute ? ', null, static fn(string $l): string => buildLanguageSwitchUrl($l)' : '') . ')';
    }

    /**
     * The call a built page fills an address attribute with: fillCall()'s, with a file's language fallback
     * (qs_fill_address_placeholders(), the renderer's own call), each file of a `srcset` read on its own.
     */
    private function addressFillCall(string $expr, bool $srcset): string {
        return 'qs_fill_address_placeholders(' . $expr . ', [\'lang\' => $lang], $__routeParams, null, '
            . 'static fn(string $l): string => buildLanguageSwitchUrl($l), ' . ($srcset ? 'true' : 'false') . ')';
    }
    
    /**
     * Compile a tag node to PHP code
     */
    private function compileTagNode(array $node, bool $echo = false): string {
        $tag = $node['tag'] ?? '';

        // SECURITY: the SAME gate as the renderer (name
        // well-formed + not blocked + allowed), so preview and deploy agree.
        // Without it, a stored blocked <script>/<style> would ship to the build
        // even though the renderer drops it.
        if (!TagRegistry::isRenderable($tag)) {
            error_log("Compiler skipped non-renderable tag: {$tag}");
            return '';
        }

        $params = $node['params'] ?? [];
        $children = $node['children'] ?? [];
        $prefix = $echo ? 'echo ' : '$content .= ';
        $suffix = ';' . "\n";
        if ($this->repeatDepth > 0) {
            $prefix = '$__repeat->append($content, ';
            $suffix = ');' . "\n";
        }

        // SECURITY — the iframe sandbox policy, enforced exactly as the live
        // renderer enforces it. A build is a deployment of the same pages, so
        // which surface serves an embed must not decide what it is allowed to
        // do; a policy that held at /p/<id>/ and lapsed in production would be
        // a policy only the preview obeys.
        //
        // An author-supplied `sandbox` is dropped rather than merged — the
        // system decides this attribute, and letting page JSON widen it would
        // make the policy advisory.
        //
        // The ATTRIBUTE is computed at request time even though the src is
        // known now, because the POLICY is INSTALL-WIDE configuration that can
        // change without the page changing: a deployer who edits the embed
        // policy must not have to rebuild every site before it is obeyed. The
        // argument is the raw authored src, which is exactly what the renderer
        // passes — see the matching selection rule there.
        $isIframe = strtolower($tag) === 'iframe';
        $iframeSandboxExpr = '';
        if ($isIframe) {
            $this->needsIframeSandbox = true;
            // The sandbox is decided from the src the BROWSER loads: the FIRST
            // attribute whose name is `src`, in emission order — the one a
            // browser keeps when a tag carries `src` and `SRC` both, discarding
            // the rest. Whatever the first src's VALUE: a non-string src is not
            // skipped to reach a later one, because the browser does not skip it
            // either — it counts as '' (the same-origin branch) and the search
            // stops there. This mirrors JsonToHtmlRenderer exactly; the two
            // selection rules MUST stay identical, or one node is sandboxed two
            // ways across preview and a build.
            //
            // A `srcdoc` supplies the frame's document itself, so the host named
            // in `src` is never fetched and the sandbox must be decided on the
            // srcdoc — which inherits the deployed site's own origin — rather
            // than on the src. Only the BOOLEAN is baked into the compiled page:
            // the srcdoc string itself stays an ordinary attribute, out of the
            // PHP literal.
            $iframeSrc = '';
            $srcFound = false;
            $hasSrcdoc = false;
            foreach ($params as $attrName => $attrValue) {
                $lowerName = strtolower((string) $attrName);
                if ($lowerName === 'src' && !$srcFound) {
                    $iframeSrc = is_string($attrValue) ? $attrValue : '';
                    $srcFound = true;
                } elseif ($lowerName === 'srcdoc') {
                    $hasSrcdoc = true;
                }
            }
            foreach (array_keys($params) as $attrName) {
                if (strtolower($attrName) === 'sandbox') {
                    unset($params[$attrName]);
                }
            }
            $iframeSandboxExpr = '" . IframeSandbox::getSandboxAttributeFor('
                . var_export($iframeSrc, true) . ', ' . var_export($hasSrcdoc, true) . ') . "';
        }
        
        $output = '';
        
        // Build opening tag with attributes
        if (empty($params) && !$isIframe) {
            // Simple tag without attributes
            $output .= $prefix . '"<' . $tag . '>"' . $suffix;
        } elseif (empty($params)) {
            // An iframe with no attributes at all still gets the policy.
            $output .= $prefix . '"<' . $tag . ' ' . $iframeSandboxExpr . '>"' . $suffix;
        } else {
            // Tag with attributes - need to handle system placeholders
            $output .= $prefix . '"<' . $tag;

            // A meta's refresh: the content whose address a built page draws
            // safe (metaRefreshGuard()).
            $refreshGuard = strtolower($tag) === 'meta' ? $this->metaRefreshGuard($params) : null;

            // URL-sink recognition + rewriting scope come from the shared
            // UrlPolicy (R-6, same class the renderer uses) — see per-attr below.
            foreach ($params as $attrName => $attrValue) {
                // ── THE NAME, BEFORE ANYTHING ELSE ────────────────────────
                //
                // SECURITY: the name is emitted VERBATIM into
                // a double-quoted PHP string literal on every branch below, so
                // a name carrying `"` would close that literal and make the rest
                // of it executable PHP in the compiled page — dormant in the
                // artifact, and running the moment the built site served the
                // route. The renderer refuses these names (renderAttribute); a
                // compiler that accepted them would make production the weaker
                // of the two surfaces.
                //
                // Same gate, same outcome, one definition: a malformed name is
                // DROPPED, exactly as the tag gate above drops a non-renderable
                // tag. It is not escaped — an attribute name is an identifier,
                // not text (see TagRegistry::isRenderableAttributeName).
                //
                // Cast because PHP turns a numeric JSON object key into an int.
                $attrName = (string) $attrName;
                if (!TagRegistry::isRenderableAttributeName($attrName)) {
                    error_log("Compiler skipped invalid attribute name: {$attrName}");
                    continue;
                }

                // ── VALUE SHAPES ──────────────────────────────────────────
                // The renderer decides these at render time; the compiler knows
                // the authored value now, so it decides them here. Same rules,
                // same outcomes — each one below is a place the two surfaces
                // would otherwise disagree.

                // An ARRAY is not a value an attribute can carry. Compiled, it
                // would become htmlspecialchars(array(…)), a TypeError at REQUEST
                // time: the built page would answer 200 with a fatal in the body
                // and everything after the offending tag missing.
                if (is_array($attrValue)) {
                    error_log("Compiler: attribute '{$attrName}' has an array value — attribute dropped");
                    continue;
                }

                // A boolean attribute is present or absent, never `="1"` or
                // `=""`. `controls=""` in particular is read by HTML as TRUE,
                // so compiling `false` to an empty value would say the opposite
                // of what was authored.
                if (is_bool($attrValue)) {
                    if ($attrValue) {
                        $output .= ' ' . $attrName;
                    }
                    continue;
                }

                // Null drops; empty drops unless empty is the meaning.
                if ($attrValue === null) {
                    continue;
                }
                if ($attrValue === '' && !in_array($attrName, TagRegistry::EMPTY_MEANINGFUL_ATTRIBUTES, true)) {
                    continue;
                }

                if ($this->rowEnums !== [] && strtolower($attrName) === 'class' && is_string($attrValue)) {
                    $parts = qs_repeat_enum_fragments($attrValue, $this->rowEnums);
                    if ($parts !== [$attrValue] || isset($this->rowEnums[$attrValue])) {
                        $expr = $this->rowEnumClassExpr($attrName, $parts);
                        $output .= '" . ' . $expr . ' . "';
                        continue;
                    }
                }
                $rowAttribute = $this->repeatDepth > 0 && is_string($attrValue) && str_contains($attrValue, '{{row:');
                if ($rowAttribute && !qs_repeat_allows_attribute($tag, $attrName)) {
                    continue;
                }

                // Handle event handler attributes (on*) - only allow {{call:...}} syntax
                if (preg_match('/^on[a-z]+$/i', $attrName)) {
                    if (is_string($attrValue) && strpos($attrValue, '{{call:') !== false) {
                        // A submit handler that keeps the page: the renderer's rule, decided in one place.
                        $segments = CallTransformer::transformSegments($attrValue,
                            CallTransformer::submitKeepsPage($tag, $attrName, $attrValue, $params));
                        $transformedValue = CallTransformer::resolveSegments($segments);
                        // Validated as written in the build's language. Any
                        // translation is written as a complete literal, so no
                        // language can make the handler anything else.
                        if (CallTransformer::isValidHandler($transformedValue)) {
                            $output .= ' ' . $attrName . '=\\"" . htmlspecialchars(';
                            $output .= $this->callSegmentsToPhp($segments, fn(string $js) => var_export($js, true));
                            $output .= ', ENT_QUOTES | ENT_HTML5, \'UTF-8\') . "\\"';
                        }
                        // Skip if transformation failed (blocked)
                    }
                    // Skip raw JS event handlers (blocked)
                    continue;
                }
                
                if ($rowAttribute) {
                    if (in_array($attrName, TagRegistry::TRANSLATABLE_ATTRIBUTES, true)
                        && str_starts_with($attrValue, '__RAW__')) {
                        $attrValue = substr($attrValue, 7);
                    }
                    $output .= '" . qs_repeat_attribute(' . var_export($attrName, true) . ', '
                        . var_export($attrValue, true) . ', [\'lang\' => $lang], $__routeParams, null, '
                        . 'static fn(string $l): string => buildLanguageSwitchUrl($l), '
                        . 'static fn(string $u): string => processUrl($u, $__lang), $__repeat, '
                        . var_export(implode('.', $this->nodePath), true) . ') . "';
                    continue;
                }
                $expr = $this->attributeValueExpr($attrName, $attrValue);
                if ($refreshGuard !== null && $attrName === $refreshGuard['key'] && is_string($attrValue)) {
                    $expr = $this->refreshContentExpr($expr, $attrName, $attrValue, $refreshGuard['httpEquiv']);
                }
                $output .= ' ' . $attrName . '=\\"" . htmlspecialchars(' . $expr . ', ENT_QUOTES | ENT_HTML5, \'UTF-8\') . "\\"';
            }
            
            if ($isIframe) {
                $output .= ' ' . $iframeSandboxExpr;
            }
            $output .= '>"' . $suffix;
            }
        
        // Void elements don't have children or closing tags: TagRegistry's list, the renderer's
        $isVoid = TagRegistry::isVoidElement($tag);
        
        // Render children. Inside an element that cannot show formatting, a word's markers are removed.
        if (!$isVoid && !empty($children)) {
            $plain = in_array(strtolower($tag), TagRegistry::PLAIN_TEXT_TAGS, true);
            $this->plainTextDepth += $plain ? 1 : 0;
            try {
                $output .= $this->compileNodes($children, $echo);
            } finally {
                $this->plainTextDepth -= $plain ? 1 : 0;
            }
        }
        
        // Closing tag
        if (!$isVoid) {
            $output .= $prefix . '"</' . $tag . '>"' . $suffix;
        }
        
        return $output;
    }

    /**
     * The PHP expression a built page evaluates for one attribute's value, which
     * compileTagNode() writes inside htmlspecialchars(). For a string, a number
     * or any other scalar the renderer would write: the caller has already
     * dropped what is no value (an array, a boolean, null, an empty string where
     * empty means nothing) and an event handler.
     */
    private function attributeValueExpr(string $attrName, $attrValue): string {
        // Scheme safety applies to ANY URL sink (namespace-aware, e.g.
        // xlink:href); BASE_URL/language rewriting only to the classic
        // rewritable set (UrlPolicy::REWRITABLE_URL_ATTRIBUTES).
        $isUrlAttr    = UrlPolicy::isUrlAttribute($attrName);
        $needsRewrite = UrlPolicy::isRewritableUrlAttribute($attrName);
        $isSrcset     = UrlPolicy::isSrcsetAttribute($attrName);

        // A raw text (`__RAW__`) is read in a translatable attribute and nowhere
        // else, before any placeholder is filled: the marker is removed and
        // nothing is translated, as JsonToHtmlRenderer::renderAttribute() reads it.
        // In any other attribute nothing is translated and nothing is removed: a
        // `__RAW__` there is part of the value, drawn and checked as written.
        $translatable = is_string($attrValue) && in_array($attrName, TagRegistry::TRANSLATABLE_ATTRIBUTES, true);
        $raw = $translatable && strpos($attrValue, '__RAW__') === 0;
        if ($raw) {
            $attrValue = substr($attrValue, 7);
        }

        if (is_string($attrValue) && $this->hasPlaceholder($attrValue)) {
            // {{param:}}, {{resolved:}} and the system placeholders carry
            // REQUEST-time values, so the substitution is a call, not a fold:
            // every kind filled in one pass from the value as written, as the
            // renderer fills it (fillCall()). Without it a visitor would be
            // served data-slug="{{param:slug}}" verbatim.
            //
            // ⚠ THE POLICY MUST SEE THE SUBSTITUTED VALUE. Sanitising
            // the literal placeholder and substituting afterwards would
            // let a route param inject a scheme past the check — on
            // either surface. So UrlPolicy::sanitize wraps the
            // substitution at RUNTIME rather than folding at compile
            // time, and processUrl composes on top of the safe value.
            //
            // A language switch (`{{__current_page;lang=xx}}`) fills in a
            // complete address, made safe and never composed again; once filled
            // it looks like any address, so it is recognised here, before, as
            // the renderer recognises it (qs_holds_language_switch()).
            $isLanguageSwitch = qs_holds_language_switch($attrValue);
            $expr = $isUrlAttr
                ? $this->addressFillCall(var_export($attrValue, true), $isSrcset)
                : $this->fillCall(var_export($attrValue, true), true);
            if (UrlPolicy::isAddressListAttribute($attrName)) {
                // Each address of the list made safe, and composed where the attribute
                // is rewritable, once the page fills it, as the preview does.
                return 'UrlPolicy::mapAddresses(' . var_export($attrName, true) . ', ' . $expr . ', '
                    . $this->listedAddressFn($needsRewrite && !$isLanguageSwitch) . ')';
            }
            if ($isUrlAttr) {
                $expr = 'UrlPolicy::sanitize(' . $expr . ')';
                if ($needsRewrite && !$isLanguageSwitch) {
                    $expr = 'processUrl(' . $expr . ', $__lang)';
                }
            }
            return $expr;
        }
        if ($translatable && !$raw && Translator::isAttributeKey($attrValue)) {
            // A translation KEY in a translatable attribute. Emitted as a
            // runtime lookup for the same reason a text node is: which
            // translation file answers depends on the request's language. An
            // attribute shows no formatting: the word's markers are removed, as the
            // renderer removes them (qs_text_word_plain()), and its placeholders
            // are then filled as the renderer fills them (fillCall()). No
            // translatable attribute is a URL (TagRegistry::TRANSLATABLE_ATTRIBUTES).
            return $this->fillCall('qs_text_word_plain($translator->translate(' . var_export($attrValue, true) . '), '
                . var_export($attrValue, true) . ')', true);
        }

        // Static value — the attacker-controlled case. Make it
        // scheme-SAFE at COMPILE time (shared UrlPolicy) so the
        // deployed literal can never carry a dangerous scheme; this
        // covers the non-rewritable sinks (xlink:href, …) too.
        if ($isSrcset && is_string($attrValue)) {
            return $this->staticSrcsetExpr($attrValue);
        }
        if ($isUrlAttr && is_string($attrValue)) {
            // No runtime placeholder: the value is fully known, so the
            // policy can be applied once, here (to each address of a `ping`).
            $safeValue = UrlPolicy::mapAddresses($attrName, $attrValue, [UrlPolicy::class, 'sanitize']);
            // Still BASE_URL/lang-rewritten at deploy, on a safe value.
            return $needsRewrite
                ? 'processUrl(' . var_export($safeValue, true) . ', $__lang)'
                : var_export($safeValue, true);
        }
        return var_export($attrValue, true);
    }

    /**
     * The function a built page makes one address of a list with
     * (UrlPolicy::mapAddresses()): made safe, then, when $compose says so,
     * composed by the compiled processUrl() (which leaves an absolute address as
     * it is). A `ping` is never composed, nor is a language switch, which is
     * complete already.
     */
    private function listedAddressFn(bool $compose): string {
        return $compose
            ? 'static fn($u) => processUrl(UrlPolicy::sanitize($u), $__lang)'
            : 'static fn($u) => UrlPolicy::sanitize($u)';
    }

    /**
     * A list of files (a `srcset`, an `imagesrcset`) this compile knows whole:
     * each file's address made safe now and composed by processUrl() when the
     * page is served, the text around the addresses as written, the value's
     * leading whitespace dropped as UrlPolicy::mapAddresses() drops it. A
     * one-file value compiles exactly as an src does.
     */
    private function staticSrcsetExpr(string $srcset): string {
        $srcset = ltrim($srcset, " \t\n\r\0\x0B\f");
        $parts = [];
        $pos = 0;
        foreach (UrlPolicy::srcsetAddresses($srcset) as [$at, $length]) {
            if ($at > $pos) {
                $parts[] = var_export(substr($srcset, $pos, $at - $pos), true);
            }
            $parts[] = 'processUrl(' . var_export(UrlPolicy::sanitize(substr($srcset, $at, $length)), true) . ', $__lang)';
            $pos = $at + $length;
        }
        if ($pos < strlen($srcset) || $parts === []) {
            $parts[] = var_export(substr($srcset, $pos), true);
        }
        return implode(' . ', $parts);
    }

    /**
     * An attribute's value as a built page draws it, when this compile already
     * knows it: a string with no placeholder, a raw text's marker dropped in a
     * translatable attribute (attributeValueExpr()'s rule). Null when only the
     * request can tell (a placeholder, a translation key), and for anything but
     * a string. For an attribute that is no URL: a URL's value is also made safe
     * and composed (attributeValueExpr()).
     */
    private function staticAttributeValue(string $attrName, $attrValue): ?string {
        if (!is_string($attrValue)) {
            return null;
        }
        if (in_array($attrName, TagRegistry::TRANSLATABLE_ATTRIBUTES, true)) {
            if (strpos($attrValue, '__RAW__') === 0) {
                $attrValue = substr($attrValue, 7);
            } elseif (Translator::isAttributeKey($attrValue)) {
                return null;
            }
        }
        return $this->hasPlaceholder($attrValue) ? null : $attrValue;
    }

    /**
     * Which param of a meta holds the content of a refresh, and whether it is
     * one: ['key' => the content's param, 'httpEquiv' => null when this compile
     * knows the meta is a refresh, else the expression of its http-equiv, which
     * decides when the page is served]. Null when the meta is no refresh, or has
     * no content to draw safe.
     *
     * A browser keeps the first attribute of a name in any letter case, so the
     * first `http-equiv` decides and the first `content` is the one drawn safe.
     * ⚠ THIS SELECTION RULE AND JsonToHtmlRenderer::refreshContentKey()'S MUST STAY
     * IDENTICAL, as the iframe's are: one meta must not refresh in one surface
     * and not the other.
     */
    private function metaRefreshGuard(array $params): ?array {
        $httpEquivKey = null;
        $contentKey = null;
        foreach ($params as $attrName => $attrValue) {
            $lowerName = strtolower((string) $attrName);
            if ($lowerName === 'http-equiv' && $httpEquivKey === null) {
                $httpEquivKey = (string) $attrName;
            } elseif ($lowerName === 'content' && $contentKey === null) {
                $contentKey = (string) $attrName;
            }
        }
        if ($httpEquivKey === null || $contentKey === null || !is_string($params[$httpEquivKey])) {
            return null;
        }
        $known = $this->staticAttributeValue($httpEquivKey, $params[$httpEquivKey]);
        if ($known !== null) {
            return UrlPolicy::isRefresh($known) ? ['key' => $contentKey, 'httpEquiv' => null] : null;
        }
        return ['key' => $contentKey, 'httpEquiv' => $this->attributeValueExpr($httpEquivKey, $params[$httpEquivKey])];
    }

    /**
     * A refresh's content, its address drawn safe (UrlPolicy::safeRefreshContent()):
     * folded here when this compile knows the content, and left exactly as it was
     * when that content holds no refused address; otherwise checked when the page
     * is served, on the value it then holds. $httpEquivExpr is null when the meta
     * is known to be a refresh, else the expression that decides it.
     */
    private function refreshContentExpr(string $expr, string $attrName, string $attrValue, ?string $httpEquivExpr): string {
        $known = $this->staticAttributeValue($attrName, $attrValue);
        if ($known !== null) {
            $safe = UrlPolicy::safeRefreshContent($known);
            if ($safe === $known) {
                return $expr;
            }
            return $httpEquivExpr === null
                ? var_export($safe, true)
                : 'UrlPolicy::safeMetaContent(' . $httpEquivExpr . ', ' . $expr . ')';
        }
        return $httpEquivExpr === null
            ? 'UrlPolicy::safeRefreshContent((string) (' . $expr . '))'
            : 'UrlPolicy::safeMetaContent(' . $httpEquivExpr . ', (string) (' . $expr . '))';
    }

    /**
     * Compile a component node (inline component structure)
     */
    private function compileComponent(array $node, bool $echo = false): string {
        $componentName = $node['component'] ?? null;
        $data = $node['data'] ?? [];
        
        if (empty($componentName)) {
            return "// Missing component name\n";
        }

        // SECURITY: the four diagnostics below never
        // INTERPOLATE the component name into the generated `//` comment. A
        // name carrying a newline would end the comment and put the remainder
        // of the name into the compiled page as executable PHP — the same class
        // of hole as the attribute name above, through a line that looks inert.
        // Nothing validates a component REFERENCE on write (editStructure
        // checks tags and params, never `component`), so the name arrives
        // unconstrained.
        //
        // The name goes to error_log, which is where a maintainer looks for
        // "why is my component missing?" anyway, and where the tag gate already
        // sends its own refusals. The generated comment says what happened
        // without echoing author data into code.
        //
        // SECURITY: the reference is never concatenated
        // straight into this path — `../` would walk out of the components
        // directory and read any .json the process can reach, and where the
        // out-of-jail target is component-shaped, its content would COMPILE
        // INTO THE BUILT SITE. The shared resolver - the same one
        // JsonToHtmlRenderer::loadComponent asks - decides that a reference is
        // a bare component name and that the file it names really sits inside
        // this project's components directory.
        $componentPath = qs_resolve_component_path($componentName, PROJECT_PATH . '/templates/model/json/components');

        if ($componentPath === null) {
            error_log("Compiler: component not found or reference refused: "
                . (is_string($componentName) ? $componentName : gettype($componentName)));
            return "// Component not found (name in the error log)\n";
        }

        $componentJson = @file_get_contents($componentPath);
        if ($componentJson === false) {
            error_log("Compiler: failed to read component: {$componentName}");
            return "// Failed to read component (name in the error log)\n";
        }

        $componentStructure = json_decode($componentJson, true);

        // An empty component draws nothing, as served
        if ($componentStructure === []) {
            return '';
        }

        if (!$componentStructure) {
            error_log("Compiler: invalid component JSON: {$componentName}");
            return "// Invalid component JSON (name in the error log)\n";
        }
        
        // Extract __enums__ metadata and strip it from template before processing
        $enums = is_array($componentStructure['__enums__'] ?? null) ? $componentStructure['__enums__'] : null;
        unset($componentStructure['__enums__']);
        
        $previousEnums = $this->rowEnums;
        if ($enums) {
            $data = $this->repeatDepth === 0
                ? qs_component_enum_data($enums, $data, $componentName)
                : qs_repeat_component_data($enums, $data, $componentName, $this->rowEnums);
        }
        
        // Then process component template with data
        $processedComponent = qs_bind_component_template($componentStructure, $data);

        // The call's own `params` merged into the bound root, by the one merge the renderer makes
        // (qs_component_call_params()): a class given where a page calls a component is built as served
        $processedComponent = qs_component_call_params($processedComponent, $node['params'] ?? null);
        
        $outerComponent = $this->drawnComponent;
        $outerAt = $this->drawnComponentAt;
        $this->drawnComponent = $componentName;
        $this->drawnComponentAt = count($this->nodePath);
        try {
            return $this->compileNode($processedComponent, $echo);
        } finally {
            $this->drawnComponent = $outerComponent;
            $this->drawnComponentAt = $outerAt;
            $this->rowEnums = $previousEnums;
        }
    }

    private function rowEnumIndexExpr(array $choice): string {
        return '$__repeat->enumIndex(' . var_export($choice['reference'], true) . ', '
            . var_export($choice['indices'], true) . ', ' . ($choice['default'] ?? 0) . ', '
            . var_export(implode('.', $this->nodePath), true) . ', ' . var_export($choice['name'], true) . ')';
    }

    private function rowEnumClassExpr(string $name, array $parts): string {
        $pieces = [];
        foreach ($parts as $part) {
            if (!isset($this->rowEnums[$part])) {
                $pieces[] = $this->attributeValueExpr($name, $part);
                continue;
            }
            $choice = $this->rowEnums[$part];
            $options = array_map(static fn($value): string => (string) $value, $choice['options']);
            $pieces[] = '(' . var_export($options, true) . '[' . $this->rowEnumIndexExpr($choice) . '])';
        }
        return 'qs_repeat_enum_class(' . var_export($name, true) . ', ' . implode(' . ', $pieces) . ')';
    }

}