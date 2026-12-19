<?php

declare(strict_types=1);

namespace ReBuji\Announcements;

use League\Plates\Engine;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use ReBuji\Http\Flash;
use ReBuji\Http\Url;
use ReBuji\Text;
use Slim\Exception\HttpNotFoundException;

/**
 * /announcements/templates: the list, and the form to add, edit and delete a template (manual-contact design 4).
 *
 * @author shimomo
 */
final class AnnouncementTemplatesController
{
    public function __construct(
        private readonly AnnouncementTemplateRepository $templates,
        private readonly Engine $views,
        private readonly ResponseFactoryInterface $responses,
        private readonly Url $url,
        private readonly Flash $flash,
    ) {
        //
    }

    public function index(ServerRequestInterface $request): ResponseInterface
    {
        return $this->respond($this->views->render('announcements/templates', [
            'title' => 'テンプレート',
            'admin' => $request->getAttribute('admin'),
            'templates' => $this->templates->all(),
        ]));
    }

    public function create(ServerRequestInterface $request): ResponseInterface
    {
        return $this->form($request, null, '', new AnnouncementDraft('', AnnouncementWording::SAMPLE_BODY, true), []);
    }

    public function store(ServerRequestInterface $request): ResponseInterface
    {
        $input = self::input($request);
        $draft = AnnouncementDraft::fromInput($input);
        $errors = $this->errors($input, $draft, null);

        if ($errors !== []) {
            return $this->form($request, null, self::name($input), $draft, $errors);
        }

        $this->templates->create(self::name($input), $draft->subject, $draft->body, $draft->repliesWanted);
        $this->flash->put('テンプレートを登録しました。');

        return $this->back();
    }

    /**
     * @param array<string, string> $args
     */
    public function edit(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $template = $this->find($request, $args);

        return $this->form($request, $template->id, $template->name, new AnnouncementDraft($template->subject, $template->body, $template->repliesWanted), []);
    }

    /**
     * @param array<string, string> $args
     */
    public function update(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $template = $this->find($request, $args);
        $input = self::input($request);
        $draft = AnnouncementDraft::fromInput($input);
        $errors = $this->errors($input, $draft, $template->id);

        if ($errors !== []) {
            return $this->form($request, $template->id, self::name($input), $draft, $errors);
        }

        $this->templates->update($template->id, self::name($input), $draft->subject, $draft->body, $draft->repliesWanted);
        $this->flash->put('テンプレートを直しました。');

        return $this->back();
    }

    /**
     * @param array<string, string> $args
     */
    public function delete(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $template = $this->find($request, $args);
        $this->templates->delete($template->id);
        $this->flash->put('テンプレートを消しました。');

        return $this->back();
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
     * @param array<array-key, mixed> $input
     */
    private static function name(array $input): string
    {
        return Text::trim(AnnouncementDraft::text($input['name'] ?? null));
    }

    /**
     * @param array<array-key, mixed> $input
     *
     * @return list<string>
     */
    private function errors(array $input, AnnouncementDraft $draft, ?int $exceptId): array
    {
        $name = self::name($input);
        $errors = AnnouncementWording::nameErrors($name);

        if ($errors === [] && $this->templates->nameTaken($name, $exceptId)) {
            $errors[] = 'この名前のテンプレートはもうあります。';
        }

        return [...$errors, ...$draft->errors()];
    }

    /**
     * @param array<string, string> $args
     */
    private function find(ServerRequestInterface $request, array $args): AnnouncementTemplate
    {
        return $this->templates->find((int) ($args['id'] ?? '0')) ?? throw new HttpNotFoundException($request);
    }

    /**
     * @param list<string> $errors
     */
    private function form(ServerRequestInterface $request, ?int $id, string $name, AnnouncementDraft $draft, array $errors): ResponseInterface
    {
        return $this->respond($this->views->render('announcements/template', [
            'title' => 'テンプレート',
            'admin' => $request->getAttribute('admin'),
            'id' => $id,
            'values' => ['name' => $name, 'subject' => $draft->subject, 'body' => $draft->body, 'replies' => $draft->repliesWanted ? 'wanted' : 'notice'],
            'errors' => $errors,
        ]));
    }

    private function respond(string $html): ResponseInterface
    {
        $response = $this->responses->createResponse(200);
        $response->getBody()->write($html);

        return $response;
    }

    private function back(): ResponseInterface
    {
        return $this->responses->createResponse(302)->withHeader('Location', $this->url->to('/announcements/templates'));
    }
}
