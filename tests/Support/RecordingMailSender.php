<?php

declare(strict_types=1);

namespace ReBuji\Tests\Support;

use Closure;
use Override;
use ReBuji\Mail\AccountUnavailable;
use ReBuji\Mail\MailLogin;
use ReBuji\Mail\MailSender;
use ReBuji\Mail\MailUnavailable;
use ReBuji\Mail\OutgoingMail;
use ReBuji\Mail\RecipientDeferred;
use ReBuji\Mail\RecipientRefused;

/**
 * Keeps what would have been sent. Recipients can be set to be refused, or the whole server to be unavailable. Counts
 * the log-in checks too.
 *
 * @author shimomo
 */
final class RecordingMailSender implements MailSender, MailLogin
{
    /**
     * @var list<OutgoingMail>
     */
    public array $sent = [];

    /**
     * Every recipient tried, sent or not.
     *
     * @var list<string>
     */
    public array $attempts = [];

    public bool $unavailable = false;

    public int $logins = 0;

    /**
     * Called while each mail is on its way, sent or not: lets a test have the server take its time.
     *
     * @var (Closure(): void)|null
     */
    public ?Closure $whileSending = null;

    /**
     * @param array<string, 'refuse'|'defer'|'unavailable'> $failures by recipient address
     */
    public function __construct(public array $failures = [])
    {
        //
    }

    #[Override]
    public function send(OutgoingMail $mail): void
    {
        $failure = $this->failures[$mail->to] ?? null;
        $this->attempts[] = $mail->to;

        if ($this->whileSending !== null) {
            ($this->whileSending)();
        }

        if ($this->unavailable || $failure === 'unavailable') {
            throw new MailUnavailable('Connection to "smtp.example.co.jp:587" timed out.');
        }

        if ($failure === 'defer') {
            throw new RecipientDeferred('450 4.1.2 Recipient address rejected: Domain not found: ' . $mail->to);
        }

        if ($failure === 'refuse') {
            throw new RecipientRefused('550 5.1.1 User unknown: ' . $mail->to);
        }

        $this->sent[] = $mail;
    }

    #[Override]
    public function logIn(): void
    {
        $this->logins++;

        if ($this->unavailable) {
            throw new AccountUnavailable('Connection to "smtp.example.co.jp:587" timed out.');
        }
    }

    public function clear(): void
    {
        $this->sent = [];
    }

    /**
     * @return list<string>
     */
    public function recipients(): array
    {
        return array_map(static fn(OutgoingMail $mail): string => $mail->to, $this->sent);
    }
}
