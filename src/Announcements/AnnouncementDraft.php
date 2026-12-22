<?php

declare(strict_types=1);

namespace ReBuji\Announcements;

use ReBuji\Text;

/**
 * A wording as typed on a form: a subject, a body and whether replies are wanted.
 *
 * @author shimomo
 */
final readonly class AnnouncementDraft
{
    public function __construct(
        public string $subject,
        public string $body,
        public bool $repliesWanted,
    ) {
        //
    }

    /**
     * @param array<array-key, mixed> $input the posted form
     */
    public static function fromInput(array $input): self
    {
        return new self(
            // One line, as a browser keeps the field when a text with line breaks is pasted into it.
            Text::trim(str_replace(["\r", "\n"], '', Text::of($input['subject'] ?? null))),
            str_replace(["\r\n", "\r"], "\n", Text::of($input['body'] ?? null)),
            ($input['replies'] ?? null) !== 'notice',
        );
    }

    /**
     * @return list<string>
     */
    public function errors(): array
    {
        return AnnouncementWording::errors($this->subject, $this->body);
    }
}
