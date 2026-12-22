<?php

declare(strict_types=1);

// Loaded by PHPUnit before the tests (phpunit.xml.dist).

require dirname(__DIR__) . '/vendor/autoload.php';

// Git tells a hook, and what git rebase --exec runs, which repository it works on through GIT_DIR and the like. Those win
// over git -C, so the tests that make throwaway repositories would commit to this one instead.
foreach (array_keys(getenv()) as $name) {
    if (str_starts_with($name, 'GIT_')) {
        putenv($name);
    }
}
