<?php

declare(strict_types=1);

// The gate judges every other repository: every change of it waits for the maintainer.
return [
    'paths' => [['red', '**', 'the review gate itself: every change waits for the maintainer']],
];
