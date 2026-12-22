<?php

declare(strict_types=1);

namespace ReBuji\Quakes\Board;

/**
 * One person on the manager screen (design 5.6).
 *
 * @author shimomo
 */
final readonly class BoardRow
{
    /**
     * @param int $contactId the contact the admin's buttons act on (for a folded person, the one they were folded into)
     * @param list<string> $bodies what they wrote, oldest first, and an admin's note while that record is what stands
     * @param string|null $foldedInto the quake whose contact this person's answer comes from, when folded
     * @param list<string> $autoReplies what their auto-replies said, oldest first (an away notice can tell where they are)
     * @param bool $wroteBack whether a mail from them is a reply, whatever an admin recorded since
     * @param bool $wroteNothing whether they wrote back, but without a word
     * @param string|null $earlierNote an admin's note, with whose it is, once the person's own reply decides
     */
    public function __construct(
        public int $contactId,
        public string $name,
        public string $department,
        public string $places,
        public string $reason,
        public ?string $repliedAt,
        public array $bodies,
        public ?string $proxy,
        public ?string $foldedInto,
        public array $autoReplies = [],
        public bool $wroteBack = false,
        public bool $wroteNothing = false,
        public ?string $earlierNote = null,
    ) {
        //
    }
}
