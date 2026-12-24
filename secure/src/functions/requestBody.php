<?php
/**
 * What a request's body says: the one reading of it, asked by a command's parameters (TrimParametersManagement), by the
 * commands that read their body themselves, by the command log and by the panel's own endpoint (public/admin/api/index.php).
 * The account door reads its own, by stricter rules (accountDoor.php).
 *
 * A body holds fields: a JSON object, or a form. An empty body, an empty list and `null` hold none, which is a request with
 * no parameter. ANYTHING ELSE CANNOT BE READ, and is a refusal rather than no parameter: a request cut on its way would
 * run its command on the defaults, where its body said a dry run.
 *
 *   not_json        text that is neither JSON nor a form, cut short for one, or a form whose parts cannot be found
 *   not_whole       a body shorter than its own length says, or a form of more fields than PHP reads (max_input_vars): a
 *                   form does not say by itself that a part of it is missing. Of a form in parts PHP keeps no copy, so one
 *                   cut inside a field cannot be told, and one of as many fields as PHP reads may have had more
 *   not_an_object   JSON that names nothing: a number, a text, a yes or a no, a list with something in it
 *   too_large       a body PHP threw away for its size (uploadLimits.php; the dispatcher answers it first, with the figures,
 *                   to whoever signed in)
 *
 * JSON is read whatever type the request gives it: a client that names none sends a form's (curl -d), and no form begins
 * with a brace, which a form's field name holds encoded. A form is read whatever the method, where PHP reads a POST's
 * alone; one in parts, whose reading is PHP's own, is read on a POST and refused on another.
 */

require_once __DIR__ . '/uploadLimits.php';

if (!function_exists('qs_request_body')) {
    /**
     * The fields of the request's body, and why it cannot be read (null: it was).
     *
     * @return array{fields: array<array-key, mixed>, refusal: null|'not_json'|'not_whole'|'not_an_object'|'too_large'}
     */
    function qs_request_body(): array
    {
        static $read = null;
        return $read ??= (static function (): array {
            $fields = static fn (array $values): array => ['fields' => $values, 'refusal' => null];
            $refused = static fn (string $why): array => ['fields' => [], 'refusal' => $why];
            if (qs_post_body_discarded() !== null) {
                return $refused('too_large');
            }
            $text = defined('REQUEST_BODY_RAW') ? REQUEST_BODY_RAW : (string) file_get_contents('php://input');
            $type = strtolower(trim(explode(';', (string) ($_SERVER['CONTENT_TYPE'] ?? ''))[0]));
            if (qs_request_body_in_part($text, $type)) {
                return $refused('not_whole');
            }
            // The mark some editors write before a text is no part of it.
            $text = trim(str_starts_with($text, "\xEF\xBB\xBF") ? substr($text, 3) : $text);
            $first = $text[0] ?? '';
            if ($_POST !== [] && $first !== '{' && $first !== '[') {
                return $fields($_POST);
            }
            if ($type === 'multipart/form-data') {
                return qs_request_form_unread() ? $refused('not_json') : $fields([]);
            }
            if ($text === '') {
                return $fields([]);
            }
            if ($type === 'application/x-www-form-urlencoded' && $first !== '{' && $first !== '[') {
                parse_str($text, $values);
                return $values === [] ? $refused('not_json') : $fields($values);
            }
            $data = json_decode($text, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                return $refused('not_json');
            }
            if ($data !== null && $data !== [] && $first !== '{') {
                return $refused('not_an_object');
            }
            return $fields($data ?? []);
        })();
    }

    /** Whether what PHP hands over is a part of the body that was sent: some of its bytes, or some of a form's fields. */
    function qs_request_body_in_part(string $text, string $type): bool
    {
        $most = (int) ini_get('max_input_vars');
        if ($type === 'multipart/form-data') {
            $fields = 0;
            array_walk_recursive($_POST, static function () use (&$fields): void { $fields++; });
            return $most > 0 && $fields >= $most;
        }
        if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > strlen($text)) {
            return true;
        }
        // JSON sent with a form's type is no form: PHP reads none of its fields, and it is read whole below.
        return $most > 0 && $type === 'application/x-www-form-urlencoded' && !str_starts_with(ltrim($text, "\xEF\xBB\xBF \t\r\n"), '{') && count(array_filter(explode('&', $text), strlen(...))) > $most;
    }

    /**
     * Whether a form in parts came in which PHP found none: its type names no boundary, or it is longer than a form with
     * no field. PHP keeps no copy of a POST's, so its length is all there is to judge it by.
     */
    function qs_request_form_unread(): bool
    {
        $length = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
        if ($length === 0 || $_POST !== [] || $_FILES !== []) {
            return false;
        }
        // A form with no field is its closing line alone: a line break, the boundary between two pairs of dashes, a line break.
        return preg_match('/boundary=("?)([^";,]+)\1/i', (string) ($_SERVER['CONTENT_TYPE'] ?? ''), $m) !== 1 || $length > strlen($m[2]) + 8;
    }

    /**
     * The body's fields, for a command. One that cannot be read is answered here, before the caller's rights, the write rate,
     * the command and its log: nothing runs, and nothing says it did.
     *
     * @return array<array-key, mixed>
     */
    function qs_request_body_fields(): array
    {
        ['fields' => $fields, 'refusal' => $why] = qs_request_body();
        if ($why === null) {
            return $fields;
        }
        require_once __DIR__ . '/../classes/ApiResponse.php';
        if ($why === 'too_large') {
            // No figure: the server's limits are not an anonymous caller's to read.
            ApiResponse::create(413, 'request.body_too_large')
                ->withMessage('The body is larger than this server accepts.')
                ->send();
        }
        ApiResponse::create(400, 'request.malformed_body')
            ->withMessage(match ($why) {
                'not_json' => 'The request\'s body could not be read, so the command did not run: it is neither whole JSON nor a form (one in parts is read on a POST alone).',
                'not_whole' => 'The request\'s body did not arrive whole, or has more fields than this server reads, so the command did not run.',
                default => 'The request\'s body is not a JSON object, so the command did not run: name each parameter in one, {"name": value}.',
            })
            ->withErrors([['field' => 'body', 'reason' => $why]])
            ->send();
    }
}
