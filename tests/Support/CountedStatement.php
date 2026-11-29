<?php

declare(strict_types=1);

namespace ReBuji\Tests\Support;

use PDOStatement;

/**
 * A PDO statement that counts how many are prepared; QuakeWorld::statementsDuring() puts it in place. PDO refuses a
 * statement class whose constructor is public.
 *
 * @extends PDOStatement<mixed>
 *
 * @author shimomo
 */
final class CountedStatement extends PDOStatement
{
    public static int $prepared = 0;

    private function __construct()
    {
        self::$prepared++;
    }
}
