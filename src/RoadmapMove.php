<?php

declare(strict_types=1);

namespace Runio\Review;

/** What a pull request did to the roadmap. */
final class RoadmapMove
{
    /**
     * @param ?string      $item     the item that the pull request takes: it moved from "Ready" to "In review"
     * @param list<string> $problems changes that only the maintainer may make
     * @param list<string> $takenOff items that left "In review"
     */
    public function __construct(
        public readonly ?string $item,
        public readonly array $problems,
        public readonly array $takenOff,
    ) {
    }
}
