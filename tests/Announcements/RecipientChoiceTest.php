<?php

declare(strict_types=1);

namespace ReBuji\Tests\Announcements;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReBuji\Announcements\RecipientChoice;

/**
 * @author shimomo
 */
final class RecipientChoiceTest extends TestCase
{
    #[Test]
    public function leavesOutWhatNoFormSends(): void
    {
        $choice = RecipientChoice::fromInput(['employees' => ['12abc', '', '-3', '7', ['8']]]);

        $this->assertSame([7], $choice->employeeIds);
        $this->assertFalse($choice->isEmpty());

        // An empty department would be everyone who has none.
        $blank = RecipientChoice::fromInput(['departments' => [''], 'prefectures' => [''], 'cities' => [''], 'employees' => ['']]);

        $this->assertSame([], $blank->departments);
        $this->assertSame([], $blank->prefectures);
        $this->assertSame([], $blank->cities);
        $this->assertTrue($blank->isEmpty());
    }
}
