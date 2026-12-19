<?php

declare(strict_types=1);

namespace ReBuji\Announcements;

/**
 * A saved wording for an announcement: its name, subject and body, and whether replies are wanted.
 *
 * @author shimomo
 */
final readonly class AnnouncementTemplate
{
    public function __construct(
        public int $id,
        public string $name,
        public string $subject,
        public string $body,
        public bool $repliesWanted,
    ) {
        //
    }
}
