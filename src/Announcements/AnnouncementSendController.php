<?php

declare(strict_types=1);

namespace ReBuji\Announcements;

use League\Plates\Engine;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use ReBuji\Database\Database;
use ReBuji\Employees\Employee;
use ReBuji\Employees\EmployeeRepository;
use ReBuji\Http\Flash;
use ReBuji\Http\Session;
use ReBuji\Http\Url;
use ReBuji\Mail\RateLimit;
use ReBuji\Quakes\EarthquakeRepository;
use ReBuji\Quakes\Notification;
use ReBuji\Quakes\NotificationRepository;
use ReBuji\Settings\Settings;
use ReBuji\Text;

/**
 * Writing an announcement, picking who gets it, checking it on its own page and sending it once (manual-contact
 * design 5.1, 5.2 and 5.4). Sending is done by cron; this only creates the records.
 *
 * @author shimomo
 */
final class AnnouncementSendController
{
    private const string NONCE = 'announcement.nonce';

    private const string SHOWN = 'announcement.recipients';

    public function __construct(
        private readonly EmployeeRepository $employees,
        private readonly AnnouncementTemplateRepository $templates,
        private readonly EarthquakeRepository $earthquakes,
        private readonly NotificationRepository $notifications,
        private readonly RateLimit $rateLimit,
        private readonly Settings $settings,
        private readonly Database $db,
        private readonly Engine $views,
        private readonly ResponseFactoryInterface $responses,
        private readonly Url $url,
        private readonly Flash $flash,
        private readonly Session $session,
        private readonly ClockInterface $clock,
    ) {
        //
    }

    public function create(ServerRequestInterface $request): ResponseInterface
    {
        $id = Text::of($request->getQueryParams()['template'] ?? null);
        $template = ctype_digit($id) ? $this->templates->find((int) $id) : null;
        $draft = $template === null
            ? new AnnouncementDraft('', '', true)
            : new AnnouncementDraft($template->subject, $template->body, $template->repliesWanted);

        return $this->form($request, $draft, RecipientChoice::fromInput([]), []);
    }

    public function back(ServerRequestInterface $request): ResponseInterface
    {
        $input = self::input($request);

        return $this->form($request, AnnouncementDraft::fromInput($input), RecipientChoice::fromInput($input), []);
    }

    public function confirm(ServerRequestInterface $request): ResponseInterface
    {
        $input = self::input($request);
        $draft = AnnouncementDraft::fromInput($input);
        $choice = RecipientChoice::fromInput($input);
        $recipients = $choice->pick($this->active());
        $errors = $this->errors($draft, $choice, $recipients);

        if ($errors !== []) {
            return $this->form($request, $draft, $choice, $errors);
        }

        $nonce = bin2hex(random_bytes(16));
        $this->session->set(self::NONCE, $nonce);
        // Remember who the page lists, so that sending never reaches someone it did not show
        $this->session->set(self::SHOWN, array_map(static fn(Employee $employee): int => $employee->id, $recipients));
        $mails = array_sum(array_map(static fn(Employee $employee): int => count($employee->emails), $recipients));

        return $this->respond($this->views->render('announcements/confirm', [
            'title' => '送る前に確かめる',
            'admin' => $request->getAttribute('admin'),
            'values' => self::values($draft),
            'choice' => $choice,
            'recipients' => array_map(static fn(Employee $employee): array => ['name' => $employee->name, 'department' => $employee->department], $recipients),
            'subject' => AnnouncementWording::fill($draft->subject, $recipients[0]->name),
            'body' => AnnouncementWording::fill($draft->body, $recipients[0]->name),
            'mails' => $mails,
            'limit' => $this->settings->int('hourly_limit'),
            'remaining' => max(0, $this->rateLimit->remaining($this->clock->now())),
            'nonce' => $nonce,
        ]));
    }

    public function store(ServerRequestInterface $request): ResponseInterface
    {
        $input = self::input($request);
        $sent = $input['nonce'] ?? null;
        $expected = $this->session->get(self::NONCE);

        // The mark is checked first so a double submit or a stale confirm page creates nothing
        if (!is_string($sent) || $sent === '' || !is_string($expected) || $expected === '' || !hash_equals($expected, $sent)) {
            $this->flash->put('この連絡はもう送ったか、確かめる画面が古くなっています。連絡の一覧を確かめてください。');

            return $this->redirect('/announcements');
        }

        $shown = self::ids($this->session->get(self::SHOWN));
        $this->session->remove(self::NONCE);
        $this->session->remove(self::SHOWN);
        $draft = AnnouncementDraft::fromInput($input);
        $choice = RecipientChoice::fromInput($input);
        // Only those the confirm page listed and who still match: people added since are left out, people stopped since too
        $recipients = array_values(array_filter(
            $choice->pick($this->active()),
            static fn(Employee $employee): bool => in_array($employee->id, $shown, true),
        ));
        $errors = $this->errors($draft, $choice, $recipients);

        if ($errors !== []) {
            return $this->form($request, $draft, $choice, $errors);
        }

        $id = $this->db->transaction(function () use ($draft, $recipients): int {
            $now = $this->clock->now();
            $id = $this->earthquakes->createAnnouncement($draft->subject, $draft->body, $draft->repliesWanted, $now);

            foreach ($recipients as $employee) {
                $this->notifications->create($id, $employee, [], 0, Notification::PENDING, $now);
            }

            return $id;
        });
        $this->flash->put('連絡を ' . count($recipients) . ' 人に送ります。cron が順に送ります。');

        return $this->redirect('/announcements/' . $id);
    }

    /**
     * @return list<int>
     */
    private static function ids(mixed $stored): array
    {
        return is_array($stored) ? array_values(array_filter($stored, 'is_int')) : [];
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function input(ServerRequestInterface $request): array
    {
        $body = $request->getParsedBody();

        return is_array($body) ? $body : [];
    }

    /**
     * @return array{subject: string, body: string, replies: string}
     */
    private static function values(AnnouncementDraft $draft): array
    {
        return ['subject' => $draft->subject, 'body' => $draft->body, 'replies' => $draft->repliesWanted ? 'wanted' : 'notice'];
    }

    /**
     * @param list<Employee> $recipients
     *
     * @return list<string>
     */
    private function errors(AnnouncementDraft $draft, RecipientChoice $choice, array $recipients): array
    {
        $errors = $draft->errors();

        if ($choice->isEmpty()) {
            $errors[] = '送る相手を選んでください。';
        } elseif ($recipients === []) {
            $errors[] = '選んだ条件に当たる人がいません。';
        }

        return $errors;
    }

    /**
     * @return list<Employee>
     */
    private function active(): array
    {
        return array_values(array_filter($this->employees->all(), static fn(Employee $employee): bool => $employee->active));
    }

    /**
     * @param list<string> $errors
     */
    private function form(ServerRequestInterface $request, AnnouncementDraft $draft, RecipientChoice $choice, array $errors): ResponseInterface
    {
        $active = $this->active();

        return $this->respond($this->views->render('announcements/new', [
            'title' => '新しい連絡',
            'admin' => $request->getAttribute('admin'),
            'templates' => $this->templates->all(),
            'values' => self::values($draft),
            'choice' => $choice,
            'people' => array_map(static fn(Employee $employee): array => ['id' => $employee->id, 'name' => $employee->name, 'department' => $employee->department], $active),
            'departments' => RecipientChoice::departmentsOf($active),
            'regions' => RecipientChoice::regionsOf($active),
            'errors' => $errors,
        ]));
    }

    private function respond(string $html): ResponseInterface
    {
        $response = $this->responses->createResponse(200);
        $response->getBody()->write($html);

        return $response;
    }

    private function redirect(string $path): ResponseInterface
    {
        return $this->responses->createResponse(302)->withHeader('Location', $this->url->to($path));
    }
}
