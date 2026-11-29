<?php

declare(strict_types=1);

namespace Runio\Review;

/** One file that a pull request adds, changes or deletes. */
final class Change
{
    /**
     * @param string  $status  "A" added, "M" changed, "D" deleted, "T" changed its kind
     * @param string  $oldMode the kind of file before, as git writes it: "100644" a file, "100755" a file
     *                         that may be run, "120000" a link, "160000" another repository, "000000" none
     * @param ?int    $added   new lines. Null when the file is not text.
     */
    public function __construct(
        public readonly string $path,
        public readonly string $status,
        public readonly string $oldMode,
        public readonly string $newMode,
        public readonly ?int $added,
        public readonly ?int $deleted,
    ) {
    }

    public function isText(): bool
    {
        return $this->added !== null;
    }
}
