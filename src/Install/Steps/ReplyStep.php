<?php

declare(strict_types=1);

namespace ReBuji\Install\Steps;

use Override;
use Psr\Clock\ClockInterface;
use ReBuji\Install\InstallContext;
use ReBuji\Install\InstallStep;
use ReBuji\Install\SetupReplyFinder;
use ReBuji\Install\SetupTestMail;
use ReBuji\Install\StepResult;
use ReBuji\Mail\Imap\Mailbox;
use ReBuji\Mail\Imap\MailboxUnavailable;
use ReBuji\Text;

/**
 * Design 6.3, 3: setup finishes only once the reply to the test mail has been read from the mailbox.
 *
 * @author shimomo
 */
final class ReplyStep implements InstallStep
{
    public function __construct(private readonly ClockInterface $clock)
    {
        //
    }

    #[Override]
    public function key(): string
    {
        return 'reply';
    }

    #[Override]
    public function title(): string
    {
        return '返信の確認';
    }

    #[Override]
    public function template(): string
    {
        return 'reply';
    }

    #[Override]
    public function viewData(InstallContext $context): array
    {
        return ['to' => Text::of($context->draft()['mail.test_to'] ?? null)];
    }

    #[Override]
    public function submit(InstallContext $context, array $input): StepResult
    {
        $sent = SetupTestMail::of($context, $this->clock);
        $mailbox = $context->container->get(Mailbox::class);
        assert($mailbox instanceof Mailbox);

        try {
            if ((new SetupReplyFinder($mailbox))->find($sent->since, $sent->messageId, $sent->number)) {
                return StepResult::done();
            }
        } catch (MailboxUnavailable $exception) {
            return StepResult::failed(['メールを受信できませんでした：' . $exception->getMessage()]);
        }

        return StepResult::failed(['まだ返信が見つかりません。返信してから少し待って、もう一度押してください。']);
    }
}
