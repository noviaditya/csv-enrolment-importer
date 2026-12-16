<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use EnrolmentSync\Domain\Action;
use EnrolmentSync\Domain\Problem;
use EnrolmentSync\Domain\Reason;

/**
 * The one definition of what counts as a reject (D-13): validation failures (with
 * a reason other than an in-file duplicate/stale one) and role conflicts.
 * duplicate_in_file and stale_source are informational and excluded.
 */
final class RejectPolicy
{
    /** @var list<string> */
    public const INCLUDED_ACTIONS = [Action::Skip->value, Action::Conflict->value];

    /** @var list<string> */
    public const EXCLUDED_REASONS = [Reason::DuplicateInFile->value, Reason::StaleSource->value];

    public static function isReject(string $action, string $reason): bool
    {
        return in_array($action, self::INCLUDED_ACTIONS, true)
            && !in_array($reason, self::EXCLUDED_REASONS, true);
    }

    /**
     * Join every problem's message with "; ", falling back to the reason code.
     *
     * @param list<Problem|array<string, mixed>> $problems
     */
    public static function messages(array $problems, string $reason): string
    {
        $messages = [];
        foreach ($problems as $problem) {
            if ($problem instanceof Problem) {
                $messages[] = $problem->message;
            } elseif (is_string($problem['message'] ?? null)) {
                $messages[] = $problem['message'];
            }
        }

        return $messages === [] ? $reason : implode('; ', $messages);
    }
}
