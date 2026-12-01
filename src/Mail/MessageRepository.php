<?php

declare(strict_types=1);

namespace ReBuji\Mail;

use DateTimeImmutable;
use ReBuji\Database\Database;
use ReBuji\Employees\EmployeeRepository;
use ReBuji\Time;

/**
 * Every mail handed to the SMTP server, sent or refused: the hourly limit counts them, and replies refer to their
 * Message-IDs (plan 4).
 *
 * @author shimomo
 */
final class MessageRepository
{
    public function __construct(private readonly Database $db)
    {
        //
    }

    public function record(?int $notificationId, string $kind, string $address, string $messageId, bool $sent, string $error, DateTimeImmutable $at, ?string $subject = null): void
    {
        $this->db->execute(
            'INSERT INTO messages (notification_id, kind, address, message_id, sent, error, attempted_at, subject) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$notificationId, $kind, $address, $messageId, $sent ? 1 : 0, $error, Time::format($at), $subject === null ? null : mb_substr($subject, 0, 255)],
        );
    }

    /**
     * The subjects of the mails that went out for this contact (none for mail sent before subjects were kept).
     *
     * @return list<string>
     */
    public function sentSubjects(int $notificationId): array
    {
        return array_values(array_unique(array_map(
            static fn(array $row): string => (string) $row['subject'],
            $this->db->fetchAll('SELECT subject FROM messages WHERE notification_id = ? AND sent = 1 AND subject IS NOT NULL ORDER BY id', [$notificationId]),
        )));
    }

    /**
     * Mails attempted after the given time.
     */
    public function countSince(DateTimeImmutable $since): int
    {
        return (int) $this->db->fetchValue('SELECT COUNT(*) FROM messages WHERE attempted_at > ?', [Time::format($since)]);
    }

    /**
     * The n-th oldest attempt after $since (from 1), or null when there are fewer.
     */
    public function nthAttemptSince(DateTimeImmutable $since, int $n): ?DateTimeImmutable
    {
        if ($n < 1) {
            return null;
        }

        return Time::parseNullable($this->db->fetchValue(
            'SELECT attempted_at FROM messages WHERE attempted_at > ? ORDER BY attempted_at, id LIMIT 1 OFFSET ' . ($n - 1),
            [Time::format($since)],
        ));
    }

    /**
     * @return list<string>
     */
    public function sentAddresses(int $notificationId): array
    {
        return $this->addresses($notificationId, true);
    }

    /**
     * @return list<string>
     */
    public function refusedAddresses(int $notificationId): array
    {
        return $this->addresses($notificationId, false);
    }

    /**
     * @return array{id: int, notificationId: ?int, address: string}|null
     */
    public function findByMessageId(string $messageId): ?array
    {
        return self::reference($this->db->fetchOne('SELECT id, notification_id, address FROM messages WHERE message_id = ?', [$messageId]));
    }

    /**
     * When the latest test mail (the settings page's, the installer's or bin/console check's) among these Message-IDs
     * was sent, or null when none of them is one.
     *
     * @param list<string> $messageIds
     */
    public function testSentAt(array $messageIds): ?DateTimeImmutable
    {
        if ($messageIds === []) {
            return null;
        }

        $marks = implode(', ', array_fill(0, count($messageIds), '?'));
        $at = $this->db->fetchValue("SELECT MAX(attempted_at) FROM messages WHERE kind = 'test' AND message_id IN ({$marks})", $messageIds);

        return $at === null ? null : Time::parse((string) $at);
    }

    /**
     * When the latest test mail of any kind was sent, or null when none was.
     */
    public function latestTestSentAt(): ?DateTimeImmutable
    {
        $at = $this->db->fetchValue("SELECT MAX(attempted_at) FROM messages WHERE kind = 'test'");

        return $at === null ? null : Time::parse((string) $at);
    }

    /**
     * The latest mail that went out to the address, for a bounce that does not say which mail it returns. One row is
     * read, not every mail ever sent: the table grows by everyone at each quake. LOWER() finds the mail comparing
     * address keys in PHP would while every address mail went to is ASCII, as those of employees and admins are. A
     * check mail (console check --to=) may go to one that is not. SQLite's LOWER() folds only A to Z where the key
     * folds every letter, and MySQL's default collation also ignores accents, so that even an ASCII address may then
     * find such a mail.
     *
     * @return array{id: int, notificationId: ?int, address: string}|null
     */
    public function latestSentTo(string $address): ?array
    {
        return self::reference($this->db->fetchOne(
            'SELECT id, notification_id, address FROM messages WHERE sent = 1 AND LOWER(address) = ? ORDER BY attempted_at DESC, id DESC LIMIT 1',
            [EmployeeRepository::addressKey($address)],
        ));
    }

    /**
     * Whether a mail of the contact went out to the address (compared without case).
     */
    public function wasSentTo(int $notificationId, string $address): bool
    {
        foreach ($this->db->fetchAll('SELECT address FROM messages WHERE notification_id = ? AND sent = 1', [$notificationId]) as $row) {
            if (EmployeeRepository::addressKey((string) $row['address']) === EmployeeRepository::addressKey($address)) {
                return true;
            }
        }

        return false;
    }

    public function markBounced(int $id, string $reason, DateTimeImmutable $at): void
    {
        $this->db->execute('UPDATE messages SET bounced_at = ?, bounce_reason = ? WHERE id = ?', [Time::format($at), $reason, $id]);
    }

    /**
     * Addresses a mail of the contact went out to and never came back from: one bounce means the mailbox does not take
     * mail, whatever earlier mails did.
     *
     * @return list<string>
     */
    public function deliveredAddresses(int $notificationId): array
    {
        $bounced = array_map(EmployeeRepository::addressKey(...), self::unique($this->db->fetchAll('SELECT address FROM messages WHERE notification_id = ? AND bounced_at IS NOT NULL', [$notificationId])));

        return array_values(array_filter(
            $this->sentAddresses($notificationId),
            static fn(string $address): bool => !in_array(EmployeeRepository::addressKey($address), $bounced, true),
        ));
    }

    /**
     * @param array<string, mixed>|null $row
     *
     * @return array{id: int, notificationId: ?int, address: string}|null
     */
    private static function reference(?array $row): ?array
    {
        return $row === null ? null : [
            'id' => (int) $row['id'],
            'notificationId' => $row['notification_id'] === null ? null : (int) $row['notification_id'],
            'address' => (string) $row['address'],
        ];
    }

    /**
     * @return list<string> one per mailbox, compared as the employees' addresses are
     */
    private function addresses(int $notificationId, bool $sent): array
    {
        // A mail that came back counts as refused: resends skip that address.
        $sql = $sent
            ? 'SELECT address FROM messages WHERE notification_id = ? AND sent = 1 ORDER BY id'
            : 'SELECT address FROM messages WHERE notification_id = ? AND (sent = 0 OR bounced_at IS NOT NULL) ORDER BY id';

        return self::unique($this->db->fetchAll($sql, [$notificationId]));
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return list<string>
     */
    private static function unique(array $rows): array
    {
        $unique = [];

        foreach ($rows as $row) {
            $address = (string) $row['address'];
            $unique[EmployeeRepository::addressKey($address)] ??= $address;
        }

        return array_values($unique);
    }
}
