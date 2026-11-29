<?php

declare(strict_types=1);

namespace ReBuji\Quakes;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use ReBuji\Database\Database;
use ReBuji\Employees\Employee;
use ReBuji\Time;

/**
 * One contact per person and earthquake (or drill), with its sending state.
 *
 * @author shimomo
 */
final class NotificationRepository
{
    private const string COLUMNS = 'id, earthquake_id, employee_id, employee_name, employee_department, token, cities, priority, state, not_before, sent_count, first_sent_at, last_sent_at, next_send_at, replied_at, cancel_notice, merged_into_id, answer, answer_source, answered_by, proxy_note, auto_replied_at, checked_at, checked_by';

    public function __construct(private readonly Database $db, private readonly ClockInterface $clock)
    {
        //
    }

    /**
     * @param list<MatchedCity> $cities
     */
    public function create(int $earthquakeId, Employee $employee, array $cities, int $priority, string $state, ?DateTimeImmutable $notBefore, ?int $mergedIntoId = null): int
    {
        $now = Time::format($this->clock->now());
        $this->db->execute(
            'INSERT INTO notifications (earthquake_id, employee_id, employee_name, employee_department, token, cities, priority, state, not_before, sent_count, merged_into_id, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?)',
            [
                $earthquakeId,
                $employee->id,
                $employee->name,
                $employee->department,
                $this->newToken(),
                self::encodeCities($cities),
                $priority,
                $state,
                $notBefore === null ? null : Time::format($notBefore),
                $mergedIntoId,
                $now,
                $now,
            ],
        );

        return $this->db->lastInsertId();
    }

    public function find(int $id): ?Notification
    {
        $row = $this->db->fetchOne('SELECT ' . self::COLUMNS . ' FROM notifications WHERE id = ?', [$id]);

        return $row === null ? null : self::hydrate($row);
    }

    public function findFor(int $earthquakeId, int $employeeId): ?Notification
    {
        $row = $this->db->fetchOne('SELECT ' . self::COLUMNS . ' FROM notifications WHERE earthquake_id = ? AND employee_id = ?', [$earthquakeId, $employeeId]);

        return $row === null ? null : self::hydrate($row);
    }

    /**
     * @return list<Notification>
     */
    public function forEarthquake(int $earthquakeId): array
    {
        return array_map(self::hydrate(...), $this->db->fetchAll('SELECT ' . self::COLUMNS . ' FROM notifications WHERE earthquake_id = ? ORDER BY id', [$earthquakeId]));
    }

    /**
     * The contacts of other quakes folded into this one (design 4).
     *
     * @return list<Notification>
     */
    public function foldedInto(int $targetId): array
    {
        return array_map(self::hydrate(...), $this->db->fetchAll('SELECT ' . self::COLUMNS . ' FROM notifications WHERE merged_into_id = ? AND state = ? ORDER BY id', [$targetId, Notification::MERGED]));
    }

    /**
     * The contacts this quake's folded contacts were folded into, by id, in one question.
     *
     * @return array<int, Notification>
     */
    public function foldTargetsFor(int $earthquakeId): array
    {
        $targets = [];
        $rows = $this->db->fetchAll('SELECT ' . self::COLUMNS . ' FROM notifications WHERE id IN (SELECT merged_into_id FROM notifications WHERE earthquake_id = ? AND state = ?)', [$earthquakeId, Notification::MERGED]);

        foreach ($rows as $row) {
            $target = self::hydrate($row);
            $targets[$target->id] = $target;
        }

        return $targets;
    }

    /**
     * Shows the latest judgement. The priority never drops: it ordered a contact that may already be on its way.
     *
     * @param list<MatchedCity> $cities
     */
    public function updateCities(int $id, array $cities, int $priority): void
    {
        $this->db->execute(
            'UPDATE notifications SET cities = ?, priority = CASE WHEN priority > ? THEN priority ELSE ? END, updated_at = ? WHERE id = ?',
            [self::encodeCities($cities), $priority, $priority, Time::format($this->clock->now()), $id],
        );
    }

    /**
     * Records one more sending (the first, or a resend).
     */
    public function markSent(int $id, DateTimeImmutable $at, ?DateTimeImmutable $nextSendAt): void
    {
        $sentAt = Time::format($at);
        $this->db->execute(
            'UPDATE notifications SET state = ?, sent_count = sent_count + 1, first_sent_at = COALESCE(first_sent_at, ?), last_sent_at = ?, next_send_at = ?, updated_at = ? WHERE id = ?',
            [Notification::SENT, $sentAt, $sentAt, $nextSendAt === null ? null : Time::format($nextSendAt), Time::format($this->clock->now()), $id],
        );
    }

    /**
     * First contacts that may go now: the strongest shaking first, then in registration order (design 5.3). A contact
     * an admin answered before it went out (by phone, say) is not sent: the person needs no asking.
     *
     * @return list<Notification>
     */
    public function dueFirstContacts(DateTimeImmutable $now): array
    {
        return array_map(self::hydrate(...), $this->db->fetchAll(
            'SELECT ' . self::COLUMNS . ' FROM notifications WHERE state = ? AND answer IS NULL AND (not_before IS NULL OR not_before <= ?) ORDER BY priority DESC, employee_id, id',
            [Notification::PENDING, Time::format($now)],
        ));
    }

    /**
     * How many addresses the person first in line has: the contact the sender takes first among those countWaiting()
     * counts (dueFirstContacts() order), skipping people it would skip (deleted or stopped). The sender writes to all of
     * a person's addresses at once and stops at the first person the hourly limit cannot take, so everyone behind waits
     * for them. Null when nobody waits.
     */
    public function addressesAtTheFront(DateTimeImmutable $now): ?int
    {
        $addresses = $this->db->fetchValue(
            'SELECT COUNT(a.id) FROM notifications n JOIN employees p ON p.id = n.employee_id AND p.active = 1 JOIN employee_emails a ON a.employee_id = n.employee_id'
            . ' WHERE n.state = ? AND n.answer IS NULL AND (n.not_before IS NULL OR n.not_before <= ?)'
            . ' GROUP BY n.id, n.priority, n.employee_id ORDER BY n.priority DESC, n.employee_id, n.id LIMIT 1',
            [Notification::PENDING, Time::format($now)],
        );

        return $addresses === null ? null : (int) $addresses;
    }

    public function countWaiting(DateTimeImmutable $now): int
    {
        return (int) $this->db->fetchValue(
            'SELECT COUNT(*) FROM notifications WHERE state = ? AND answer IS NULL AND (not_before IS NULL OR not_before <= ?)',
            [Notification::PENDING, Time::format($now)],
        );
    }

    /**
     * @return list<Notification>
     */
    public function dueCancelNotices(): array
    {
        return array_map(self::hydrate(...), $this->db->fetchAll('SELECT ' . self::COLUMNS . " FROM notifications WHERE cancel_notice = 'pending' ORDER BY id"));
    }

    /**
     * Contacts sent but not answered whose next resend is due.
     *
     * @return list<Notification>
     */
    public function dueResends(DateTimeImmutable $now): array
    {
        return array_map(self::hydrate(...), $this->db->fetchAll(
            'SELECT ' . self::COLUMNS . ' FROM notifications WHERE state = ? AND replied_at IS NULL AND next_send_at IS NOT NULL AND next_send_at <= ? ORDER BY next_send_at, id',
            [Notification::SENT, Time::format($now)],
        ));
    }

    /**
     * An admin chose to send a late quake: its held contacts go out from now on.
     */
    public function release(int $earthquakeId, DateTimeImmutable $now): void
    {
        $at = Time::format($now);
        $this->db->execute(
            'UPDATE notifications SET state = ?, not_before = ?, updated_at = ? WHERE earthquake_id = ? AND state = ?',
            [Notification::PENDING, $at, Time::format($this->clock->now()), $earthquakeId, Notification::HELD],
        );
    }

    /**
     * An admin chose not to send a late quake. People already recorded on their behalf stay, with their record, on
     * the quake's page (a skipped contact is left off it); being answered, they are not sent either way.
     */
    public function dismiss(int $earthquakeId): void
    {
        $this->db->execute(
            'UPDATE notifications SET state = ?, updated_at = ? WHERE earthquake_id = ? AND state = ? AND answer IS NULL',
            [Notification::SKIPPED, Time::format($this->clock->now()), $earthquakeId, Notification::HELD],
        );
    }

    /**
     * Tries a first contact again later (its address was refused for now), behind the others.
     */
    public function postpone(int $id, DateTimeImmutable $until): void
    {
        $this->db->execute('UPDATE notifications SET not_before = ?, updated_at = ? WHERE id = ?', [Time::format($until), Time::format($this->clock->now()), $id]);
    }

    /**
     * Tries a resend again later.
     */
    public function postponeResend(int $id, DateTimeImmutable $until): void
    {
        $this->db->execute('UPDATE notifications SET next_send_at = ?, updated_at = ? WHERE id = ?', [Time::format($until), Time::format($this->clock->now()), $id]);
    }

    /**
     * Records a reply, or an admin's record on the person's behalf. The first answer's time stays, and new words to read
     * clear an earlier "checked". Resends stop.
     *
     * A reply that needs checking is never turned back to safe by a later empty reply, but an admin's record decides:
     * they checked by phone or in person. A reply with words after it needs checking again.
     */
    public function recordAnswer(int $id, string $answer, string $source, ?string $by, ?string $note, DateTimeImmutable $at): void
    {
        // The conditions are decided here: SQLite compares a bound parameter as text, so "? = 1" would never hold.
        // An empty reply leaves an answer that needs checking as it is, and whoever recorded it stays its source.
        [$set, $params] = $source === 'mail' && $answer === Notification::SAFE
            ? [
                ['answer_source = CASE WHEN answer = ? THEN answer_source ELSE ? END', 'answer = CASE WHEN answer = ? THEN answer ELSE ? END'],
                [Notification::NEEDS_CHECK, $source, Notification::NEEDS_CHECK, $answer],
            ]
            : [['answer_source = ?', 'answer = ?'], [$source, $answer]];
        array_push($set, 'replied_at = COALESCE(replied_at, ?)', 'next_send_at = NULL', 'updated_at = ?');
        array_push($params, Time::format($at), Time::format($this->clock->now()));

        if ($source === 'proxy') {
            $set[] = 'answered_by = ?';
            $set[] = 'proxy_note = ?';
            $params[] = $by;
            $params[] = $note;
        }

        if ($answer === Notification::NEEDS_CHECK) {
            $set[] = 'checked_at = NULL';
            $set[] = 'checked_by = NULL';
        }

        $this->db->execute('UPDATE notifications SET ' . implode(', ', $set) . ' WHERE id = ?', [...$params, $id]);
    }

    /**
     * An absence notice came back: not an answer, so resends go on (design 5.2).
     */
    public function recordAutoReply(int $id, DateTimeImmutable $at): void
    {
        $this->db->execute(
            'UPDATE notifications SET auto_replied_at = COALESCE(auto_replied_at, ?), updated_at = ? WHERE id = ? AND answer IS NULL',
            [Time::format($at), Time::format($this->clock->now()), $id],
        );
    }

    public function markChecked(int $id, string $by, DateTimeImmutable $at): void
    {
        $this->db->execute('UPDATE notifications SET checked_at = ?, checked_by = ?, updated_at = ? WHERE id = ?', [Time::format($at), $by, Time::format($this->clock->now()), $id]);
    }

    public function markCancelled(int $id): void
    {
        $this->setState($id, Notification::CANCELLED);
    }

    /**
     * Folds the contact into another person's contact for a related quake (design 4): it is not sent on its own.
     */
    public function markMerged(int $id, int $intoId): void
    {
        $this->db->execute(
            'UPDATE notifications SET state = ?, merged_into_id = ?, updated_at = ? WHERE id = ?',
            [Notification::MERGED, $intoId, Time::format($this->clock->now()), $id],
        );
    }

    public function markFailed(int $id): void
    {
        $this->setState($id, Notification::FAILED);
    }

    public function markSkipped(int $id): void
    {
        $this->setState($id, Notification::SKIPPED);
    }

    public function markCancelNoticeSent(int $id): void
    {
        $this->db->execute("UPDATE notifications SET cancel_notice = 'sent', updated_at = ? WHERE id = ?", [Time::format($this->clock->now()), $id]);
    }

    public function stopResending(int $id): void
    {
        $this->db->execute('UPDATE notifications SET next_send_at = NULL, updated_at = ? WHERE id = ?', [Time::format($this->clock->now()), $id]);
    }

    /**
     * Contacts of other quakes the person has not answered yet, to fold a related quake into (design 4). A contact held
     * for an admin's decision is not one: if the admin chose not to send it, the folded quake would reach nobody.
     *
     * @return list<Notification>
     */
    public function unansweredQuakeContactsOf(int $employeeId, int $exceptEarthquakeId): array
    {
        $rows = $this->db->fetchAll(
            'SELECT ' . self::prefixed('n') . ' FROM notifications n JOIN earthquakes e ON e.id = n.earthquake_id'
            . ' WHERE n.employee_id = ? AND n.earthquake_id <> ? AND e.kind = ? AND e.cancelled_at IS NULL AND n.replied_at IS NULL AND n.state IN (?, ?) ORDER BY n.id',
            [$employeeId, $exceptEarthquakeId, Earthquake::KIND_QUAKE, Notification::PENDING, Notification::SENT],
        );

        return array_map(self::hydrate(...), $rows);
    }

    /**
     * Before a quake is deleted: each answer given to one of its contacts is copied to the contacts of other quakes
     * folded into it, which stop pointing at it. Without this, those people would show no answer once the quake is
     * gone. A contact without an answer hands over only that an auto-reply came back, so the absence still shows; the
     * contacts folded into it keep no answer and keep pointing at it. Read first and written one by one: MySQL cannot
     * update a table that the same statement reads.
     *
     * @return list<array{int, int}> each contact that handed something over, with a contact that received it, so that
     *                               the replies can follow (ReplyRepository::copyShown())
     */
    public function handOverAnswers(int $earthquakeId): array
    {
        $handedOver = [];

        foreach ($this->forEarthquake($earthquakeId) as $contact) {
            if ($contact->answer === null && $contact->autoRepliedAt === null) {
                continue;
            }

            // Not a contact JMA cancelled, which keeps pointing here: its quake was withdrawn.
            $folded = $this->db->fetchAll(
                'SELECT id FROM notifications WHERE merged_into_id = ? AND earthquake_id <> ? AND state = ? ORDER BY id',
                [$contact->id, $earthquakeId, Notification::MERGED],
            );

            foreach ($folded as $row) {
                $id = (int) $row['id'];

                if ($contact->answer === null) {
                    $this->db->execute(
                        'UPDATE notifications SET auto_replied_at = COALESCE(auto_replied_at, ?), updated_at = ? WHERE id = ?',
                        [Time::format($contact->autoRepliedAt), Time::format($this->clock->now()), $id],
                    );
                    $handedOver[] = [$contact->id, $id];

                    continue;
                }

                $this->db->execute(
                    'UPDATE notifications SET answer = ?, answer_source = ?, answered_by = ?, proxy_note = ?, replied_at = ?, checked_at = ?, checked_by = ?, merged_into_id = NULL, updated_at = ? WHERE id = ?',
                    [
                        $contact->answer,
                        $contact->answerSource,
                        $contact->answeredBy,
                        $contact->proxyNote,
                        $contact->repliedAt === null ? null : Time::format($contact->repliedAt),
                        $contact->checkedAt === null ? null : Time::format($contact->checkedAt),
                        $contact->checkedBy,
                        Time::format($this->clock->now()),
                        $id,
                    ],
                );
                $handedOver[] = [$contact->id, $id];
            }
        }

        return $handedOver;
    }

    /**
     * The quake was cancelled (design 4): nothing more goes out for it, people already reached get a short notice, and
     * people folded into it get their own contact for the quake they were folded from.
     */
    public function cancelFor(int $earthquakeId): void
    {
        $now = Time::format($this->clock->now());
        $this->db->execute(
            'UPDATE notifications SET cancel_notice = ?, updated_at = ? WHERE earthquake_id = ? AND sent_count > 0 AND state IN (?, ?)'
            . ' AND EXISTS (SELECT 1 FROM messages m WHERE m.notification_id = notifications.id AND m.sent = 1)',
            ['pending', $now, $earthquakeId, Notification::SENT, Notification::FAILED],
        );
        $this->db->execute(
            'UPDATE notifications SET state = ?, next_send_at = NULL, updated_at = ? WHERE earthquake_id = ? AND state IN (?, ?, ?, ?, ?)',
            [Notification::CANCELLED, $now, $earthquakeId, Notification::PENDING, Notification::HELD, Notification::SENT, Notification::FAILED, Notification::MERGED],
        );
        $this->db->execute(
            'UPDATE notifications SET state = ?, merged_into_id = NULL, not_before = ?, updated_at = ? WHERE state = ? AND merged_into_id IN (SELECT id FROM (SELECT id FROM notifications WHERE earthquake_id = ?) AS cancelled)',
            [Notification::PENDING, $now, $now, Notification::MERGED, $earthquakeId],
        );
    }

    /**
     * The number in the subject that replies are matched by (design 5.1): 8 hex digits, the same for every resend.
     */
    private function newToken(): string
    {
        do {
            $token = bin2hex(random_bytes(4));
        } while ($this->db->fetchValue('SELECT 1 FROM notifications WHERE token = ?', [$token]) !== null);

        return $token;
    }

    private function setState(int $id, string $state): void
    {
        $this->db->execute('UPDATE notifications SET state = ?, next_send_at = NULL, updated_at = ? WHERE id = ?', [$state, Time::format($this->clock->now()), $id]);
    }

    private static function prefixed(string $alias): string
    {
        return implode(', ', array_map(static fn(string $column): string => $alias . '.' . $column, explode(', ', self::COLUMNS)));
    }

    /**
     * @param list<MatchedCity> $cities
     */
    private static function encodeCities(array $cities): string
    {
        return json_encode(array_map(static fn(MatchedCity $city): array => $city->toArray(), $cities), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    /**
     * @return list<MatchedCity>
     */
    private static function decodeCities(string $json): array
    {
        return array_map(MatchedCity::fromArray(...), self::arraysIn(json_decode($json, true)));
    }

    /**
     * @return list<array<array-key, mixed>>
     */
    private static function arraysIn(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, 'is_array')) : [];
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function hydrate(array $row): Notification
    {
        return new Notification(
            (int) $row['id'],
            (int) $row['earthquake_id'],
            $row['employee_id'] === null ? null : (int) $row['employee_id'],
            (string) $row['employee_name'],
            (string) $row['employee_department'],
            (string) $row['token'],
            self::decodeCities((string) $row['cities']),
            (int) $row['priority'],
            (string) $row['state'],
            Time::parseNullable($row['not_before']),
            (int) $row['sent_count'],
            Time::parseNullable($row['first_sent_at']),
            Time::parseNullable($row['last_sent_at']),
            Time::parseNullable($row['next_send_at']),
            Time::parseNullable($row['replied_at']),
            $row['cancel_notice'] === null ? null : (string) $row['cancel_notice'],
            $row['merged_into_id'] === null ? null : (int) $row['merged_into_id'],
            self::nullableText($row['answer']),
            self::nullableText($row['answer_source']),
            self::nullableText($row['answered_by']),
            self::nullableText($row['proxy_note']),
            Time::parseNullable($row['auto_replied_at']),
            Time::parseNullable($row['checked_at']),
            self::nullableText($row['checked_by']),
        );
    }

    private static function nullableText(mixed $value): ?string
    {
        return $value === null ? null : (string) $value;
    }
}
