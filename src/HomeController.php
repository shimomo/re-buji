<?php

declare(strict_types=1);

namespace ReBuji;

use DateTimeZone;
use League\Plates\Engine;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use ReBuji\Config\ConfigFile;
use ReBuji\Employees\EmployeeRepository;
use ReBuji\Feed\FailedTelegrams;
use ReBuji\Http\Url;
use ReBuji\Mail\RateLimit;
use ReBuji\Monitor\Health;
use ReBuji\Quakes\Board\QuakeBoard;
use ReBuji\Quakes\Earthquake;
use ReBuji\Quakes\EarthquakeRepository;
use ReBuji\Quakes\NotificationRepository;
use ReBuji\Quakes\QuakeHeading;
use ReBuji\Replies\ReplyReading;
use ReBuji\Replies\ReplyRepository;
use ReBuji\Settings\Settings;

/**
 * The home page: whether cron is alive and the status URL for monitors.
 *
 * @author shimomo
 */
final class HomeController
{
    public function __construct(
        private readonly Engine $templates,
        private readonly ResponseFactoryInterface $responses,
        private readonly Health $health,
        private readonly ConfigFile $configFile,
        private readonly Url $url,
        private readonly EmployeeRepository $employees,
        private readonly EarthquakeRepository $earthquakes,
        private readonly NotificationRepository $notifications,
        private readonly RateLimit $limit,
        private readonly Settings $settings,
        private readonly SystemState $state,
        private readonly ClockInterface $clock,
        private readonly ReplyRepository $replies,
        private readonly ReplyReading $reading,
        private readonly QuakeBoard $board,
        private readonly FailedTelegrams $failedTelegrams,
    ) {
        //
    }

    public function show(ServerRequestInterface $request): ResponseInterface
    {
        $lastCheck = $this->health->lastCheckedAt();
        $uri = $request->getUri();
        $port = $uri->getPort();
        $token = (string) $this->configFile->load()->get('status.token', '');

        $now = $this->clock->now();
        $tokyo = new DateTimeZone('Asia/Tokyo');
        $gapSince = (string) $this->state->get('feed.gap_since');
        // Everyone waits for the person first in line: the sender stops at the first one the limit cannot take.
        $front = $this->notifications->addressesAtTheFront($now);
        $nextSlot = $front === null ? null : $this->limit->nextSlotFor($now, $front);
        $heldQuakes = $this->earthquakes->countHeld();
        $unmatchedMails = $this->replies->countUnmatched();
        $imapError = (string) $this->state->get('imap.last_error');
        $imapStale = $this->reading->staleWarning($now);
        $mailError = (string) $this->state->get('mail.last_error');
        $waiting = $this->notifications->countWaiting($now);
        $failedTelegrams = self::failedTelegrams($this->failedTelegrams->entries(), $tokyo);
        $unknownCities = $this->employees->unknownCities();
        $smtpMissing = $this->settings->smtp() === null;
        $imapMissing = $this->settings->imap() === null;
        $stale = $this->health->isStale();
        $feedGap = $gapSince === '' ? null : Time::parse($gapSince)->setTimezone($tokyo)->format('n月j日 G時i分');
        // An announcement that only informs has no replies to count: it shows who was reached instead (manual-contact design 7.4).
        $active = array_map(fn(Earthquake $quake): array => [
            'quake' => $quake,
            'heading' => QuakeHeading::heading($quake),
            'basis' => QuakeHeading::basis($quake),
            'board' => $quake->isAnnouncement() && !$quake->repliesWanted ? null : $this->board->build($quake),
            'notice' => $quake->isAnnouncement() && !$quake->repliesWanted ? $this->board->notice($quake) : null,
        ], $this->earthquakes->active($now->modify('-72 hours')));
        $response = $this->responses->createResponse(200);
        $response->getBody()->write($this->templates->render('home', [
            'heldQuakes' => $heldQuakes,
            'unmatchedMails' => $unmatchedMails,
            'smtpMissing' => $smtpMissing,
            'imapMissing' => $imapMissing,
            'imapError' => $imapError,
            'imapStale' => $imapStale,
            'mailError' => $mailError,
            'waiting' => $waiting,
            'nextSlot' => $nextSlot?->setTimezone($tokyo)->format('H:i'),
            'feedGap' => $feedGap,
            'failedTelegrams' => $failedTelegrams,
            'title' => 'ホーム',
            'admin' => $request->getAttribute('admin'),
            'lastCheck' => $lastCheck?->setTimezone($tokyo)->format('Y-m-d H:i'),
            'minutesAgo' => $lastCheck === null ? null : max(0, intdiv($now->getTimestamp() - $lastCheck->getTimestamp(), 60)),
            'stale' => $stale,
            'lastError' => $this->health->lastError(),
            'employeeCounts' => $this->employees->counts(),
            'unknownCities' => $unknownCities,
            'active' => $active,
            // Contact itself may not reach people (design 6.1, 1).
            'stopped' => $lastCheck === null || $stale || $feedGap !== null || $smtpMissing || $imapMissing || $imapError !== '' || $imapStale !== null || $mailError !== '',
            // Things only a person can decide (design 6.1, 3).
            'waitingDecision' => $heldQuakes > 0 || $unmatchedMails > 0 || $unknownCities !== [] || $waiting > 0 || $failedTelegrams !== [],
            'statusUrl' => $uri->getScheme() . '://' . $uri->getHost() . ($port === null ? '' : ':' . $port) . $this->url->to('/status/' . $token),
        ]));

        return $response;
    }

    /**
     * Entries written before telegrams could fail to be read have no kind: they were all fetch failures.
     *
     * @param list<array{kind: string, title: string, url: string, reason: string, at: string}> $entries
     * @return list<array{title: string, at: string, unreadable: bool}>
     */
    private static function failedTelegrams(array $entries, DateTimeZone $tokyo): array
    {
        return array_map(static fn(array $entry): array => [
            'title' => $entry['title'],
            'at' => $entry['at'] === '' ? '' : Time::parse($entry['at'])->setTimezone($tokyo)->format('n月j日 G時i分'),
            'unreadable' => $entry['kind'] === FailedTelegrams::READ,
        ], $entries);
    }
}
