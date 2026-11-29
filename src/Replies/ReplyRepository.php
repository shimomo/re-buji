<?php

declare(strict_types=1);

namespace ReBuji\Replies;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use ReBuji\Database\Database;
use ReBuji\Quakes\Notification;
use ReBuji\Time;

/**
 * Mail read from the reply mailbox. A row with a contact is that person's reply (or auto-reply, or a bounce of a mail
 * to them); a row without one is mail that matched nobody, listed for the admins (design 5.2).
 *
 * @author shimomo
 */
final class ReplyRepository
{
    public const int SUBJECT_LENGTH = 255;

    public const int BODY_LENGTH = 4000;

    public function __construct(private readonly Database $db, private readonly ClockInterface $clock)
    {
        //
    }

    public function record(?int $notificationId, string $kind, ?string $matchedBy, string $fromAddress, string $subject, string $body, ?string $messageId, DateTimeImmutable $receivedAt): int
    {
        $this->db->execute(
            'INSERT INTO replies (notification_id, kind, matched_by, from_address, subject, body, message_id, received_at, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $notificationId,
                $kind,
                $matchedBy,
                mb_substr($fromAddress, 0, 255),
                mb_substr($subject, 0, self::SUBJECT_LENGTH),
                mb_substr($body, 0, self::BODY_LENGTH),
                self::key($messageId),
                Time::format($receivedAt),
                Time::format($this->clock->now()),
            ],
        );

        return $this->db->lastInsertId();
    }

    /**
     * Copies the replies the quake page shows (replies and auto-replies) from one contact to another, before the first
     * is deleted with its quake. The copies have no Message-ID: it is unique, and one reply may go to two contacts.
     */
    public function copyShown(int $fromNotificationId, int $toNotificationId): void
    {
        $rows = $this->db->fetchAll(
            'SELECT kind, matched_by, from_address, subject, body, received_at FROM replies WHERE notification_id = ? AND kind IN (?, ?) ORDER BY id',
            [$fromNotificationId, IncomingMail::REPLY, IncomingMail::AUTO_REPLY],
        );

        foreach ($rows as $row) {
            $this->db->execute(
                'INSERT INTO replies (notification_id, kind, matched_by, from_address, subject, body, message_id, received_at, created_at) VALUES (?, ?, ?, ?, ?, ?, NULL, ?, ?)',
                [
                    $toNotificationId,
                    (string) $row['kind'],
                    $row['matched_by'] === null ? null : (string) $row['matched_by'],
                    (string) $row['from_address'],
                    (string) $row['subject'],
                    (string) $row['body'],
                    (string) $row['received_at'],
                    Time::format($this->clock->now()),
                ],
            );
        }
    }

    /**
     * Whether this incoming mail was recorded already (read again after a run stopped before marking it seen).
     */
    public function knows(string $messageId): bool
    {
        return $this->db->fetchValue('SELECT 1 FROM replies WHERE message_id = ?', [self::key($messageId)]) !== null;
    }

    /**
     * The Message-ID as kept: one too long for the column, or not plain ASCII, is kept as its hash, so it still tells
     * the same mail apart.
     */
    private static function key(?string $messageId): ?string
    {
        if ($messageId === null || preg_match('/^[\x21-\x7e]{1,255}$/', $messageId) === 1) {
            return $messageId;
        }

        return 'sha256:' . hash('sha256', $messageId);
    }

    /**
     * @return list<array{kind: string, body: string, receivedAt: DateTimeImmutable}> oldest first
     */
    public function forNotification(int $notificationId): array
    {
        return array_map(static fn(array $row): array => [
            'kind' => (string) $row['kind'],
            'body' => (string) $row['body'],
            'receivedAt' => Time::parse((string) $row['received_at']),
        ], $this->db->fetchAll('SELECT kind, body, received_at FROM replies WHERE notification_id = ? ORDER BY received_at, id', [$notificationId]));
    }

    /**
     * The replies a quake's screen shows, in one question however many people it has: those to the quake's contacts and
     * to the contacts its folded ones were folded into, by contact, each oldest first. A contact without replies is left
     * out. The quake's id, not a list of contact ids, so that a large company stays below a database's limit on
     * parameters.
     *
     * Two joins in a UNION, so that both reach replies through its index on notification_id: MySQL reads every reply
     * ever received for two IN (…) joined by OR. The reply's id is selected, so the UNION drops only a true duplicate.
     *
     * @return array<int, list<array{kind: string, body: string, receivedAt: DateTimeImmutable}>>
     */
    public function forEarthquake(int $earthquakeId): array
    {
        $replies = [];
        $rows = $this->db->fetchAll(
            'SELECT r.id AS id, r.notification_id AS notification_id, r.kind AS kind, r.body AS body, r.received_at AS received_at'
            . ' FROM notifications n JOIN replies r ON r.notification_id = n.id WHERE n.earthquake_id = ?'
            . ' UNION'
            . ' SELECT r.id, r.notification_id, r.kind, r.body, r.received_at'
            . ' FROM notifications n JOIN replies r ON r.notification_id = n.merged_into_id WHERE n.earthquake_id = ? AND n.state = ?'
            . ' ORDER BY received_at, id',
            [$earthquakeId, $earthquakeId, Notification::MERGED],
        );

        foreach ($rows as $row) {
            $replies[(int) $row['notification_id']][] = [
                'kind' => (string) $row['kind'],
                'body' => (string) $row['body'],
                'receivedAt' => Time::parse((string) $row['received_at']),
            ];
        }

        return $replies;
    }

    /**
     * @return list<array{id: int, kind: string, fromAddress: string, subject: string, body: string, receivedAt: DateTimeImmutable}> newest first
     */
    public function unmatched(): array
    {
        return array_map(static fn(array $row): array => [
            'id' => (int) $row['id'],
            'kind' => (string) $row['kind'],
            'fromAddress' => (string) $row['from_address'],
            'subject' => (string) $row['subject'],
            'body' => (string) $row['body'],
            'receivedAt' => Time::parse((string) $row['received_at']),
        ], $this->db->fetchAll('SELECT id, kind, from_address, subject, body, received_at FROM replies WHERE notification_id IS NULL ORDER BY received_at DESC, id DESC'));
    }

    public function countUnmatched(): int
    {
        return (int) $this->db->fetchValue('SELECT COUNT(*) FROM replies WHERE notification_id IS NULL');
    }

    /**
     * Mail that matched nobody, received while answers to this quake's contacts could still come: from its first contact
     * sent to ReplyMatcher::SENDER_DAYS days after its last one, the time a reply is still matched by its sender. Of
     * any kind, like the list it points to. 0 while nothing has gone out.
     *
     * A contact folded into another quake's never goes out itself: the one it is folded into is what was sent, as the
     * quake page shows it (QuakeBoard).
     */
    public function countUnmatchedForQuake(int $earthquakeId): int
    {
        $sent = $this->db->fetchOne(
            'SELECT MIN(t.first_sent_at) AS first_at, MAX(t.last_sent_at) AS last_at FROM notifications n'
            . ' JOIN notifications t ON t.id = CASE WHEN n.state = ? AND n.merged_into_id IS NOT NULL THEN n.merged_into_id ELSE n.id END'
            . ' WHERE n.earthquake_id = ?',
            [Notification::MERGED, $earthquakeId],
        );
        $first = Time::parseNullable($sent['first_at'] ?? null);
        $last = Time::parseNullable($sent['last_at'] ?? null);

        if ($first === null || $last === null) {
            return 0;
        }

        // The days are added here: SQLite and MySQL write date arithmetic differently.
        return (int) $this->db->fetchValue(
            'SELECT COUNT(*) FROM replies WHERE notification_id IS NULL AND received_at >= ? AND received_at <= ?',
            [Time::format($first), Time::format($last->modify('+' . ReplyMatcher::SENDER_DAYS . ' days'))],
        );
    }

    /**
     * Deletes the unmatched mails among these ids; a matched one among them stays.
     *
     * @param list<int> $ids
     *
     * @return int how many were deleted
     */
    public function deleteUnmatchedMany(array $ids): int
    {
        if ($ids === []) {
            return 0;
        }

        return $this->db->execute(
            'DELETE FROM replies WHERE notification_id IS NULL AND id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')',
            $ids,
        );
    }

    /**
     * Deletes mail that matched nobody. A person's reply is part of their record and goes only with the quake.
     */
    public function deleteUnmatched(int $id): bool
    {
        return $this->db->execute('DELETE FROM replies WHERE id = ? AND notification_id IS NULL', [$id]) > 0;
    }
}
