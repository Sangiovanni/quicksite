<?php
/**
 * The example's third part: how much a person may keep on the disk, and whom
 * a project's bytes are charged to.
 */

declare(strict_types=1);

namespace QuickSite\UserExamples;

use Closure;
use QuickSite\UserStorage;

/**
 * Charges a project's bytes to its owner, and holds each person to one figure, the same for everybody: the setting `storage_bytes`, 0 for no limit, as shipped.
 *
 * What counts for a person is every project they own and their own snippets,
 * outside any project. A member who adds to somebody else's project spends
 * its owner's total, never their own, and is not shown the figure: it counts
 * projects they may know nothing of. A project nobody owns, or whose roster
 * is wrong, is charged to whoever writes in it, so that the limit always holds
 * somebody.
 *
 * It keeps no figure of its own and measures nothing: the engine measures, and
 * the two functions it is built with say what a project and a person's snippets
 * take. So projectHolds() and personHolds(), which tell an implementation that
 * keeps figures what they are, change nothing here. With no limit it asks for
 * no size at all before a write.
 */
final class Storage implements UserStorage
{
    /** What this installation's own entry is called, among what counts against a total. */
    public const LABEL = 'QuickSite';

    /**
     * @param Closure(): int $limit how many bytes a person may hold, 0 for no limit
     * @param Closure(string): (string|null) $owner a project's owner, or null while nobody is known to be
     * @param Closure(string): list<string> $owned the projects a person owns
     * @param Closure(string, bool): int $projectSize what a project takes, in bytes, 0 for one that isn't there; with true, its last size known, no folder walked for it
     * @param Closure(string): int $personSize what a person holds outside any project, in bytes
     */
    public function __construct(
        private readonly Closure $limit,
        private readonly Closure $owner,
        private readonly Closure $owned,
        private readonly Closure $projectSize,
        private readonly Closure $personSize,
    ) {
    }

    /**
     * Returns a person's figure, and the projects they own, which are charged to them.
     */
    public function storage(string $userId): array
    {
        return $this->figure($userId, false) + ['charged' => ($this->owned)($userId)];
    }

    /**
     * Returns whether a write may add bytes: whether the person charged stays within the limit with them, or, asked about none, is within it now. The figure goes with a refusal, to the person charged alone.
     */
    public function mayGrow(string $userId, ?string $project, int $bytes): array
    {
        if (($this->limit)() === 0) {
            return ['allowed' => true, 'figure' => null];
        }
        $charged = $project === null ? $userId : (($this->owner)($project) ?? $userId);
        // Asked about no bytes before almost every edit: the last sizes known are enough for a yes, and nothing is walked.
        $figure = $this->figure($charged, $bytes === 0);
        $allowed = $figure['used'][0]['amount'] + $bytes <= $figure['total'];
        if (!$allowed && $bytes === 0) {
            // For a no they may be too old: what was made smaller since is in none of them. Those past their time are measured again.
            $figure = $this->figure($charged, false);
            $allowed = $figure['used'][0]['amount'] <= $figure['total'];
        }
        return ['allowed' => $allowed, 'figure' => $allowed || $charged !== $userId ? null : $figure];
    }

    /**
     * Keeps nothing: the engine's own measure is asked for when a figure is.
     */
    public function projectHolds(string $project, int $bytes): void
    {
    }

    /**
     * Keeps nothing, as projectHolds().
     */
    public function personHolds(string $userId, int $bytes): void
    {
    }

    /**
     * Returns a person's figure: the limit, or null for none, and what this installation holds of theirs, the one app that counts here.
     *
     * @return array{total: int|null, used: array{0: array{label: string, amount: int}}}
     */
    private function figure(string $userId, bool $lastKnown): array
    {
        $amount = ($this->personSize)($userId);
        foreach (($this->owned)($userId) as $project) {
            $amount += ($this->projectSize)($project, $lastKnown);
        }
        $limit = ($this->limit)();
        return ['total' => $limit === 0 ? null : $limit, 'used' => [['label' => self::LABEL, 'amount' => $amount]]];
    }
}
