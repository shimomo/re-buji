<?php

declare(strict_types=1);

namespace ReBuji\Tests\Announcements;

use LogicException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ServerRequestInterface;
use ReBuji\Announcements\AnnouncementTemplateRepository;
use ReBuji\Employees\Cities;
use ReBuji\Employees\EmployeeCity;
use ReBuji\Employees\EmployeeInput;
use ReBuji\Employees\EmployeeRepository;
use ReBuji\Quakes\Notification;
use ReBuji\Settings\Settings;
use ReBuji\Tests\Support\FrozenClock;
use ReBuji\Tests\Support\QuakeRecords;
use ReBuji\Tests\Support\TemporaryDirectory;
use ReBuji\Tests\Support\TestApp;

/**
 * @author shimomo
 */
final class AnnouncementSendPagesTest extends TestCase
{
    private const array NOTICE = ['subject' => '{名前} さんへ：明日は臨時休業します', 'body' => "{名前} さん\r\n\r\n明日は臨時休業します。\r\n", 'replies' => 'notice'];

    /**
     * Three active people (山田 花子 has two addresses) and one stopped.
     *
     * @return array{int, int, int}
     */
    private static function people(ContainerInterface $container): array
    {
        $employees = $container->get(EmployeeRepository::class);
        assert($employees instanceof EmployeeRepository);
        $hanako = $employees->create(new EmployeeInput('山田 花子', '静岡支店', ['hanako@example.com', 'hanako2@example.com'], [new EmployeeCity('2221300', '勤務地')], '', true));
        $ichiro = $employees->create(new EmployeeInput('佐藤 一郎', '本社', ['ichiro@example.com'], [new EmployeeCity('1310100', '')], '', true));
        $jiro = $employees->create(new EmployeeInput('鈴木 二郎', '本社', ['jiro@example.com'], [new EmployeeCity('1310100', '')], '', true));
        $employees->create(new EmployeeInput('停止 三郎', '本社', ['saburo@example.com'], [new EmployeeCity('1310100', '')], '', false));

        return [$hanako, $ichiro, $jiro];
    }

    /**
     * @param array<string, mixed> $fields
     */
    private static function post(ContainerInterface $container, string $path, array $fields): ServerRequestInterface
    {
        return TestApp::request('POST', $path)->withParsedBody($fields + TestApp::csrf($container));
    }

    private static function nonce(string $page): string
    {
        preg_match('/name="nonce" value="([0-9a-f]{32})"/', $page, $found);

        return $found[1] ?? throw new LogicException('No nonce on the page');
    }

    /**
     * Every hidden field of the page, as a browser would post it back (`name[]` becomes a list).
     *
     * @return array<string, string|list<string>>
     */
    private static function hiddenFields(string $page): array
    {
        preg_match_all('/<input type="hidden" name="([^"]+)" value="([^"]*)">/', $page, $found, PREG_SET_ORDER);
        $fields = [];

        foreach ($found as [, $name, $value]) {
            $value = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');

            if (str_ends_with($name, '[]')) {
                $list = $fields[substr($name, 0, -2)] ?? [];
                assert(is_array($list));
                $list[] = $value;
                $fields[substr($name, 0, -2)] = $list;
            } else {
                $fields[$name] = $value;
            }
        }

        return $fields;
    }

    #[Test]
    public function startsFromATemplate(): void
    {
        [$app, $container, $root] = TestApp::installed([ClockInterface::class => new FrozenClock()]);

        try {
            TestApp::logIn($app, $container);
            self::people($container);
            $templates = $container->get(AnnouncementTemplateRepository::class);
            assert($templates instanceof AnnouncementTemplateRepository);
            $id = $templates->create('臨時休業', '{名前} さんへ：明日は臨時休業します', "{名前} さん\n明日は休業です。\n", false);

            $blank = (string) $app->handle(TestApp::request('GET', '/announcements/new'))->getBody();
            $this->assertStringContainsString('href="/announcements/new?template=' . $id . '"', $blank);
            $this->assertStringContainsString('name="replies" value="wanted" checked', $blank);
            $this->assertStringContainsString('name="departments[]" value="静岡支店"', $blank);
            $this->assertStringNotContainsString('停止 三郎', $blank);

            $filled = (string) $app->handle(TestApp::request('GET', '/announcements/new')->withQueryParams(['template' => (string) $id]))->getBody();
            $this->assertStringContainsString('value="{名前} さんへ：明日は臨時休業します"', $filled);
            $this->assertStringContainsString("{名前} さん\n明日は休業です。\n", $filled);
            $this->assertStringContainsString('name="replies" value="notice" checked', $filled);
        } finally {
            TemporaryDirectory::remove($root);
        }
    }

    #[Test]
    public function confirmsEveryoneWhatWasPickedReaches(): void
    {
        [$app, $container, $root] = TestApp::installed([ClockInterface::class => new FrozenClock()]);

        try {
            TestApp::logIn($app, $container);
            self::people($container);
            $tokyo = Cities::find('1310100')?->prefectureCode;
            $this->assertNotNull($tokyo);

            $page = (string) $app->handle(self::post($container, '/announcements/confirm', self::NOTICE + ['departments' => ['静岡支店'], 'prefectures' => [$tokyo]]))->getBody();

            $this->assertStringContainsString('知らせるだけの連絡です。返信の無い人に再送しません。読んだかどうかは分かりません。', $page);
            $this->assertStringContainsString('山田 花子 さんへ：明日は臨時休業します', $page);
            $this->assertStringContainsString('送る相手：3 人', $page);
            $this->assertStringContainsString('鈴木 二郎', $page);
            $this->assertStringNotContainsString('停止 三郎', $page);
            $this->assertMatchesRegularExpression('/送る通数：4 通（1 時間の上限 100 通、いま送れるのは \d+ 通）/', $page);
            $this->assertStringContainsString('送った直後に地震が起きると、上限のため、地震の連絡が遅れることがあります。', $page);
            $this->assertStringContainsString('formaction="/announcements/new"', $page);
        } finally {
            TemporaryDirectory::remove($root);
        }
    }

    #[Test]
    public function refusesNobodyAndQuakePlaceholders(): void
    {
        [$app, $container, $root] = TestApp::installed([ClockInterface::class => new FrozenClock()]);

        try {
            TestApp::logIn($app, $container);
            self::people($container);

            $nobody = (string) $app->handle(self::post($container, '/announcements/confirm', self::NOTICE))->getBody();
            $this->assertStringContainsString('送る相手を選んでください。', $nobody);
            $this->assertStringContainsString('name="subject"', $nobody);

            $employees = $container->get(EmployeeRepository::class);
            assert($employees instanceof EmployeeRepository);
            $employees->create(new EmployeeInput('無所属 四郎', '', ['shiro@example.com'], [new EmployeeCity('1310100', '')], '', true));
            $blank = (string) $app->handle(self::post($container, '/announcements/confirm', self::NOTICE + ['departments' => ['']]))->getBody();
            $this->assertStringContainsString('送る相手を選んでください。', $blank);

            $nobodyThere = (string) $app->handle(self::post($container, '/announcements/confirm', self::NOTICE + ['departments' => ['大阪支店']]))->getBody();
            $this->assertStringContainsString('選んだ条件に当たる人がいません。', $nobodyThere);

            $quakeWords = (string) $app->handle(self::post($container, '/announcements/confirm', ['subject' => '{地震}', 'body' => '本文', 'replies' => 'wanted', 'everyone' => '1']))->getBody();
            $this->assertStringContainsString('文面に使えない差し込みがあります：{地震}', $quakeWords);
        } finally {
            TemporaryDirectory::remove($root);
        }
    }

    #[Test]
    public function goesBackWithWhatWasPicked(): void
    {
        [$app, $container, $root] = TestApp::installed([ClockInterface::class => new FrozenClock()]);

        try {
            TestApp::logIn($app, $container);
            self::people($container);

            $page = (string) $app->handle(self::post($container, '/announcements/new', self::NOTICE + ['departments' => ['静岡支店']]))->getBody();

            $this->assertStringContainsString('value="{名前} さんへ：明日は臨時休業します"', $page);
            $this->assertStringContainsString('name="departments[]" value="静岡支店" checked', $page);
            $this->assertStringContainsString('name="replies" value="notice" checked', $page);
        } finally {
            TemporaryDirectory::remove($root);
        }
    }

    #[Test]
    public function sendsOnceFromTheConfirmPage(): void
    {
        [$app, $container, $root] = TestApp::installed([ClockInterface::class => new FrozenClock()]);

        try {
            TestApp::logIn($app, $container);
            [$hanako, $ichiro] = self::people($container);
            $fields = self::NOTICE + ['employees' => [(string) $hanako, (string) $ichiro]];
            $nonce = self::nonce((string) $app->handle(self::post($container, '/announcements/confirm', $fields))->getBody());

            $sent = $app->handle(self::post($container, '/announcements', $fields + ['nonce' => $nonce]));

            $records = new QuakeRecords($container);
            $summaries = $records->earthquakes->announcementSummaries();
            $this->assertCount(1, $summaries);
            $announcement = $summaries[0]['announcement'];
            $this->assertSame('/announcements/' . $announcement->id, $sent->getHeaderLine('Location'));
            $this->assertSame('{名前} さんへ：明日は臨時休業します', $announcement->title);
            $this->assertSame("{名前} さん\n\n明日は臨時休業します。\n", $announcement->body);
            $this->assertFalse($announcement->repliesWanted);
            $contacts = $records->notifications->forEarthquake($announcement->id);
            $this->assertSame([$hanako, $ichiro], array_map(static fn(Notification $contact): ?int => $contact->employeeId, $contacts));
            $this->assertSame(0, $contacts[0]->priority);
            $this->assertSame(Notification::PENDING, $contacts[0]->state);
            $this->assertSame([], $contacts[0]->cities);
            $this->assertSame('連絡を 2 人に送ります。cron が順に送ります。', TestApp::session($container)->get('flash'));

            $again = $app->handle(self::post($container, '/announcements', $fields + ['nonce' => $nonce]));
            $this->assertSame('/announcements', $again->getHeaderLine('Location'));
            $this->assertCount(1, $records->earthquakes->announcementSummaries());
            $this->assertSame('この連絡はもう送ったか、確かめる画面が古くなっています。連絡の一覧を確かめてください。', TestApp::session($container)->get('flash'));
        } finally {
            TemporaryDirectory::remove($root);
        }
    }

    #[Test]
    public function sendsOnlyToThoseTheConfirmPageShowed(): void
    {
        [$app, $container, $root] = TestApp::installed([ClockInterface::class => new FrozenClock()]);

        try {
            TestApp::logIn($app, $container);
            [, $ichiro, $jiro] = self::people($container);
            $page = (string) $app->handle(self::post($container, '/announcements/confirm', self::NOTICE + ['departments' => ['本社']]))->getBody();
            $this->assertStringContainsString('送る相手：2 人', $page);
            $employees = $container->get(EmployeeRepository::class);
            assert($employees instanceof EmployeeRepository);
            $saburo = null;

            foreach ($employees->all() as $employee) {
                $saburo = $employee->name === '停止 三郎' ? $employee->id : $saburo;
            }

            $this->assertNotNull($saburo);
            $employees->update($saburo, new EmployeeInput('停止 三郎', '本社', ['saburo@example.com'], [new EmployeeCity('1310100', '')], '', true));

            $app->handle(self::post($container, '/announcements', self::hiddenFields($page)));

            $records = new QuakeRecords($container);
            $contacts = $records->notifications->forEarthquake($records->earthquakes->announcementSummaries()[0]['announcement']->id);
            $this->assertSame([$ichiro, $jiro], array_map(static fn(Notification $contact): ?int => $contact->employeeId, $contacts));
            $this->assertSame('連絡を 2 人に送ります。cron が順に送ります。', TestApp::session($container)->get('flash'));
        } finally {
            TemporaryDirectory::remove($root);
        }
    }

    #[Test]
    public function leavesOutPeopleStoppedBeforeSending(): void
    {
        [$app, $container, $root] = TestApp::installed([ClockInterface::class => new FrozenClock()]);

        try {
            TestApp::logIn($app, $container);
            [$hanako, $ichiro, $jiro] = self::people($container);
            $fields = self::NOTICE + ['everyone' => '1'];
            $nonce = self::nonce((string) $app->handle(self::post($container, '/announcements/confirm', $fields))->getBody());
            $employees = $container->get(EmployeeRepository::class);
            assert($employees instanceof EmployeeRepository);
            $employees->update($jiro, new EmployeeInput('鈴木 二郎', '本社', ['jiro@example.com'], [new EmployeeCity('1310100', '')], '', false));

            $app->handle(self::post($container, '/announcements', $fields + ['nonce' => $nonce]));

            $records = new QuakeRecords($container);
            $contacts = $records->notifications->forEarthquake($records->earthquakes->announcementSummaries()[0]['announcement']->id);
            $this->assertSame([$hanako, $ichiro], array_map(static fn(Notification $contact): ?int => $contact->employeeId, $contacts));
        } finally {
            TemporaryDirectory::remove($root);
        }
    }

    #[Test]
    public function warnsWhenTheHourCannotTakeThemAll(): void
    {
        [$app, $container, $root] = TestApp::installed([ClockInterface::class => new FrozenClock()]);

        try {
            TestApp::logIn($app, $container);
            self::people($container);
            $settings = $container->get(Settings::class);
            assert($settings instanceof Settings);
            $settings->save(['hourly_limit' => '2']);

            $page = (string) $app->handle(self::post($container, '/announcements/confirm', self::NOTICE + ['everyone' => '1']))->getBody();

            $this->assertStringContainsString('上限を超える分は、時間をかけて順に送ります。', $page);
        } finally {
            TemporaryDirectory::remove($root);
        }
    }

    #[Test]
    public function saysWhenNobodyCanBeSentTo(): void
    {
        [$app, $container, $root] = TestApp::installed([ClockInterface::class => new FrozenClock()]);

        try {
            TestApp::logIn($app, $container);
            $employees = $container->get(EmployeeRepository::class);
            assert($employees instanceof EmployeeRepository);
            $employees->create(new EmployeeInput('停止 三郎', '本社', ['saburo@example.com'], [new EmployeeCity('1310100', '')], '', false));

            $page = (string) $app->handle(TestApp::request('GET', '/announcements/new'))->getBody();

            $this->assertStringContainsString('送れる従業員がいません。<a href="/employees/new">従業員を追加する</a>', $page);
            $this->assertStringNotContainsString('action="/announcements/confirm"', $page);
        } finally {
            TemporaryDirectory::remove($root);
        }
    }

    #[Test]
    public function sendsWhereNobodyHasADepartment(): void
    {
        [$app, $container, $root] = TestApp::installed([ClockInterface::class => new FrozenClock()]);

        try {
            TestApp::logIn($app, $container);
            $employees = $container->get(EmployeeRepository::class);
            assert($employees instanceof EmployeeRepository);
            $one = $employees->create(new EmployeeInput('山田 花子', '', ['hanako@example.com'], [new EmployeeCity('2221300', '')], '', true));
            $employees->create(new EmployeeInput('佐藤 一郎', '', ['ichiro@example.com'], [new EmployeeCity('1310100', '')], '', true));

            $everyone = (string) $app->handle(self::post($container, '/announcements/confirm', self::NOTICE + ['everyone' => '1']))->getBody();
            $this->assertStringContainsString('送る相手：2 人', $everyone);

            $picked = (string) $app->handle(self::post($container, '/announcements/confirm', self::NOTICE + ['employees' => [(string) $one]]))->getBody();
            $this->assertStringContainsString('送る相手：1 人', $picked);
            $this->assertStringContainsString('山田 花子', $picked);
        } finally {
            TemporaryDirectory::remove($root);
        }
    }

    #[Test]
    public function opensBlankForATemplateThatIsGone(): void
    {
        [$app, $container, $root] = TestApp::installed([ClockInterface::class => new FrozenClock()]);

        try {
            TestApp::logIn($app, $container);
            self::people($container);

            foreach (['999', 'x', '-1'] as $template) {
                $response = $app->handle(TestApp::request('GET', '/announcements/new')->withQueryParams(['template' => $template]));

                $this->assertSame(200, $response->getStatusCode(), $template);
                $this->assertStringContainsString('name="subject" value=""', (string) $response->getBody(), $template);
            }
        } finally {
            TemporaryDirectory::remove($root);
        }
    }

    #[Test]
    public function picksByMunicipality(): void
    {
        [$app, $container, $root] = TestApp::installed([ClockInterface::class => new FrozenClock()]);

        try {
            TestApp::logIn($app, $container);
            self::people($container);
            $employees = $container->get(EmployeeRepository::class);
            assert($employees instanceof EmployeeRepository);
            // In the same prefecture, but not in the municipality picked.
            $employees->create(new EmployeeInput('高橋 五郎', '本社', ['goro@example.com'], [new EmployeeCity('1310200', '')], '', true));

            $page = (string) $app->handle(self::post($container, '/announcements/confirm', self::NOTICE + ['cities' => ['1310100']]))->getBody();

            $this->assertStringContainsString('送る相手：2 人', $page);
            $this->assertStringContainsString('佐藤 一郎', $page);
            $this->assertStringContainsString('鈴木 二郎', $page);
            $this->assertStringNotContainsString('山田 花子', $page);
            $this->assertSame(['1310100'], self::hiddenFields($page)['cities'] ?? null);
        } finally {
            TemporaryDirectory::remove($root);
        }
    }

    #[Test]
    public function sendsNothingWithoutTheMarkOfTheConfirmPage(): void
    {
        [$app, $container, $root] = TestApp::installed([ClockInterface::class => new FrozenClock()]);

        try {
            TestApp::logIn($app, $container);
            self::people($container);
            $records = new QuakeRecords($container);
            $fields = self::NOTICE + ['everyone' => '1'];
            $refused = function (array $mark) use ($app, $container, $records, $fields): void {
                /** @var array<string, mixed> $mark */
                // Each try must say so itself: the last one's words stay until a page shows them.
                TestApp::session($container)->remove('flash');
                $response = $app->handle(self::post($container, '/announcements', $fields + $mark));

                $this->assertSame('/announcements', $response->getHeaderLine('Location'));
                $this->assertSame('この連絡はもう送ったか、確かめる画面が古くなっています。連絡の一覧を確かめてください。', TestApp::session($container)->get('flash'));
                $this->assertSame([], $records->earthquakes->announcementSummaries());
            };

            // Before any confirm page, an empty mark is not the mark that was never given.
            $refused(['nonce' => '']);

            $nonce = self::nonce((string) $app->handle(self::post($container, '/announcements/confirm', $fields))->getBody());
            $refused([]);
            $refused(['nonce' => '']);
            $refused(['nonce' => str_repeat('0', 32)]);
            $refused(['nonce' => [$nonce]]);

            // None of them used the mark up.
            $app->handle(self::post($container, '/announcements', $fields + ['nonce' => $nonce]));
            $this->assertCount(1, $records->earthquakes->announcementSummaries());
        } finally {
            TemporaryDirectory::remove($root);
        }
    }
}
