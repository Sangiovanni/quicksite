<?php

require_once __DIR__ . '/repeatPolicy.php';

/** How many characters of a field's value whoever chooses among an entry's fields is shown. */
const QS_REPEAT_SHOWN_VALUE = 200;

final class QsRepeatAnswerBudget
{
    private int $used = 0;
    private int $largest = 0;

    public function fits(int $answerBytes, int $additionalBytes): bool
    {
        return $answerBytes <= QS_REPEAT_MAX_ANSWER_BYTES
            && $additionalBytes <= QS_REPEAT_MAX_PAGE_ANSWER_BYTES - $this->used;
    }

    public function take(int $answerBytes, int $additionalBytes): bool
    {
        if (!$this->reserve($answerBytes, $additionalBytes)) {
            return false;
        }
        $this->largest = max($this->largest, $answerBytes);
        return true;
    }

    /** Count a transfer's bytes before keeping or discarding its answer. */
    public function reserve(int $answerBytes, int $additionalBytes): bool
    {
        if (!$this->fits($answerBytes, $additionalBytes)) {
            return false;
        }
        $this->used += $additionalBytes;
        return true;
    }

    public function finish(int $bytes, bool $keep): void
    {
        if ($keep) {
            $this->largest = max($this->largest, $bytes);
        } else {
            $this->used -= $bytes;
        }
    }

    public function nearLimit(): bool
    {
        return $this->largest > QS_REPEAT_MAX_ANSWER_BYTES / 2 || $this->used > QS_REPEAT_MAX_PAGE_ANSWER_BYTES / 2;
    }
}

class QsRepeatRenderError extends RuntimeException
{
}

final class QsRepeatLimit extends QsRepeatRenderError
{
}

final class QsRepeatContext
{
    /** Elements that hold no text, in a parent that shows none: a browser moves it out of the table, or hides it. */
    private const NO_NOTICE_TAGS = ['colgroup', 'col', 'source', 'track'];
    /** Elements whose own text a browser does not show. */
    private const HIDDEN_TEXT_TAGS = ['video', 'audio', 'iframe', 'canvas', 'svg', 'progress', 'meter', 'datalist'];

    private array $rows = [];
    private bool $warned = false;
    private bool $enumWarned = false;
    private int $entries = 0;
    private int $bytes = 0;
    private array $noticed = [];

    public function __construct(private array $resolved, private string $page, private bool $sample = false,
        private array $unavailable = [], private bool $liveSample = false)
    {
    }

    public function labelOnly(): bool
    {
        return $this->sample && !$this->liveSample;
    }

    /** Count the sample's collection without expanding it, then choose its first entry. */
    public function editorEntry(array $repeat): array
    {
        $fallback = [($repeat['key'] ?? '0'), null, 1];
        if (!$this->liveSample) {
            return [$fallback, null];
        }
        $collection = $this->collection($repeat);
        if (!is_array($collection) && !is_object($collection)) {
            return [$fallback, 0];
        }
        $items = (array) $collection;
        if (isset($repeat['key'])) {
            $key = $repeat['key'];
            return array_key_exists($key, $items) ? [[$key, $items[$key], 1], 1] : [$fallback, 0];
        }
        $first = array_key_first($items);
        return $first === null ? [$fallback, 0] : [[(string) $first, $items[$first], 1], count($items)];
    }

    /** The fields of an entry, each by its path of names. Stop at lists, whose entries have their own scope. */
    public static function fieldPaths($entry, array $prefix = [], array &$paths = []): array
    {
        if (count($prefix) >= 8 || (!is_object($entry) && (!is_array($entry) || array_is_list($entry)))) {
            return $paths;
        }
        foreach ($entry as $key => $child) {
            if (count($paths) >= 64) break;
            $name = (string) $key;
            if (strlen($name) > 100 || preg_match('/[{}\x00-\x1f\x7f]/', $name)) continue;
            $path = [...$prefix, $name];
            $paths[] = $path;
            self::fieldPaths($child, $path, $paths);
        }
        return $paths;
    }

    /**
     * The same fields with what they hold, for whoever chooses among them: the path as a reference writes it, the kind
     * JSON gives it, and the text a page would write, cut short. An entry that is itself a value has one field, whose
     * path is empty. A list says how many entries it has, an object nothing: its own fields follow it.
     */
    public static function entryFields($entry): array
    {
        $fields = [];
        foreach ((is_array($entry) && !array_is_list($entry)) || is_object($entry) ? self::fieldPaths($entry) : [[]] as $path) {
            $value = self::lookup($entry, $path);
            $field = ['path' => implode('', array_map(static fn(string $part): string => '/' . str_replace(['~', '/'], ['~0', '~1'], $part), $path))];
            if (is_array($value) && array_is_list($value)) {
                $field += ['kind' => 'array', 'count' => count($value)];
            } elseif (is_array($value) || is_object($value)) {
                $field += ['kind' => 'object'];
            } else {
                $text = is_string($value) || $value === null ? $value : json_encode($value, JSON_PRESERVE_ZERO_FRACTION);
                $field += [
                    'kind' => match (true) { $value === null => 'null', is_bool($value) => 'boolean', is_string($value) => 'string', default => 'number' },
                    'value' => $text === null ? null : mb_substr($text, 0, QS_REPEAT_SHOWN_VALUE),
                ];
                if ($text !== null && mb_strlen($text) > QS_REPEAT_SHOWN_VALUE) {
                    $field['cut'] = true;
                }
            }
            $fields[] = $field;
        }
        return $fields;
    }

    /** What a repeat reads, a list or not, for whoever must say why nothing of it is drawn. */
    public function collection(array $repeat)
    {
        [$kind, $name, $parts] = qs_repeat_reference($repeat['from'], true);
        $source = $kind === 'resolved' ? ($this->resolved[$name] ?? null) : ($this->rows[$name][1] ?? null);
        return self::lookup($source, $parts);
    }

    /**
     * The name a source exposes a list by, which is how an unavailable one is told. A reference by the source's number
     * (resolved:r0/items) holds that name one part further, in the group of the page's own namespace (qs_resolver_namespace()).
     */
    private function exposedName(string $name, array $parts): string
    {
        $numbered = $name === 'r' . (int) substr($name, 1) && is_array($this->resolved[$name] ?? null);
        return $numbered && array_key_exists($parts[0] ?? '', $this->resolved[$name]) ? $parts[0] : $name;
    }

    public function entries(array $repeat, string $node): iterable
    {
        if ($this->sample) {
            yield [($repeat['key'] ?? '0'), null, 1];
            return;
        }
        [$kind, $name, $parts] = qs_repeat_reference($repeat['from'], true);
        $name = $this->exposedName($name, $parts);
        if ($kind === 'resolved' && array_key_exists($name, $this->unavailable)) {
            // Null is a resolver that asked to draw nothing (onMiss: render-empty): nothing to report.
            if ($this->unavailable[$name] !== null) {
                $this->warn($node, $repeat['from']);
            }
            return;
        }
        $collection = $this->collection($repeat);
        if (!is_array($collection) && !is_object($collection)) {
            $this->warn($node, $repeat['from']);
            return;
        }
        if (isset($repeat['key'])) {
            $key = $repeat['key'];
            $map = (array) $collection;
            if (array_key_exists($key, $map)) {
                yield [$key, $map[$key], 1];
            } else {
                $this->warn($node, $repeat['from']);
            }
            return;
        }
        $position = 0;
        foreach ($collection as $key => $value) {
            yield [(string) $key, $value, ++$position];
        }
    }

    /**
     * Draw one notice per failed resolver, where its first repeat that can show one would have appeared: in the
     * repeated element's own tag, or as text in its place when that element shows no text of its own.
     */
    public function notice(array $repeat, string $tag, ?string $lang): string
    {
        [$kind, $name, $parts] = qs_repeat_reference($repeat['from'], true);
        $resolver = $this->unavailable[$this->exposedName($name, $parts)] ?? null;
        if ($this->sample || $kind !== 'resolved' || $resolver === null || isset($this->noticed[$resolver])) {
            return '';
        }
        require_once __DIR__ . '/../classes/TagRegistry.php';
        if (!TagRegistry::isRenderable($tag) || in_array(strtolower($tag), self::NO_NOTICE_TAGS, true)) {
            return '';
        }
        $this->noticed[$resolver] = true;
        require_once __DIR__ . '/runtimeHandoff.php';
        $words = qs_visitor_words(qs_resolve_project_language($lang));
        $word = $words['repeatUnavailable'] ?? qs_visitor_words('en')['repeatUnavailable'] ?? '';
        $text = htmlspecialchars($word, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $tag = strtolower($tag);
        if (TagRegistry::isVoidElement($tag) || in_array($tag, self::HIDDEN_TEXT_TAGS, true)) {
            return $text;
        }
        if ($tag === 'optgroup') {
            return '<optgroup label="' . $text . '"></optgroup>';
        }
        $text = match ($tag) {
            'tr' => '<td>' . $text . '</td>',
            'thead', 'tbody', 'tfoot' => '<tr><td>' . $text . '</td></tr>',
            'table' => '<tbody><tr><td>' . $text . '</td></tr></tbody>',
            'ul', 'ol', 'menu' => '<li>' . $text . '</li>',
            'dl' => '<dt>' . $text . '</dt><dd></dd>',
            'select' => '<option>' . $text . '</option>',
            default => $text,
        };
        return '<' . $tag . '>' . $text . '</' . $tag . '>';
    }

    public function push(string $alias, array $row): void
    {
        if (++$this->entries > QS_REPEAT_MAX_ENTRIES && !$this->sample) {
            $this->refuse('entries', QS_REPEAT_MAX_ENTRIES, $this->entries);
        }
        $this->rows[$alias] = $row;
    }

    public function pop(string $alias): void
    {
        unset($this->rows[$alias]);
    }

    public function countHtml(string $html): string
    {
        if ($this->rows !== []) {
            $this->bytes += strlen($html);
            if ($this->bytes > QS_REPEAT_MAX_HTML_BYTES && !$this->sample) {
                $this->refuse('HTML bytes', QS_REPEAT_MAX_HTML_BYTES, $this->bytes);
            }
        }
        return $html;
    }

    public function append(string &$content, string $html): void
    {
        $content .= $this->countHtml($html);
    }

    public function sendHeader(): void
    {
        // A project error page can itself repeat. Keep the counts that caused the refusal.
        foreach (headers_list() as $header) {
            if (str_starts_with($header, 'X-QS-Repeat:')) {
                return;
            }
        }
        if (!headers_sent()) {
            header('X-QS-Repeat: entries=' . $this->entries . '/' . QS_REPEAT_MAX_ENTRIES
                . '; bytes=' . $this->bytes . '/' . QS_REPEAT_MAX_HTML_BYTES);
        }
    }

    private function refuse(string $limit, int $max, int $count): never
    {
        $this->sendHeader();
        error_log("[repeat] {$this->page}: {$limit} limit {$max} exceeded ({$count})");
        throw new QsRepeatLimit();
    }

    public function enumIndex(string $reference, array $indices, int $default, string $node, string $name): int
    {
        if ($this->labelOnly()) {
            return $default;
        }
        $key = $this->scalar($reference, $node, false);
        if ($key !== null && isset($indices[$key])) {
            return $indices[$key];
        }
        if (!$this->enumWarned) {
            error_log("[repeat] {$this->page} node {$node}: unknown choice for enum '{$name}', using its default");
            $this->enumWarned = true;
        }
        return $default;
    }

    public function scalar(string $reference, string $node, bool $warn = true): ?string
    {
        $parsed = qs_repeat_reference($reference, false);
        if ($this->labelOnly()) {
            return $parsed === null ? '' : ($parsed[2] === [] ? $parsed[0] : end($parsed[2]));
        }
        if ($parsed === null || !isset($this->rows[$parsed[1]])) {
            return null;
        }
        [$kind, $name, $parts] = $parsed;
        [$key, $value, $position] = $this->rows[$name];
        if ($kind === 'key') {
            return $key;
        }
        if ($kind === 'position') {
            return (string) $position;
        }
        $value = self::lookup($value, $parts);
        if (is_array($value) || is_object($value)) {
            if ($warn) {
                $this->warn($node, $reference);
            }
            return null;
        }
        return is_string($value) ? $value : ($value === null ? null : json_encode($value, JSON_PRESERVE_ZERO_FRACTION));
    }

    private static function lookup($value, array $parts)
    {
        foreach ($parts as $part) {
            $map = is_object($value) ? (array) $value : $value;
            if (!is_array($map) || !array_key_exists($part, $map)) {
                return null;
            }
            $value = $map[$part];
        }
        return $value;
    }

    /** One line a page, with the author's own words and never a value. */
    public function warn(string $node, string $path): void
    {
        if (!$this->warned) {
            error_log("[repeat] {$this->page} node {$node}: cannot draw {$path}");
            $this->warned = true;
        }
    }
}

function qs_repeat_enum_class(string $name, string $value): string
{
    return $value === '' ? '' : ' ' . $name . '="' . htmlspecialchars($value, ENT_QUOTES | ENT_HTML5, 'UTF-8') . '"';
}

function qs_repeat_attribute(string $name, string $value, ?array $system, array $routeParams, ?array $resolved,
    callable $languageSwitch, callable $compose, QsRepeatContext $repeat, string $node): string
{
    $address = UrlPolicy::isUrlAttribute($name);
    $mode = '';
    if ($address) {
        if ($repeat->labelOnly()) {
            return '';
        }
        if (!qs_repeat_address_template($value)) {
            $repeat->warn($node, $value);
            return '';
        }
        $mode = preg_match('/^' . QS_ROW_TOKEN . '$/D', $value) ? 'whole' : 'piece';
    }
    $missing = false;
    $value = qs_fill_placeholders($value, $system, $routeParams, $resolved, $languageSwitch,
        static function (string $reference) use ($repeat, $node, $mode, &$missing): string {
            $scalar = $repeat->scalar($reference, $node);
            if ($scalar === null || ($mode !== '' && $scalar === '')
                || ($mode === 'piece' && ($scalar === '.' || $scalar === '..'))) {
                $missing = true;
                return '';
            }
            return $mode === 'piece' ? rawurlencode($scalar) : $scalar;
        });
    if ($address) {
        if ($missing || UrlPolicy::isRefused($value)) {
            return '';
        }
        $value = $compose(UrlPolicy::sanitize($value));
    }
    return ' ' . $name . '="' . htmlspecialchars($value, ENT_QUOTES | ENT_HTML5, 'UTF-8') . '"';
}
