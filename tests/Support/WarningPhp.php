<?php

declare(strict_types=1);

namespace ReBuji\Tests\Support;

/**
 * A php whose php.ini shows startup errors (a library that will not load, a deprecated directive): it prints a warning
 * on stdout before anything else, unless it is run with -d display_errors=stderr.
 *
 * @author shimomo
 */
final class WarningPhp
{
    public static function write(string $path): void
    {
        file_put_contents($path, "#!/bin/sh\n"
            . "for argument in \"\$@\"; do\n"
            . '    [ "$argument" != display_errors=stderr ] || exec ' . escapeshellarg(PHP_BINARY) . " \"\$@\"\n"
            . "done\n"
            . "echo\n"
            . "echo \"Warning: PHP Startup: Unable to load dynamic library 'missing.so' in Unknown on line 0\"\n"
            . 'exec ' . escapeshellarg(PHP_BINARY) . " \"\$@\"\n");
        chmod($path, 0755);
    }
}
