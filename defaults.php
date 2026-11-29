<?php

declare(strict_types=1);

/*
 * The rules of the gate for every repository. A repository can add its own in .github/review-rules.php or
 * .github/review-rules.json, with the same keys:
 *
 * - Its paths come first, then these. Whatever it says, a change below .github is red.
 * - Its patterns for new lines count together with these.
 * - Any other key that it sets replaces the one here.
 *
 * Keys that only a repository sets:
 *
 * - 'about': a Markdown file of the repository that says what the project is and what matters most in it.
 *   It is added to the text of every reviewer under "This project".
 * - 'surface' and 'namespace': the PHP files that hold the public names, and their namespace. A new public
 *   name is then red unless the item of the roadmap that the pull request takes names it.
 * - 'roadmap': a Markdown file with "Ready" and "In review". See the README.
 * - 'php' and 'text': calls and patterns that may not rise or fall in a file. See the README.
 *
 * The script reads the rules from the copy that it runs from, never from the pull request that it judges.
 */

return [
    // The class of a changed file: [class, pattern, why]. The first rule that names the path decides.
    'paths' => [
        ['red', '**/composer.json', 'what gets installed'],
        ['red', '**/composer.lock', 'what gets installed'],
        ['red', '**/package.json', 'what gets installed'],
        ['red', '**/package-lock.json', 'what gets installed'],
        ['red', '**/yarn.lock', 'what gets installed'],
        ['red', '**/pnpm-lock.yaml', 'what gets installed'],
        ['red', '**/requirements*.txt', 'what gets installed'],
        ['red', '**/pyproject.toml', 'what gets installed'],
        ['red', '**/poetry.lock', 'what gets installed'],
        ['red', '**/Gemfile', 'what gets installed'],
        ['red', '**/Gemfile.lock', 'what gets installed'],
        ['red', '**/go.mod', 'what gets installed'],
        ['red', '**/go.sum', 'what gets installed'],
        ['red', '**/Cargo.toml', 'what gets installed'],
        ['red', '**/Cargo.lock', 'what gets installed'],
        ['red', '**/Dockerfile*', 'how the project runs'],
        ['red', '**/docker-compose*.yml', 'how the project runs'],
        ['red', '**/compose*.yml', 'how the project runs'],
        ['red', '**/.env*', 'settings that may hold secrets'],
        ['red', '**/.htaccess', 'settings of the web server'],
        ['red', '**/*.sh', 'a script that runs on a machine'],
        ['red', 'bin/**', 'a script that runs on a machine'],
        ['red', '**/migrations/**', 'a change of a database that is hard to take back'],
        ['red', '**/.gitignore', 'what git keeps'],
        ['red', '.gitattributes', 'what git keeps and what a package holds'],
        ['red', '.gitmodules', 'other repositories inside this one'],
        ['red', 'LICENSE*', 'the licence'],
        ['green', '**/*.md', 'documents'],
        ['green', 'docs/**', 'documents'],
        ['amber', '**', 'code'],
    ],

    // Test files. A test that was in one of them and is gone is red.
    'tests' => [
        'php' => ['**/*Test.php'],
        'script' => ['**/*.spec.js', '**/*.spec.mjs', '**/*.spec.ts', '**/*.test.js', '**/*.test.mjs', '**/*.test.ts'],
    ],

    // Files of PHP: [pattern, counts that may not rise, counts that may not fall], counted for each file.
    'php' => [
        ['**/*Test.php', 'mayNotRise' => ['->markTestSkipped', '->markTestIncomplete', 'self::markTestSkipped', 'static::markTestSkipped'], 'mayNotFall' => ['(assertions)']],
    ],

    // Other files: [pattern, a name and its regular expression], counted for each file.
    'text' => [
        [['**/*.spec.js', '**/*.spec.mjs', '**/*.spec.ts', '**/*.test.js', '**/*.test.mjs', '**/*.test.ts'], 'mayNotRise' => ['a test that is left out' => '/\b(?:test|it|describe)\.(?:skip|only|fixme|todo)\b|\bx(?:it|describe)\(/']],
    ],

    // Lines that a pull request adds: [patterns of paths, regular expression, what a hit is called].
    // A pattern that starts with "!" leaves paths out. A test may hold a made-up address or folder.
    'addedLines' => [
        ['**', '/-----BEGIN [A-Z ]*PRIVATE KEY-----/', 'a private key'],
        ['**', '/\b(?:ghp|gho|ghu|ghs|ghr)_[A-Za-z0-9]{30,}|\bgithub_pat_[A-Za-z0-9_]{40,}/', 'a token of GitHub'],
        ['**', '/\bsk-ant-[A-Za-z0-9_-]{20,}|\bsk-[A-Za-z0-9]{32,}/', 'a key of an AI service'],
        ['**', '/\bAKIA[0-9A-Z]{16}\b|\bxox[baprs]-[A-Za-z0-9-]{10,}/', 'a key of a cloud service'],
        ['**', '/\beyJ[A-Za-z0-9_-]{15,}\.eyJ[A-Za-z0-9_-]{15,}\./', 'a signed token'],
        [['**', '!tests/**', '!e2e/**'], '#(?:/home/|/Users/|/media/|/mnt/|[A-Za-z]:\\\\Users\\\\)[A-Za-z0-9._-]+#', 'a path on the computer of a person'],
        [
            ['**', '!tests/**', '!e2e/**'],
            '/\b(?!(?:127\.0\.0\.1|0\.0\.0\.0|192\.0\.2\.\d+|198\.51\.100\.\d+|203\.0\.113\.\d+|10\.0\.0\.\d+|192\.168\.\d+\.\d+)\b)(?:\d{1,3}\.){3}\d{1,3}\b/',
            'an address of a machine',
        ],
        ['**', '/\b(?:curl|wget)\b[^|\n]*\|\s*(?:sudo\s+)?(?:ba|z|da)?sh\b/', 'a command that fetches a program and runs it'],
    ],

    // In these paths a link to a site that no file of the repository links to yet is red.
    // Names that no real site can have, such as shop.example and localhost, are no link.
    'newHosts' => ['**', '!tests/**', '!**/tests/**', '!e2e/**', '!**/*.lock', '!**/package-lock.json'],

    // More new lines than this are too many to review well in one piece.
    'largest' => ['paths' => ['**', '!**/*.md', '!docs/**', '!**/*.lock', '!**/package-lock.json', '!**/tests/**', '!tests/**'], 'lines' => 800],

    // The reviewers: fresh sessions of a model that can only read. A pull request needs the approval of each.
    // Each one gets the text for every review and then its own task. Two models: what one misses, the other
    // may see. The budget is in dollars as the program counts them, and the time is in seconds.
    'everyReview' => 'briefs/every-review.md',
    'reviewers' => [
        ['name' => 'correctness', 'brief' => 'briefs/correctness.md', 'model' => 'claude-opus-5-5', 'effort' => 'high', 'budget' => 4.0, 'seconds' => 1200],
        ['name' => 'safety', 'brief' => 'briefs/safety.md', 'model' => 'claude-fable-5-2', 'effort' => 'high', 'budget' => 4.0, 'seconds' => 1200],
    ],
];
