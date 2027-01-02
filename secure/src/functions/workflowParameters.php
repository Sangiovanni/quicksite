<?php
/**
 * A workflow's parameters, checked before anything is made of them.
 *
 * The panel's form checks each field and draws the control that keeps a value of its kind; a request sent to the
 * address by hand, or kept in a browser from an older form, passed neither. WorkflowManager::getWorkflowPhases() calls
 * qs_workflow_parameters() before it walks a run, whoever asks it and for whichever phase, so a plan is only ever made
 * of values of their field's kind, that keep the rules the form shows, and of choices its list offers. A list read from the
 * project's data, narrowed by another field or not, is judged as a run starts: later the run has changed that data itself.
 *
 * THE RULES ARE THE FORM'S, WITH THE FORM'S SENTENCES. Each has its twin in the panel (core/template-picker.js:
 * validateParam(), isVisible(), helpAddressFits(); preview-ai-tools.js: _resolveOptionsFromData(), the lists): change the
 * two together.
 *
 * What a workflow hands its own sub-workflows is not a request and is not checked here.
 */


/** A run's parameters refused: every field at fault, each with a code and the sentence the form shows. */
final class WorkflowParameterException extends DomainException
{
    /** @param list<array{field:string, code:string, message:string}> $errors */
    public function __construct(string $message, public readonly array $errors)
    {
        parent::__construct($message, 400);
    }
}

/** A field's condition this reader cannot read. */
final class WorkflowConditionException extends DomainException {}

/**
 * The parameters a run of this workflow is planned from, or a refusal thrown (WorkflowParameterException).
 *
 * In order: a name the workflow does not declare is dropped; a parameter left out takes its default, a box or a choice
 * left empty being one left out, so a box is true or false from here on; each value must be of its field's kind; then,
 * for a field that shows (qs_workflow_field_shows()), the list its choices are read from (qs_workflow_offered()) and the
 * rules of its `validation`. A field that does not show keeps
 * its value, as the form sends it, but for a text that holds the marks of a file's own placeholder: nobody is asked for
 * it, so it is left empty.
 *
 * @param array    $workflow     the workflow a person chose, as loadWorkflow() gives it
 * @param array    $params       what was sent
 * @param callable $readDefaults gives the workflow's parameters again, each default that reads the project's data
 *                               resolved; asked only when one is needed
 * @param callable|null $readData gives the project's data the workflow asks for, by requirement; asked only when a list
 *                               is read from it. Null once the run has changed the project: no such list is judged then
 * @return array the parameters, by id
 */
function qs_workflow_parameters(array $workflow, array $params, callable $readDefaults, ?callable $readData = null): array
{
    $declared = [];
    foreach (is_array($workflow['parameters'] ?? null) ? $workflow['parameters'] : [] as $param) {
        if (is_array($param) && is_string($param['id'] ?? null)) {
            $declared[$param['id']] = $param;
        }
    }
    $values = array_intersect_key($params, $declared);
    foreach ($values as $id => $value) {
        if (!qs_workflow_value_is_empty($value)) {
            continue;
        }
        if (qs_workflow_empty_is_left_out($declared[$id])) {
            unset($values[$id]);
        } else {
            $values[$id] = qs_workflow_empty_value($declared[$id]);
        }
    }

    $resolved = null;
    foreach ($declared as $id => $param) {
        if (array_key_exists($id, $values)) {
            continue;
        }
        $type = $param['type'] ?? null;
        $default = $param['default'] ?? null;
        if (is_string($default) && strpos($default, '{{') !== false) {
            $resolved ??= array_column(array_filter($readDefaults(), 'is_array'), null, 'id');
            $default = $resolved[$id]['default'] ?? null;
        }
        if ($type === 'checkbox') {
            $values[$id] = $default === true;
        } elseif (array_key_exists('default', $param)) {
            $values[$id] = $type === 'tag-select' && is_string($default) && $default !== '' ? [$default]
                : (qs_workflow_value_is_empty($default) ? qs_workflow_empty_value($param) : $default);
        }
    }

    // What the form holds for a field nobody gave a value: what a condition reads there.
    $seen = $values;
    $chosen = [];
    foreach ($declared as $id => $param) {
        $seen[$id] ??= qs_workflow_empty_value($param);
        if (($param['type'] ?? null) === 'template') {
            $chosen[$id] = qs_workflow_chosen_template($param, $seen[$id]);
        }
    }

    $shown = [];
    foreach ($declared as $id => $param) {
        $shown[$id] = qs_workflow_field_shows($param['condition'] ?? null, $seen, $chosen);
    }
    // A field that holds no value of its kind is refused by itself, and narrows no other field's list.
    $right = array_filter($declared, static fn(array $param, string $id): bool => $shown[$id] && qs_workflow_value_is_of_its_kind($param, $seen[$id]), ARRAY_FILTER_USE_BOTH);
    $errors = [];
    $data = null;
    foreach ($declared as $id => $param) {
        $value = $seen[$id];
        $shows = $shown[$id];
        $isGiven = !qs_workflow_value_is_empty($value);
        if ($isGiven && $shows && $readData !== null && isset($param['optionsFrom']) && qs_workflow_value_is_of_its_kind($param, $value)) {
            $data ??= $readData();
            $resolved ??= array_column(array_filter($readDefaults(), 'is_array'), null, 'id');
            // What the project holds now is a choice too, listed or not: a default is not one a person can be blamed for.
            $offered = qs_workflow_offered($param, $data, (array) ($resolved[$id]['default'] ?? []), array_intersect_key($seen, $right), $chosen);
            if ($offered !== null && array_diff((array) $value, $offered) !== []) {
                $errors[$id] = [['code' => 'type']];
                continue;
            }
        }
        if ($isGiven && !qs_workflow_value_is_of_its_kind($param, $value)) {
            $errors[$id] = [['code' => 'type']];
        } elseif ($shows) {
            $broken = qs_workflow_value_errors($param, $value);
            if ($broken !== []) {
                $errors[$id] = $broken;
            }
        } elseif (qs_workflow_holds_marks($value)) {
            $values[$id] = qs_workflow_empty_value($param);
        }
    }
    if ($errors !== []) {
        throw qs_workflow_parameters_refusal($workflow, $errors);
    }
    return $values;
}

/** Empty, as the form reads it: nothing, an empty text, an empty list. Not a space, not false, not 0. */
function qs_workflow_value_is_empty($value): bool
{
    return $value === null || $value === '' || $value === [];
}

/** Whether a field sent empty is one left out: a box, which is ticked or not, and a choice whose list holds no empty one. */
function qs_workflow_empty_is_left_out(array $param): bool
{
    if (($param['type'] ?? null) !== 'select') {
        return ($param['type'] ?? null) === 'checkbox';
    }
    $listed = array_merge(is_array($param['options'] ?? null) ? $param['options'] : [],
        is_array($param['optionsFrom']['prepend'] ?? null) ? $param['optionsFrom']['prepend'] : []);
    return !in_array('', array_column(array_filter($listed, 'is_array'), 'value'), true);
}

/** What the form's control holds when it is given nothing. */
function qs_workflow_empty_value(array $param)
{
    return match ($param['type'] ?? null) {
        'checkbox' => false,
        'tag-select' => [],
        'selector' => null,
        default => '',
    };
}

/** The entry of the template a `template` field's value names, among those the field was given, or null. */
function qs_workflow_chosen_template(array $param, $value): ?array
{
    foreach (is_array($param['templates'] ?? null) ? $param['templates'] : [] as $template) {
        if (is_array($template) && is_string($value) && ($template['id'] ?? null) === $value) {
            return $template;
        }
    }
    return null;
}

/**
 * The choices a field's list read from the project's data offers (`optionsFrom`), or null when that data was not given: the
 * list is then not judged, and the commands of the run read the project as it is.
 *
 * As the form makes it: the requirement's answer (a list, each item its value or the item's `value` part; or a map, each key
 * a value), then `prepend` and the second requirement `also`; narrowed to what each field of `filterFrom` holds, and less
 * what `excludeFrom` holds. A field that is hidden or empty narrows nothing, and a field of templates stands for the
 * languages of the one picked.
 *
 * @param array $data    the project's data, by requirement
 * @param array $default the field's own default, resolved: choices too, before the other fields narrow them
 * @param array $seen    what each field that shows holds, by id
 * @param array $chosen  for each field of templates, the entry picked
 * @return list<string>|null
 */
function qs_workflow_offered(array $param, array $data, array $default, array $seen, array $chosen): ?array
{
    $from = is_array($param['optionsFrom']) ? $param['optionsFrom'] : ['data' => $param['optionsFrom']];
    $values = static function ($given) use ($from): ?array {
        if (!is_array($given) || isset($given['_error'])) {
            return null;
        }
        return array_is_list($given)
            ? array_map(static fn($item) => is_array($item) ? ($item[$from['value'] ?? ''] ?? null) : $item, $given)
            : array_keys($given);
    };
    $listed = is_string($from['data'] ?? null) ? $values($data[$from['data']] ?? null) : null;
    if ($listed === null) {
        return null;
    }
    $prepended = array_column(array_filter(is_array($from['prepend'] ?? null) ? $from['prepend'] : [], 'is_array'), 'value');
    $also = is_string($from['also'] ?? null) ? $values($data[$from['also']] ?? null) : null;
    $offered = array_map('strval', array_filter([...$prepended, ...$listed, ...($also ?? []), ...array_values($default)], 'is_scalar'));
    $held = static function (string $id) use ($seen, $chosen): array {
        return array_filter(isset($seen[$id]) ? (array) (isset($chosen[$id]) ? ($chosen[$id]['languages'] ?? []) : $seen[$id]) : [], 'is_scalar');
    };
    foreach ((array) ($from['filterFrom'] ?? []) as $id) {
        $offered = $held($id) === [] || $held($id) === [''] ? $offered : array_intersect($offered, $held($id));
    }
    foreach ((array) ($from['excludeFrom'] ?? []) as $id) {
        $offered = array_diff($offered, $held($id));
    }
    return array_values($offered);
}

/**
 * Whether a value that is not empty is of the kind its field's control gives. A choice is one of the choices the file
 * itself lists, and of several each is there once; a list read from the project's data is qs_workflow_offered()'s.
 */
function qs_workflow_value_is_of_its_kind(array $param, $value): bool
{
    $listed = [];
    foreach (is_array($param['options'] ?? null) ? $param['options'] : [] as $option) {
        if (is_array($option) && isset($option['value'])) {
            $listed[] = $option['value'];
        }
    }
    if ($listed !== []) {
        // A default the file gives is a choice of the file's, listed or not.
        array_push($listed, ...(is_array($param['default'] ?? null) ? array_values($param['default']) : [$param['default'] ?? null]));
    }
    $isChoice = static fn($one): bool => is_string($one) && ($listed === [] || in_array($one, $listed, true));
    switch ($param['type'] ?? null) {
        case 'checkbox':
            return is_bool($value);
        case 'select':
            return $isChoice($value);
        case 'tag-select':
            return is_array($value) && array_is_list($value) && array_filter($value, $isChoice) === $value
                && array_unique($value) === $value;
        case 'template':
            // Its `options` are the kinds the templates are grouped by; its choices are its `templates`.
            return qs_workflow_chosen_template($param, $value) !== null;
        case 'number':
            return is_int($value) || is_float($value) || (is_string($value) && qs_workflow_number_of($value) !== null);
        case 'selector':
            return is_array($value) && array_diff_key($value, ['tag' => 1, 'classes' => 1, 'struct' => 1, 'node' => 1]) === []
                && array_filter($value, static fn($part): bool => !is_string($part)
                    && !(is_array($part) && array_is_list($part) && array_filter($part, 'is_string') === $part)) === [];
        case 'hidden':
            return is_scalar($value) || $value === ($param['default'] ?? null);
        default:
            return is_string($value);
    }
}

/**
 * What the rules of a field's `validation` say of a value, in the form's order: [] when nothing is wrong. Each rule
 * reads the value's own kind, whatever the field's; an empty value breaks `required` alone.
 *
 * @return list<array{code:string, n?:int|float}>
 */
function qs_workflow_value_errors(array $param, $value): array
{
    if (qs_workflow_value_is_empty($value)) {
        return empty($param['required']) ? [] : [['code' => 'required']];
    }
    $rules = is_array($param['validation'] ?? null) ? $param['validation'] : [];
    $errors = [];
    if (is_array($value) && array_is_list($value)) {
        if (isset($rules['minItems']) && count($value) < $rules['minItems']) {
            $errors[] = ['code' => 'minItems', 'n' => $rules['minItems']];
        }
        if (isset($rules['maxItems']) && count($value) > $rules['maxItems']) {
            $errors[] = ['code' => 'maxItems', 'n' => $rules['maxItems']];
        }
    }
    if (is_string($value)) {
        $length = qs_workflow_text_length($value);
        if (isset($rules['minLength']) && $length < $rules['minLength']) {
            $errors[] = ['code' => 'minLength', 'n' => $rules['minLength']];
        }
        if (isset($rules['maxLength']) && $length > $rules['maxLength']) {
            $errors[] = ['code' => 'maxLength', 'n' => $rules['maxLength']];
        }
        // The address the site's server calls, as it is written: one sentence says it all.
        if (($param['id'] ?? null) === 'helpAddress'
            && ($value !== trim($value) || WorkflowManager::templateHelpManagementBase($value) === null)) {
            return [['code' => 'pattern']];
        }
        if (!empty($rules['pattern']) && is_string($rules['pattern']) && !qs_workflow_matches($rules['pattern'], $value)) {
            $errors[] = ['code' => 'pattern'];
        }
    }
    $number = is_int($value) || is_float($value) ? (float) $value : (is_string($value) ? qs_workflow_number_of($value) : null);
    if ($number !== null) {
        if (isset($rules['min']) && $number < $rules['min']) {
            $errors[] = ['code' => 'min', 'n' => $rules['min']];
        }
        if (isset($rules['max']) && $number > $rules['max']) {
            $errors[] = ['code' => 'max', 'n' => $rules['max']];
        }
    }
    if (qs_workflow_holds_marks($value)) {
        $errors[] = ['code' => 'marks'];
    }
    return $errors;
}

/** Whether a value holds, in any of its texts, the two marks that open a placeholder of a workflow's own file: it would be read as one. */
function qs_workflow_holds_marks($value): bool
{
    if (is_array($value)) {
        foreach ($value as $part) {
            if (qs_workflow_holds_marks($part)) {
                return true;
            }
        }
        return false;
    }
    return is_string($value) && strpos($value, '{{') !== false;
}

/** A text's length as the browser counts it: in UTF-16 units, so a character outside the first plane (an emoji) is two. */
function qs_workflow_text_length(string $text): int
{
    return (int) preg_match_all('/[\x00-\x7F\xC0-\xFF]/', $text) + (int) preg_match_all('/[\xF0-\xFF]/', $text);
}

/** The number a text reads as, by the browser's Number(), or null when it reads as none. */
function qs_workflow_number_of(string $text): ?float
{
    $text = (string) preg_replace('/^[\s\x{FEFF}]+|[\s\x{FEFF}]+$/uD', '', $text);
    if ($text === '') {
        return 0.0;
    }
    if (preg_match('/^[+-]?(?:[0-9]+\.?[0-9]*|\.[0-9]+)(?:[eE][+-]?[0-9]+)?$/D', $text) === 1) {
        return (float) $text;
    }
    if (preg_match('/^([+-]?)Infinity$/D', $text, $m) === 1) {
        return $m[1] === '-' ? -INF : INF;
    }
    foreach (['x' => ['0-9a-fA-F', 16], 'o' => ['0-7', 8], 'b' => ['01', 2]] as $mark => [$digits, $base]) {
        if (preg_match("/^0{$mark}([{$digits}]+)$/iD", $text, $m) === 1) {
            return (float) base_convert($m[1], $base, 10);
        }
    }
    return null;
}

/**
 * Whether the whole value matches a file's pattern. One that cannot be read is no rule, and the error log says so. A value
 * the matching gives up on (a limit of PHP's reached) does not match: only a value that was judged is taken.
 */
function qs_workflow_matches(string $pattern, string $value): bool
{
    // The delimiter is a character no pattern holds.
    $whole = "\x01^(?:{$pattern})$\x01uD";
    if (@preg_match($whole, '') === false) {
        error_log('[workflowParameters] a pattern that cannot be read: ' . $pattern);
        return true;
    }
    return @preg_match($whole, $value) === 1;
}

/** The refusal: a sentence that names each field at fault by its label, and the list of them by id. */
function qs_workflow_parameters_refusal(array $workflow, array $errors): WorkflowParameterException
{
    require_once SECURE_FOLDER_PATH . '/admin/functions/AdminTranslation.php';
    WorkflowManager::resolveLabelsInPlace($workflow);
    $list = [];
    $sentences = [];
    foreach ($workflow['parameters'] as $param) {
        $id = is_array($param) ? ($param['id'] ?? null) : null;
        if (!is_string($id) || !isset($errors[$id])) {
            continue;
        }
        $said = [];
        foreach ($errors[$id] as $error) {
            $said[] = $message = qs_workflow_error_words($error, $param);
            $list[] = ['field' => $id, 'code' => $error['code'], 'message' => $message];
        }
        $label = is_string($param['label'] ?? null) && $param['label'] !== '' ? $param['label'] : $id;
        $sentences[] = $label . ': ' . implode(' · ', $said);
        unset($errors[$id]);
    }
    return new WorkflowParameterException(implode(' · ', $sentences), $list);
}

/** An error's sentence, in the panel's language: the form's own word. */
function qs_workflow_error_words(array $error, array $param): string
{
    $n = static fn(): array => ['n' => qs_workflow_number_words($error['n'])];
    $sentence = $param['validation']['patternMessage'] ?? null;
    return match ($error['code']) {
        'required' => __admin('preview.aiToolsValidationRequired'),
        'minItems' => __admin('preview.aiToolsValidationMinItems', $n()),
        'maxItems' => __admin('preview.aiToolsValidationMaxItems', $n()),
        'minLength' => __adminCount('preview.workflowsValidationMinLength', $error['n']),
        'maxLength' => __adminCount('preview.workflowsValidationMaxLength', $error['n']),
        'min' => __admin('preview.aiToolsValidationMin', $n()),
        'max' => __admin('preview.aiToolsValidationMax', $n()),
        'marks' => __admin('preview.aiToolsValidationMarks'),
        'type' => __admin('preview.aiToolsValidationType'),
        default => is_string($sentence) && $sentence !== '' ? $sentence : __admin('preview.aiToolsValidationPattern'),
    };
}

/** A bound as the panel's language writes it, every decimal shown, when the intl extension is there to say it (else as PHP does). */
function qs_workflow_number_words(int|float $n): string
{
    if (class_exists('NumberFormatter')) {
        $format = new NumberFormatter(AdminTranslation::getInstance()->getCurrentLanguage(), NumberFormatter::DECIMAL);
        $format->setAttribute(NumberFormatter::MAX_FRACTION_DIGITS, 20);
        $words = $format->format($n);
        if (is_string($words)) {
            return $words;
        }
    }
    return (string) $n;
}

// ------------------------------------------------------------------
// How the parts of a condition are joined
// ------------------------------------------------------------------

/**
 * How the parts of a condition are joined: THE ONE READER of `||`, `&&`, parentheses and `!` before one, for a field's
 * condition (WorkflowCondition) and for each that WorkflowManager reads (qs_condition_holds()). As a browser reads them:
 * `&&` binds tighter than `||`; `a || b` is worth a when a holds, else b; `a && b` is worth a when a does not hold, else b.
 *
 * What joins nothing (a comparison, a name, its own `!`) is one part, given to $one by its place in the text, since what one
 * part says is each kind of condition's own. A part the others leave no say to is given too, with false: to be looked at, if
 * it has to be one that can be read, and never evaluated.
 *
 * A text in quotes and a {{path}} are one piece, whatever they hold. A quote, a brace or a parenthesis that nothing closes
 * opens nothing: an apostrophe in a word is a letter.
 *
 * THE CONDITION IS WALKED ONCE, when it is given: the time grows with its length, whatever it is made of.
 */
final class ConditionParts
{
    /** @var array<int, int> Where each parenthesis that is closed closes */
    private array $closes = [];

    /** @var array<int, array<string, list<int>>> The signs, by the place of the parenthesis they stand in (-1: none), then by sign */
    private array $signs = [];

    /**
     * @param Closure(int, int, bool): mixed $one    what the part between two places is worth
     * @param Closure(mixed): bool           $isTrue whether a worth holds
     */
    public function __construct(private string $text, private Closure $one, private Closure $isTrue)
    {
        $seen = [];
        $open = [];
        $braces = true;
        for ($at = 0, $length = strlen($text); ($at += strcspn($text, '"\'{()&|', $at)) < $length;) {
            $sign = $text[$at];
            $two = substr($text, $at, 2);
            $end = false;
            if ($sign === '"' || $sign === "'") {
                $end = strpos($text, $sign, $at + 1);
            } elseif ($two === '{{' && $braces) {
                // Once nothing closes one, nothing closes any after it: not looked for again.
                $end = strpos($text, '}}', $at + 2);
                $braces = $end !== false;
                $end = $braces ? $end + 1 : false;
            } elseif ($sign === '(') {
                $open[] = $at;
                $seen[] = [$at, '('];
            } elseif ($sign === ')' && $open !== []) {
                $this->closes[array_pop($open)] = $at;
                $seen[] = [$at, ')'];
            } elseif ($two === '&&' || $two === '||') {
                $seen[] = [$at, $two];
                $end = $at + 1;
            }
            $at = ($end === false ? $at : $end) + 1;
        }
        $in = [-1];
        foreach ($seen as [$at, $sign]) {
            if ($sign === ')') {
                array_pop($in);
            } elseif ($sign !== '(') {
                $this->signs[end($in)][$sign][] = $at;
            } elseif (isset($this->closes[$at])) {
                $in[] = $at;
            }
        }
    }

    /** Where the parenthesis at a place closes, or null. */
    public function closeOf(int $open): ?int
    {
        return $this->closes[$open] ?? null;
    }

    /** What the whole condition is worth, or what stands in the closed parenthesis at $open. */
    public function worth(int $open = -1, bool $read = true): mixed
    {
        $from = $open + 1;
        $ands = $this->signs[$open]['&&'] ?? [];
        $next = 0;
        $either = null;
        foreach ([...($this->signs[$open]['||'] ?? []), $this->closes[$open] ?? strlen($this->text)] as $i => $end) {
            $asked = $read && ($i === 0 || !($this->isTrue)($either));
            $both = null;
            $first = true;
            do {
                $stop = isset($ands[$next]) && $ands[$next] < $end ? $ands[$next++] : $end;
                $askedToo = $asked && ($first || ($this->isTrue)($both));
                $worth = $this->part($from, $stop, $askedToo);
                $both = $askedToo ? $worth : $both;
                $first = false;
                $from = $stop + 2;
            } while ($stop < $end);
            $either = $asked ? $both : $either;
        }
        return $either;
    }

    /** What stands between two signs: a parenthesis, with any `!` before it, or one part. */
    private function part(int $from, int $to, bool $read): mixed
    {
        $space = " \t\n\r\0\x0B";
        $from += strspn($this->text, $space, $from, $to - $from);
        while ($to > $from && strpos($space, $this->text[$to - 1]) !== false) {
            $to--;
        }
        $at = $from + strspn($this->text, "!$space", $from, $to - $from);
        if ($at >= $to || ($this->closes[$at] ?? null) !== $to - 1) {
            return ($this->one)($from, $to, $read);
        }
        $worth = $this->worth($at, $read);
        $turned = substr_count($this->text, '!', $from, $at - $from);
        return $turned === 0 || !$read ? $worth : ($this->isTrue)($worth) === ($turned % 2 === 0);
    }
}

/** Whether a condition holds, $single saying it of one part. */
function qs_condition_holds(string $condition, callable $single): bool
{
    return (new ConditionParts($condition, static fn(int $from, int $to, bool $read): bool => $read && $single(substr($condition, $from, $to - $from)), static fn(bool $holds): bool => $holds))->worth();
}

// ------------------------------------------------------------------
// A field's condition
// ------------------------------------------------------------------

/**
 * Whether a field shows: its condition, read on the values and the templates chosen. No condition shows it, and so does
 * one this reader cannot read, whose field is then checked: the form's own rule (isVisible(), which runs the condition
 * as JavaScript).
 *
 * WHAT IT READS is what the shipped workflows write: `&&`, `||`, `!`, parentheses (ConditionParts); `===`, `!==`, `<`, `>`, `<=`, `>=`;
 * texts, numbers, true, false, null; a parameter by its id or as `param.<id>`; `chosen.<id>`, the template picked in that
 * field, or null; and, after a dot, a part of an object, `length`, `indexOf(…)`. A part of nothing is an error, as it is
 * in the browser.
 *
 * @param array<string, mixed>      $values every declared parameter's value
 * @param array<string, array|null> $chosen for each field of templates, the entry picked
 */
function qs_workflow_field_shows($condition, array $values, array $chosen): bool
{
    if (!is_string($condition) || $condition === '') {
        return true;
    }
    try {
        return (new WorkflowCondition($condition, ['param' => $values, 'chosen' => $chosen] + $values))->holds();
    } catch (WorkflowConditionException $e) {
        error_log('[workflowParameters] a condition that cannot be read shows its field: ' . $condition . ' (' . $e->getMessage() . ')');
        return true;
    }
}

/**
 * The reader of a field's condition: qs_workflow_field_shows() says what it reads. ConditionParts joins its parts, and those
 * of a parenthesis inside one; each part is read here, over the tokens of the whole. A part that is passed over ($read false)
 * has to be one that can be read, and a part of nothing there is no error.
 */
final class WorkflowCondition
{
    /** @var list<array{0:string, 1:string|float}> */
    private array $tokens = [];

    /** @var array<int, int> The token that starts at a place */
    private array $startingAt = [];

    /** @var list<int> Where each token starts */
    private array $starts = [];

    private int $at = 0;

    private ConditionParts $parts;

    /** What a browser calls undefined: a part an object does not hold. */
    private object $nothing;

    /** @param array<string, mixed> $names what a name stands for */
    public function __construct(private string $text, private array $names)
    {
        $this->nothing = new stdClass();
        $pattern = '/\G\s*(?:(?<text>\'[^\'\\\\]*\'|"[^"\\\\]*")|(?<number>[0-9]+(?:\.[0-9]+)?)|(?<name>[A-Za-z_$][A-Za-z0-9_$]*)'
            . '|(?<sign>===|!==|<=|>=|&&|\|\||[!<>().,-]))/';
        $at = 0;
        while (preg_match($pattern, $text, $m, PREG_UNMATCHED_AS_NULL, $at) === 1) {
            $at += strlen($m[0]);
            $start = $at - strlen($m['text'] ?? $m['number'] ?? $m['name'] ?? $m['sign']);
            $this->startingAt[$start] = count($this->tokens);
            $this->starts[] = $start;
            $this->tokens[] = $m['text'] !== null ? ['text', substr($m['text'], 1, -1)]
                : ($m['number'] !== null ? ['number', (float) $m['number']]
                    : ($m['name'] !== null ? ['name', $m['name']] : ['sign', $m['sign']]));
        }
        if (trim(substr($text, $at)) !== '') {
            throw new WorkflowConditionException('a sign it does not know');
        }
        $this->parts = new ConditionParts($text, $this->alone(...), $this->isTrue(...));
    }

    public function holds(): bool
    {
        return $this->isTrue($this->parts->worth());
    }

    /** What one part is worth, by the places it stands between. */
    private function alone(int $from, int $to, bool $read)
    {
        $from += strspn($this->text, " \t\n\r\v\f", $from, $to - $from);
        if ($from >= $to) {
            throw new WorkflowConditionException('it ends too soon');
        }
        $this->at = $this->startingAt[$from];
        $value = $this->compared($read);
        if (($this->starts[$this->at] ?? $to) < $to) {
            throw new WorkflowConditionException('more than one expression');
        }
        return $value;
    }

    /** What stands in the parenthesis just read: a condition of its own. */
    private function inside(bool $read)
    {
        $open = $this->starts[$this->at - 1];
        $close = $this->parts->closeOf($open) ?? throw new WorkflowConditionException('it misses a )');
        $value = $this->parts->worth($open, $read);
        $this->at = $this->startingAt[$close] + 1;
        return $value;
    }

    private function compared(bool $read)
    {
        $value = $this->denied($read);
        foreach (['===', '!==', '<=', '>=', '<', '>'] as $sign) {
            if ($this->take($sign)) {
                $other = $this->denied($read);
                if (!$read) {
                    return null;
                }
                if ($sign === '===' || $sign === '!==') {
                    return $this->isSame($value, $other) === ($sign === '===');
                }
                // Two numbers alone: any other pair a browser would convert, which no shipped condition asks.
                if ($value === $this->nothing || $other === $this->nothing) {
                    return false;
                }
                if (!is_float($value) && !is_int($value) || !is_float($other) && !is_int($other)) {
                    throw new WorkflowConditionException('a comparison of what are no numbers');
                }
                return match ($sign) {
                    '<' => $value < $other,
                    '>' => $value > $other,
                    '<=' => $value <= $other,
                    '>=' => $value >= $other,
                };
            }
        }
        return $value;
    }

    private function denied(bool $read)
    {
        if ($this->take('!')) {
            $value = $this->denied($read);
            return $read ? !$this->isTrue($value) : null;
        }
        return $this->part($read);
    }

    /** One value, and what is read of it after each dot. */
    private function part(bool $read)
    {
        $token = $this->tokens[$this->at++] ?? throw new WorkflowConditionException('it ends too soon');
        if ($token[0] === 'sign' && $token[1] === '(') {
            $value = $this->inside($read);
        } elseif ($token[0] === 'sign' && $token[1] === '-') {
            $number = $this->tokens[$this->at++] ?? ['', ''];
            if ($number[0] !== 'number') {
                throw new WorkflowConditionException('a sign it does not know');
            }
            $value = -$number[1];
        } elseif ($token[0] === 'sign') {
            throw new WorkflowConditionException('a sign out of its place');
        } elseif ($token[0] !== 'name') {
            $value = $token[1];
        } elseif (in_array($token[1], ['true', 'false', 'null'], true)) {
            $value = ['true' => true, 'false' => false, 'null' => null][$token[1]];
        } elseif (!$read) {
            $value = null;
        } elseif (array_key_exists($token[1], $this->names)) {
            $value = $this->names[$token[1]];
        } else {
            throw new WorkflowConditionException("no parameter is named {$token[1]}");
        }
        while ($this->take('.')) {
            $name = $this->tokens[$this->at++] ?? ['', ''];
            if ($name[0] !== 'name') {
                throw new WorkflowConditionException('a dot with no name after it');
            }
            $value = $this->read($value, $name[1], $read);
        }
        return $value;
    }

    private function read($value, string $name, bool $read)
    {
        $argument = null;
        if ($name === 'indexOf') {
            if (!$this->take('(')) {
                throw new WorkflowConditionException('it misses a (');
            }
            $argument = $this->inside($read);
        }
        if (!$read) {
            return null;
        }
        if ($value === null || $value === $this->nothing) {
            throw new WorkflowConditionException("{$name} of nothing");
        }
        if ($name === 'indexOf') {
            if (is_array($value) && array_is_list($value)) {
                foreach ($value as $index => $one) {
                    if ($this->isSame($one, $argument)) {
                        return (float) $index;
                    }
                }
                return -1.0;
            }
            if (!is_string($value) || !is_string($argument)) {
                throw new WorkflowConditionException('indexOf of what is no list and no text');
            }
            $index = strpos($value, $argument);
            return $index === false ? -1.0 : (float) qs_workflow_text_length(substr($value, 0, $index));
        }
        if ($name === 'length' && is_string($value)) {
            return (float) qs_workflow_text_length($value);
        }
        if (is_array($value)) {
            // An empty object and an empty list are one thing once decoded: a length is read as the list's.
            return $name === 'length' && array_is_list($value) ? (float) count($value) : ($value[$name] ?? (array_key_exists($name, $value) ? null : $this->nothing));
        }
        return $this->nothing;
    }

    /** `===`: the same kind and the same value; a list is only ever the same as itself, so never here. */
    private function isSame($a, $b): bool
    {
        if ((is_int($a) || is_float($a)) && (is_int($b) || is_float($b))) {
            return (float) $a === (float) $b;
        }
        return !is_array($a) && $a === $b;
    }

    /** Whether a browser takes a value for true: nothing, false, 0 and an empty text are not; an empty list is. */
    private function isTrue($value): bool
    {
        return !($value === null || $value === $this->nothing || $value === false || $value === '' || $value === 0 || $value === 0.0
            || (is_float($value) && is_nan($value)));
    }

    private function take(string $sign): bool
    {
        $token = $this->tokens[$this->at] ?? ['', ''];
        if ($token[0] !== 'sign' || $token[1] !== $sign) {
            return false;
        }
        $this->at++;
        return true;
    }
}
