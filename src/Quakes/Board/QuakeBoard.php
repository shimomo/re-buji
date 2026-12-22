<?php

declare(strict_types=1);

namespace ReBuji\Quakes\Board;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use JmaXml\Earthquake\SeismicIntensity;
use Psr\Clock\ClockInterface;
use ReBuji\Employees\EmployeeRepository;
use ReBuji\Mail\RateLimit;
use ReBuji\Quakes\Earthquake;
use ReBuji\Quakes\EarthquakeRepository;
use ReBuji\Quakes\MatchedCity;
use ReBuji\Quakes\Notification;
use ReBuji\Quakes\NotificationRepository;
use ReBuji\Replies\IncomingMail;
use ReBuji\Replies\ReplyRepository;

/**
 * What the manager screen shows of a quake (design 5.6): who has not replied and why, who needs checking with what
 * they wrote, and who is safe. A person folded into a related quake's contact shows that contact's answer. An
 * announcement that asks for replies is shown the same way; one that only informs, by notice().
 *
 * @author shimomo
 */
final class QuakeBoard
{
    /**
     * Problems first: the reasons in the order an admin should act on them.
     */
    private const array REASON_ORDER = ['failed' => 0, 'auto' => 1, 'sent' => 2, 'pending' => 3, 'other' => 4];

    /**
     * How much of an auto-reply the page shows.
     */
    private const int AUTO_REPLY_CHARS = 200;

    public function __construct(
        private readonly NotificationRepository $notifications,
        private readonly EarthquakeRepository $earthquakes,
        private readonly ReplyRepository $replies,
        private readonly RateLimit $limit,
        private readonly ClockInterface $clock,
        private readonly EmployeeRepository $employees,
    ) {
        //
    }

    /**
     * @return array{noReply: list<BoardRow>, needsCheck: list<BoardRow>, checked: list<BoardRow>, safe: list<BoardRow>, total: int}
     */
    public function build(Earthquake $quake): array
    {
        $board = ['noReply' => [], 'needsCheck' => [], 'checked' => [], 'safe' => [], 'total' => 0];
        $waiting = [];

        foreach ($this->rows($quake, self::reason(...)) as [$contact, $answering, $row, $group]) {
            $board['total']++;

            if ($answering->answer === Notification::NEEDS_CHECK) {
                $board[$answering->checkedAt === null ? 'needsCheck' : 'checked'][] = $row;
            } elseif ($answering->answer === Notification::SAFE) {
                $board['safe'][] = $row;
            } else {
                $waiting[] = ['row' => $row, 'group' => self::REASON_ORDER[$group], 'priority' => $contact->priority];
            }
        }

        usort($waiting, static fn(array $a, array $b): int => [$a['group'], -$a['priority']] <=> [$b['group'], -$b['priority']]);
        $board['noReply'] = array_column($waiting, 'row');

        return $board;
    }

    /**
     * What the result page shows of an announcement that only informs (manual-contact design 5.5 and 7.3): whether it
     * went out, not whether it was answered. Failed, conveyed (it did not go out, but an admin recorded passing it on,
     * by phone for example, or the person wrote back all the same), pending and sent do not overlap; replied counts
     * those who wrote back by mail, sent or not, also when an admin recorded something for them since.
     *
     * @return array{failed: list<BoardRow>, conveyed: list<BoardRow>, pending: list<BoardRow>, sent: list<BoardRow>, replied: list<BoardRow>, total: int}
     */
    public function notice(Earthquake $announcement): array
    {
        $board = ['failed' => [], 'conveyed' => [], 'pending' => [], 'sent' => [], 'replied' => [], 'total' => 0];

        foreach ($this->rows($announcement, self::noticeReason(...)) as [, $answering, $row]) {
            $board['total']++;

            if ($answering->answer !== null && $answering->state !== Notification::SENT) {
                $board['conveyed'][] = $row;
            } elseif ($answering->state === Notification::FAILED) {
                $board['failed'][] = $row;
            } elseif ($answering->state === Notification::PENDING || $answering->state === Notification::HELD) {
                $board['pending'][] = $row;
            } elseif ($answering->state === Notification::SENT) {
                $board['sent'][] = $row;
            }

            if ($row->wroteBack) {
                $board['replied'][] = $row;
            }
        }

        return $board;
    }

    /**
     * Everyone on the board but those skipped, in the order of their contacts: the contact, the one whose answer counts
     * for them, their row, and the group of the reason it gives.
     *
     * @param Closure(Notification, DateTimeImmutable, ?DateTimeImmutable): array{string, string} $reason
     *
     * @return list<array{Notification, Notification, BoardRow, string}>
     */
    private function rows(Earthquake $quake, Closure $reason): array
    {
        $now = $this->clock->now();
        $front = $this->notifications->addressesAtTheFront($now) ?? 1;
        $slots = [];
        $rows = [];
        $contacts = $this->notifications->forEarthquake($quake->id);
        // Each read once for the whole board, never once a person: on MySQL every question is a trip to another server.
        $targets = $this->notifications->foldTargetsFor($quake->id);
        $replies = $this->replies->forEarthquake($quake->id);
        $titles = [];
        $addresses = null;

        foreach ($contacts as $contact) {
            if ($contact->state === Notification::SKIPPED) {
                continue;
            }

            [$answering, $foldedInto] = $this->answering($contact, $targets, $titles);
            $nextSlot = $answering->state === Notification::PENDING ? $this->nextSlot($answering, $now, $front, $slots, $addresses) : null;
            [$text, $group] = $reason($answering, $now, $nextSlot);
            $received = $replies[$answering->id] ?? [];
            [$words, $autoReplies] = self::words($received);
            $note = $answering->proxyNote ?? '';
            // Once the person's own reply decides, the admin's earlier record is no longer what stands.
            $byAdmin = $answering->answerSource === 'proxy';
            $wroteBack = $answering->answerSource === 'mail' || in_array(IncomingMail::REPLY, array_column($received, 'kind'), true);
            $rows[] = [$contact, $answering, new BoardRow(
                $answering->id,
                $contact->employeeName,
                $contact->employeeDepartment,
                self::places($contact->cities),
                $text,
                $answering->repliedAt === null ? null : self::time($answering->repliedAt),
                $note === '' || !$byAdmin ? $words : [...$words, $note],
                $byAdmin && $answering->answeredBy !== null ? $answering->answeredBy . ' さんが代理で記録' : null,
                $foldedInto,
                $autoReplies,
                $wroteBack,
                $wroteBack && $words === [],
                $note === '' || $byAdmin ? null : ($answering->answeredBy ?? '管理者') . ' さんが代理で残したメモ：「' . $note . '」',
            ), $group];
        }

        return $rows;
    }

    /**
     * When the hourly limit lets this person be sent to, or null while they may be now. The sender writes to all of a
     * person's addresses at once and stops at the first person it cannot take, so nobody goes before the person first
     * in line ($front addresses): the earliest is when room for the larger of the two has come back. Each number is
     * asked once per board, and everyone's address count once, at the first person waiting.
     *
     * @param array<int, DateTimeImmutable|null> $slots
     * @param array<int, int>|null $addresses
     */
    private function nextSlot(Notification $contact, DateTimeImmutable $now, int $front, array &$slots, ?array &$addresses): ?DateTimeImmutable
    {
        $addresses ??= $this->employees->addressCounts();
        $own = $contact->employeeId === null ? 1 : max(1, $addresses[$contact->employeeId] ?? 0);
        $mails = max($own, $front);

        if (!array_key_exists($mails, $slots)) {
            $slots[$mails] = $this->limit->nextSlotFor($now, $mails);
        }

        return $slots[$mails];
    }

    /**
     * The contact whose answer counts for this person, and the quake it belongs to when that is another one. Each such
     * quake's title is asked once per board.
     *
     * @param array<int, Notification> $targets the contacts this quake's folded ones were folded into, by id
     * @param array<int, string|null> $titles
     *
     * @return array{Notification, ?string}
     */
    private function answering(Notification $contact, array $targets, array &$titles): array
    {
        if ($contact->state !== Notification::MERGED || $contact->mergedIntoId === null) {
            return [$contact, null];
        }

        $target = $targets[$contact->mergedIntoId] ?? null;

        if ($target === null) {
            return [$contact, null];
        }

        if (!array_key_exists($target->earthquakeId, $titles)) {
            $titles[$target->earthquakeId] = $this->earthquakes->find($target->earthquakeId)?->title;
        }

        return [$target, $titles[$target->earthquakeId]];
    }

    /**
     * @return array{string, string} the reason shown, and its group in REASON_ORDER
     */
    private static function reason(Notification $contact, DateTimeImmutable $now, ?DateTimeImmutable $nextSlot): array
    {
        $sent = $contact->firstSentAt === null ? '' : self::time($contact->firstSentAt) . ' に送信';

        return match (true) {
            $contact->state === Notification::FAILED => ['届かなかった', 'failed'],
            $contact->autoRepliedAt !== null => ['不在の自動応答だけ', 'auto'],
            $contact->state === Notification::SENT => [self::sentReason($contact, $sent), 'sent'],
            $contact->state === Notification::PENDING && $contact->notBefore !== null && $contact->notBefore > $now => ['送信待ち（' . self::time($contact->notBefore) . ' に送る予定）', 'pending'],
            $contact->state === Notification::PENDING && $nextSlot !== null => ['送信待ち（上限のため ' . self::time($nextSlot) . ' 予定）', 'pending'],
            $contact->state === Notification::PENDING => ['送信待ち（次の cron で送ります）', 'pending'],
            $contact->state === Notification::HELD => ['保留（遅れて届いた地震）', 'other'],
            $contact->state === Notification::CANCELLED && $contact->sentCount > 0 => [$sent . '（取消済み）', 'other'],
            $contact->state === Notification::CANCELLED => ['取消のため送っていません', 'other'],
            // A folded contact reaches here only when the contact it was folded into is gone with its quake.
            $contact->state === Notification::MERGED => ['まとめた先の地震の記録を消しました', 'other'],
            default => ['', 'other'],
        };
    }

    private static function sentReason(Notification $contact, string $sent): string
    {
        $reason = $sent;

        if ($contact->sentCount > 1 && $contact->lastSentAt !== null) {
            $reason .= '、' . self::time($contact->lastSentAt) . ' に再送';
        }

        if ($contact->nextSendAt !== null) {
            $reason .= '（次の再送 ' . self::time($contact->nextSendAt) . '）';
        }

        return $reason;
    }

    /**
     * The reason on an announcement that only informs: when it went out, with a mark when an auto-reply says it will not
     * be read for a while. A pending one an admin recorded as passed on is not sent (dueFirstContacts() takes only
     * contacts with no answer). The rest read as on a quake.
     *
     * @return array{string, string} the reason shown, and its group in REASON_ORDER
     */
    private static function noticeReason(Notification $contact, DateTimeImmutable $now, ?DateTimeImmutable $nextSlot): array
    {
        return match (true) {
            $contact->state === Notification::SENT => [
                ($contact->firstSentAt === null ? '' : self::time($contact->firstSentAt) . ' に送信') . ($contact->autoRepliedAt === null ? '' : '（自動応答あり）'),
                'sent',
            ],
            $contact->answerSource === 'proxy' && ($contact->state === Notification::PENDING || $contact->state === Notification::HELD) => ['送っていません（代理で記録したため）', 'pending'],
            default => self::reason($contact, $now, $nextSlot),
        };
    }

    /**
     * What the person wrote, and what their auto-replies said (up to AUTO_REPLY_CHARS each, since they often carry a
     * long signature), both oldest first, from one look at their replies.
     *
     * @param list<array{kind: string, body: string, receivedAt: DateTimeImmutable}> $replies the contact's, oldest first
     *
     * @return array{list<string>, list<string>}
     */
    private static function words(array $replies): array
    {
        $words = [];
        $autoReplies = [];

        foreach ($replies as $reply) {
            if ($reply['kind'] === IncomingMail::REPLY && $reply['body'] !== '') {
                $words[] = $reply['body'];
            } elseif ($reply['kind'] === IncomingMail::AUTO_REPLY && trim($reply['body']) !== '') {
                $text = trim($reply['body']);
                // A mark when cut, so the closing 」 does not suggest the whole notice.
                $autoReplies[] = mb_strlen($text) > self::AUTO_REPLY_CHARS ? mb_substr($text, 0, self::AUTO_REPLY_CHARS) . '…' : $text;
            }
        }

        // A responder answers each resend with the same words; once is enough.
        return [$words, array_values(array_unique($autoReplies))];
    }

    /**
     * @param list<MatchedCity> $cities
     */
    private static function places(array $cities): string
    {
        return implode('、', array_map(static function (MatchedCity $city): string {
            $label = SeismicIntensity::tryFrom($city->intensity ?? '')?->label();

            if ($city->basis === MatchedCity::BASIS_NONE) {
                return $city->place;
            }

            if ($city->notYetReceived) {
                return $city->place . ' ' . ($label ?? SeismicIntensity::FiveLower->label()) . '以上の可能性';
            }

            if ($label === null) {
                return $city->place;
            }

            // A 震度速報 gives an area's intensity, not the city's own; the mail says so in the same words.
            return $city->place . ' ' . $label . ($city->basis === MatchedCity::BASIS_AREA ? '（地域の震度）' : '');
        }, $cities));
    }

    private static function time(DateTimeImmutable $at): string
    {
        return $at->setTimezone(new DateTimeZone('Asia/Tokyo'))->format('G:i');
    }
}
