<?php

declare(strict_types=1);

namespace ReBuji\Replies;

use Psr\Clock\ClockInterface;
use ReBuji\Database\Database;
use ReBuji\Employees\EmployeeRepository;
use ReBuji\Mail\MessageRepository;
use ReBuji\Quakes\Earthquake;
use ReBuji\Time;

/**
 * Finds whose reply a mail is, in the order of design 5.2: the thread (In-Reply-To and References against the
 * Message-IDs we sent), the number in the subject, then the sender's address. Spoofing is accepted (design 5.2).
 * When the sender's address alone leaves both an announcement and a quake or drill open, nothing is matched, so
 * that a "received" to a notice never marks a quake contact as answered (manual-contact design 6).
 *
 * @author shimomo
 */
final class ReplyMatcher
{
    /**
     * By the sender's address alone, a mail is tied only to a contact sent this recently: months later, a mail from
     * the same person is about something else.
     */
    public const int SENDER_DAYS = 7;

    public function __construct(private readonly Database $db, private readonly MessageRepository $messages, private readonly ClockInterface $clock)
    {
        //
    }

    public function match(IncomingMail $mail): ?ReplyMatch
    {
        foreach ($mail->references as $id) {
            $sent = $this->messages->findByMessageId($id);

            if ($sent !== null && $sent['notificationId'] !== null) {
                return new ReplyMatch($sent['notificationId'], 'thread');
            }
        }

        if (preg_match('/#([0-9a-f]{8})\b/', $mail->subject, $match) === 1) {
            $id = $this->db->fetchValue('SELECT id FROM notifications WHERE token = ?', [$match[1]]);

            if ($id !== null) {
                return new ReplyMatch((int) $id, 'number');
            }
        }

        if ($mail->fromAddress === '') {
            return null;
        }

        // Unanswered contacts, plus announcements that only inform, which stay open for the whole window.
        $rows = $this->db->fetchAll(
            'SELECT n.id AS id, q.kind AS kind FROM notifications n JOIN employee_emails e ON e.employee_id = n.employee_id JOIN earthquakes q ON q.id = n.earthquake_id'
            . ' WHERE e.address_key = ? AND n.sent_count > 0 AND n.last_sent_at >= ? AND (n.replied_at IS NULL OR (q.kind = ? AND q.replies_wanted = 0))'
            . ' ORDER BY n.last_sent_at DESC, n.id DESC',
            [EmployeeRepository::addressKey($mail->fromAddress), Time::format($this->clock->now()->modify('-' . self::SENDER_DAYS . ' days')), Earthquake::KIND_ANNOUNCEMENT],
        );

        $announcements = 0;

        foreach ($rows as $row) {
            if ($row['kind'] === Earthquake::KIND_ANNOUNCEMENT) {
                $announcements++;
            }
        }

        // Both kinds open: we cannot tell which one the mail answers, so it is left for a person to read.
        if ($announcements > 0 && $announcements < count($rows)) {
            return null;
        }

        return $rows === [] ? null : new ReplyMatch((int) $rows[0]['id'], 'sender');
    }
}
