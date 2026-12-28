<?php

namespace ImapCleaner\Storage;

use LogicException;

/** Compare the exact IDs shown for a decision, independent of list order or filters. */
final readonly class ReviewImpact
{
    public function __construct(public string $context, private string $digest)
    {
    }

    public function check(array $ids): void
    {
        sort($ids, SORT_NUMERIC);
        if ($this->digest !== hash('sha256', implode(',', $ids))) {
            throw new LogicException('Matching messages changed. Check the updated selection and confirm again.', 412);
        }
    }
}
