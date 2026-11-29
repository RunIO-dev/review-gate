<?php

declare(strict_types=1);

namespace Runio\Review;

/** Something that the review tools have to read cannot be read: a commit, a file of PHP, the rules. */
final class Unreadable extends \RuntimeException
{
}
