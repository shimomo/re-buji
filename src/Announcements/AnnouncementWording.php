<?php

declare(strict_types=1);

namespace ReBuji\Announcements;

/**
 * The one placeholder an announcement's subject and body may hold (design 5.3). Any other braces stay as written.
 *
 * @author shimomo
 */
final class AnnouncementWording
{
    public const string NAME = '{名前}';

    public static function fill(string $text, string $name): string
    {
        return str_replace(self::NAME, $name, $text);
    }
}
