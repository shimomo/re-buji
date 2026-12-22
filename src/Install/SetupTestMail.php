<?php

declare(strict_types=1);

namespace ReBuji\Install;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use ReBuji\Database\Database;
use ReBuji\SystemState;
use ReBuji\Text;
use ReBuji\Time;

/**
 * The test mail the mail step has sent, by what its reply is looked for (SetupReplyFinder): shared by the setup screen
 * and bin/console install.
 *
 * @author shimomo
 */
final readonly class SetupTestMail
{
    private function __construct(
        public DateTimeImmutable $since,
        public string $messageId,
        public string $number,
    ) {
        //
    }

    /**
     * $since is when the mailbox was set, from which replies are read (design 6.1).
     */
    public static function of(InstallContext $context, ClockInterface $clock): self
    {
        $draft = $context->draft();
        $since = (string) (new SystemState(Database::fromConfig($context->config(), $context->paths), $clock))->get('imap.since');

        return new self(
            $since === '' ? $clock->now() : Time::parse($since),
            Text::of($draft['mail.test_message_id'] ?? null),
            Text::of($draft['mail.test_number'] ?? null),
        );
    }
}
