<?php
/**
 * Why a change of who belongs to a project was not made.
 */

declare(strict_types=1);

namespace QuickSite\UserExamples;

use RuntimeException;
use Throwable;

/**
 * A change of a project's roster that was not made, or a roster that can't be used, with which of six faults it is; PHP's error log has its line already, but for a project that has no roster and for text that is no UTF-8, which are no fault of the installation.
 */
final class MembershipsFault extends RuntimeException
{
    /** No roster is held for the project. */
    public const MISSING = 'missing';

    /** The roster's file is there and is no sound roster. */
    public const WRONG = 'wrong';

    /** The roster a change would leave is not sound: nothing is written. */
    public const REFUSED = 'refused';

    /** The change holds a text that JSON can't: nothing is written. */
    public const ENCODING = 'encoding';

    /** A lock could not be taken in time. */
    public const LOCK = 'lock';

    /** A file could not be read or written: the change was not made. */
    public const FILE = 'file';

    public function __construct(public readonly string $kind, string $message, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
