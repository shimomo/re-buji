<?php

declare(strict_types=1);

namespace ReBuji\Tests\Support;

use Override;
use PDOStatement;

/**
 * A PDO statement that counts how many are prepared and keeps what was run; QuakeWorld puts it in place. PDO refuses
 * a statement class whose constructor is public.
 *
 * @extends PDOStatement<mixed>
 *
 * @author shimomo
 */
final class CountedStatement extends PDOStatement
{
    public static int $prepared = 0;

    /**
     * @var list<array{string, array<array-key, mixed>|null}> each statement run, with its parameters
     */
    public static array $executed = [];

    private function __construct()
    {
        self::$prepared++;
    }

    #[Override]
    public function execute(?array $params = null): bool
    {
        self::$executed[] = [$this->queryString, $params];

        return parent::execute($params);
    }
}
