<?php

declare(strict_types=1);

namespace ReBuji\Tests\Support;

use PDO;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReBuji\Database\Database;
use ReflectionProperty;

/**
 * The quake, sending and reply tests run on MySQL in the CI job that has it, and on SQLite elsewhere.
 *
 * @author shimomo
 */
final class QuakeWorldTest extends TestCase
{
    #[Test]
    public function runsOnMysqlWhenTheTestsHaveIt(): void
    {
        $world = new QuakeWorld('2009-08-10T20:12:00Z');

        $this->assertSame(in_array(getenv('REBUJI_TEST_MYSQL_DSN'), [false, ''], true) ? 'sqlite' : 'mysql', $world->driver);
        $this->assertSame($world->driver, $world->db->driver());
    }

    #[Test]
    public function putsBackTheStatementClassItFound(): void
    {
        $world = new QuakeWorld('2009-08-10T20:12:00Z');
        $pdo = (new ReflectionProperty(Database::class, 'pdo'))->getValue($world->db);
        $this->assertInstanceOf(PDO::class, $pdo);
        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [CountedStatement::class]);

        $world->statementsDuring(static function (): void {
            //
        });

        $this->assertSame([CountedStatement::class], $pdo->getAttribute(PDO::ATTR_STATEMENT_CLASS));
    }
}
