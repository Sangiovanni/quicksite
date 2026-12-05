<?php
/**
 * The user interface, its optional part: operation(), which answers at the
 * account door whatever is about a person alone.
 */

declare(strict_types=1);

namespace QuickSite;

/**
 * What an implementation of the user interface may answer at the account door: operation(), handed each name of the operations it offers, such as signing in, and any other a client sends.
 *
 * Optional: an implementation that recognizes people elsewhere, behind a
 * sign-in service for example, doesn't implement it, and offers no operation.
 * The operations, their fields and their refusals are the implementation's,
 * and the engine reads none of them.
 */
interface UserAccounts
{
    /** A message of operation()'s answer or of one of its errors: never empty, nor white space alone. */
    public const OPERATION_MESSAGE = ['type' => 'string', 'pattern' => '[^ \t\n\r\x00\x0B]'];

    /**
     * The schema of operation()'s answer: status, code and message always; data, errors, cookies and retry_after when it has any.
     *
     * status is an integer from 200 to 299 or from 400 to 599, but 204 and
     * 205, which hold no body: JSON alone, so no redirect; a wrong one is a
     * wrong answer, which a schema can't say. code is `<area>.<what>`, in
     * lowercase snake case. data is an object's members, any JSON values,
     * numbers with a fraction included, since the engine doesn't read them.
     * errors are each {field, code, message}. cookies are what an answer of
     * identify() may ask for, sent after identify()'s. retry_after is a whole
     * number of seconds, from 1. Nothing else: an answer sets no header.
     */
    public const OPERATION = [
        'type' => 'object',
        'required' => ['status', 'code', 'message'],
        'properties' => [
            'status' => ['type' => 'integer', 'minimum' => 200, 'maximum' => 599],
            'code' => ['type' => 'string', 'pattern' => People::ANSWER_CODE],
            'message' => self::OPERATION_MESSAGE,
            'data' => ['type' => ['object', 'array']],
            'errors' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'required' => ['field', 'code', 'message'],
                    'properties' => [
                        'field' => ['type' => 'string'],
                        'code' => ['type' => 'string', 'pattern' => People::ANSWER_CODE],
                        'message' => self::OPERATION_MESSAGE,
                    ],
                    'additionalProperties' => false,
                ],
            ],
            'cookies' => UserRecognition::COOKIES,
            'retry_after' => ['type' => 'integer', 'minimum' => 1],
        ],
        'additionalProperties' => false,
    ];

    /**
     * Answers an operation at the account door, whole, as OPERATION says: a person's own business, which the engine hands on and doesn't read.
     *
     * The name has OPERATION_NAME's shape, and may be one the implementation
     * doesn't know or doesn't offer: answering it is the implementation's, the
     * engine checking no list. fields are what the request sent, as the request
     * holds them: unchecked, their shape is the implementation's to check.
     * userId is who identify() answered for this request, or null for nobody;
     * never anything the client sent.
     *
     * @param array<array-key, mixed> $fields
     * @return array<string, mixed>
     */
    public function operation(string $name, #[\SensitiveParameter] array $fields, ?string $userId, #[\SensitiveParameter] UserRequest $request): array;
}
