<?php

declare(strict_types=1);

namespace ReBuji\Tests\Support;

use Override;
use PDO;
use PDOStatement;

/**
 * A PDO statement that counts how many are prepared and how many rows are read, and keeps what was run; QuakeWorld
 * puts it in place. PDO refuses a statement class whose constructor is public.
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

    /**
     * The rows read: what went from the database to PHP.
     */
    public static int $rows = 0;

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

    #[Override]
    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        /** @var mixed $row a row in whatever form $mode asks for */
        $row = parent::fetch($mode, $cursorOrientation, $cursorOffset);

        if ($row !== false) {
            self::$rows++;
        }

        return $row;
    }

    #[Override]
    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        $rows = parent::fetchAll($mode, ...$args);
        self::$rows += count($rows);

        return $rows;
    }

    #[Override]
    public function fetchColumn(int $column = 0): mixed
    {
        /** @var mixed $value */
        $value = parent::fetchColumn($column);

        if ($value !== false) {
            self::$rows++;
        }

        return $value;
    }
}
