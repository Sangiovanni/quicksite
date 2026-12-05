<?php
/**
 * The user interface refused: an implementation the engine can't use, or an
 * answer that doesn't keep the contract.
 */

declare(strict_types=1);

namespace QuickSite;

use LogicException;

/**
 * Thrown when the user interface can't be used: an implementation that can't be found, loaded or checked, or an answer that doesn't keep the contract; it says what is wrong, and holds no value the implementation gave but the version of the contract it says it keeps, an integer.
 *
 * An implementation is code its deployer wrote, so one that can't be used
 * is a fault of that code, never of a request: a request that meets it
 * answers the crash answer.
 */
final class UserContractException extends LogicException
{
    /**
     * @param string $message an English sentence that says what is wrong, and holds no value the implementation gave, that version aside
     * @param string $method the method whose answer is wrong, such as identify(); "" when the implementation itself can't be used
     * @param list<array{field: string, code: string}> $errors the answer's errors, each a JSON Pointer into it and a code; none when the implementation itself can't be used
     */
    public function __construct(string $message, public readonly string $method = '', public readonly array $errors = [])
    {
        parent::__construct($message);
    }
}
