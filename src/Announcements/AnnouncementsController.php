<?php

declare(strict_types=1);

namespace ReBuji\Announcements;

use DateTimeZone;
use League\Plates\Engine;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use ReBuji\Http\Flash;
use ReBuji\Http\Url;
use ReBuji\Quakes\Board\QuakeBoard;
use ReBuji\Quakes\Earthquake;
use ReBuji\Quakes\EarthquakeRepository;
use ReBuji\Quakes\QuakeHeading;
use ReBuji\Replies\ReplyRepository;
use Slim\Exception\HttpNotFoundException;

/**
 * The announcements sent, apart from the quakes (manual-contact design 7.1 and 7.2), and the result of each (7.3).
 *
 * @author shimomo
 */
final class AnnouncementsController
{
    public function __construct(
        private readonly EarthquakeRepository $earthquakes,
        private readonly QuakeBoard $board,
        private readonly ReplyRepository $replies,
        private readonly Engine $templates,
        private readonly ResponseFactoryInterface $responses,
        private readonly Url $url,
        private readonly Flash $flash,
    ) {
        //
    }

    public function index(ServerRequestInterface $request): ResponseInterface
    {
        $tokyo = new DateTimeZone('Asia/Tokyo');
        $rows = array_map(static fn(array $summary): array => [
            'id' => $summary['announcement']->id,
            'sent' => $summary['announcement']->detectedAt->setTimezone($tokyo)->format('Y-m-d H:i'),
            'subject' => $summary['announcement']->title,
            'repliesWanted' => $summary['announcement']->repliesWanted,
            'total' => $summary['total'],
            // One that only informs counts those who wrote back; nobody was asked to (manual-contact design 7.2).
            'replied' => $summary['announcement']->repliesWanted ? $summary['answered'] : $summary['replied'],
            'noReply' => $summary['total'] - $summary['answered'],
            'failed' => $summary['failed'],
        ], $this->earthquakes->announcementSummaries());

        return $this->respond($this->templates->render('announcements/index', [
            'title' => '連絡',
            'admin' => $request->getAttribute('admin'),
            'rows' => $rows,
        ]));
    }

    /**
     * Who replied to an announcement, or whom one that only informs did not reach (manual-contact design 7.3).
     *
     * @param array<string, string> $args
     */
    public function show(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $announcement = $this->found($request, $args);
        $onlyInforms = $announcement->onlyInforms();

        return $this->respond($this->templates->render('announcements/show', [
            'title' => $announcement->title,
            'admin' => $request->getAttribute('admin'),
            'announcement' => $announcement,
            'heading' => QuakeHeading::heading($announcement),
            'board' => $onlyInforms ? null : $this->board->build($announcement),
            'notice' => $onlyInforms ? $this->board->notice($announcement) : null,
            // Only the people with no reply can have written from somewhere unmatched; one that only informs has none.
            'unmatchedMails' => $onlyInforms ? 0 : $this->replies->countUnmatchedForQuake($announcement->id),
        ]));
    }

    /**
     * Deletes an old announcement's records, as an old quake's (design 6.5): its contacts, the mails sent and the
     * replies go with it. An announcement is never folded into or from, so there are no answers to hand over.
     *
     * @param array<string, string> $args
     */
    public function delete(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $this->earthquakes->delete($this->found($request, $args)->id);
        $this->flash->put('連絡の記録を消しました。');

        return $this->responses->createResponse(302)->withHeader('Location', $this->url->to('/announcements'));
    }

    /**
     * The announcement, or 404: a quake or drill has its pages under /earthquakes.
     *
     * @param array<string, string> $args
     */
    private function found(ServerRequestInterface $request, array $args): Earthquake
    {
        $announcement = $this->earthquakes->find((int) ($args['id'] ?? '0'));

        if ($announcement === null || !$announcement->isAnnouncement()) {
            throw new HttpNotFoundException($request);
        }

        return $announcement;
    }

    private function respond(string $html): ResponseInterface
    {
        $response = $this->responses->createResponse(200);
        $response->getBody()->write($html);

        return $response;
    }
}
