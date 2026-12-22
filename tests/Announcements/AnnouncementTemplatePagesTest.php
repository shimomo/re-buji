<?php

declare(strict_types=1);

namespace ReBuji\Tests\Announcements;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use ReBuji\Announcements\AnnouncementTemplate;
use ReBuji\Announcements\AnnouncementTemplateRepository;
use ReBuji\Tests\Support\FrozenClock;
use ReBuji\Tests\Support\TemporaryDirectory;
use ReBuji\Tests\Support\TestApp;

/**
 * @author shimomo
 */
final class AnnouncementTemplatePagesTest extends TestCase
{
    #[Test]
    public function opensANewTemplateWithTheSample(): void
    {
        [$app, $container, $root] = TestApp::installed([ClockInterface::class => new FrozenClock()]);

        try {
            TestApp::logIn($app, $container);
            $body = (string) $app->handle(TestApp::request('GET', '/announcements/templates/new'))->getBody();

            $this->assertStringContainsString('（ここに連絡の内容を書いてください）', $body);
            $this->assertStringContainsString('このメールに返信してください。本文は空のままで構いません。', $body);
            $this->assertStringContainsString('name="replies" value="wanted" checked', $body);
        } finally {
            TemporaryDirectory::remove($root);
        }
    }

    #[Test]
    public function registersATemplate(): void
    {
        [$app, $container, $root] = TestApp::installed([ClockInterface::class => new FrozenClock()]);

        try {
            TestApp::logIn($app, $container);
            $templates = $container->get(AnnouncementTemplateRepository::class);
            assert($templates instanceof AnnouncementTemplateRepository);
            $response = $app->handle(TestApp::request('POST', '/announcements/templates', ['name' => ' 臨時休業 ', 'subject' => '明日は臨時休業します', 'body' => "{名前} さん\r\n明日は休業です。\r\n", 'replies' => 'notice'] + TestApp::csrf($container)));

            $this->assertSame(302, $response->getStatusCode());
            $this->assertSame('/announcements/templates', $response->getHeaderLine('Location'));
            $all = $templates->all();
            $this->assertEquals([new AnnouncementTemplate($all[0]->id, '臨時休業', '明日は臨時休業します', "{名前} さん\n明日は休業です。\n", false)], $all);
            $list = (string) $app->handle(TestApp::request('GET', '/announcements/templates'))->getBody();
            $this->assertStringContainsString('テンプレートを登録しました。', $list);
            $this->assertStringContainsString('知らせるだけ', $list);
        } finally {
            TemporaryDirectory::remove($root);
        }
    }

    #[Test]
    public function refusesQuakePlaceholdersALongNameAndATakenName(): void
    {
        [$app, $container, $root] = TestApp::installed([ClockInterface::class => new FrozenClock()]);

        try {
            TestApp::logIn($app, $container);
            $templates = $container->get(AnnouncementTemplateRepository::class);
            assert($templates instanceof AnnouncementTemplateRepository);
            $templates->create('臨時休業', '明日は臨時休業します', "{名前} さん\n", false);

            $taken = (string) $app->handle(TestApp::request('POST', '/announcements/templates', ['name' => '臨時休業　', 'subject' => '{地震}', 'body' => '  ', 'replies' => 'wanted'] + TestApp::csrf($container)))->getBody();
            $this->assertStringContainsString('この名前のテンプレートはもうあります。', $taken);
            $this->assertStringContainsString('本文は 1〜4000 文字にしてください。', $taken);
            $this->assertStringContainsString('文面に使えない差し込みがあります：{地震}', $taken);

            $blank = (string) $app->handle(TestApp::request('POST', '/announcements/templates', ['name' => '別の名前', 'subject' => '件名', 'body' => '　　', 'replies' => 'wanted'] + TestApp::csrf($container)))->getBody();
            $this->assertStringContainsString('本文は 1〜4000 文字にしてください。', $blank);

            $long = (string) $app->handle(TestApp::request('POST', '/announcements/templates', ['name' => str_repeat('あ', 51), 'subject' => '件名', 'body' => '本文', 'replies' => 'wanted'] + TestApp::csrf($container)))->getBody();
            $this->assertStringContainsString('名前は 1〜50 文字にしてください。', $long);
            $this->assertCount(1, $templates->all());

            $fifty = $app->handle(TestApp::request('POST', '/announcements/templates', ['name' => str_repeat('あ', 50), 'subject' => str_repeat('件', 100), 'body' => '本文', 'replies' => 'wanted'] + TestApp::csrf($container)));
            $this->assertSame(302, $fifty->getStatusCode());
        } finally {
            TemporaryDirectory::remove($root);
        }
    }

    #[Test]
    public function editsAndDeletesATemplate(): void
    {
        [$app, $container, $root] = TestApp::installed([ClockInterface::class => new FrozenClock()]);

        try {
            TestApp::logIn($app, $container);
            $templates = $container->get(AnnouncementTemplateRepository::class);
            assert($templates instanceof AnnouncementTemplateRepository);
            $id = $templates->create('臨時休業', '明日は臨時休業します', "{名前} さん\n", false);

            $form = (string) $app->handle(TestApp::request('GET', '/announcements/templates/' . $id))->getBody();
            $this->assertStringContainsString('value="臨時休業"', $form);
            $this->assertStringContainsString('name="replies" value="notice" checked', $form);

            // Its own name is not taken.
            $updated = $app->handle(TestApp::request('POST', '/announcements/templates/' . $id, ['name' => '臨時休業', 'subject' => '本日は臨時休業します', 'body' => "{名前} さん\n", 'replies' => 'notice'] + TestApp::csrf($container)));
            $this->assertSame(302, $updated->getStatusCode());
            $this->assertSame('本日は臨時休業します', $templates->find($id)?->subject);
            $this->assertStringContainsString('テンプレートを直しました。', (string) $app->handle(TestApp::request('GET', '/announcements/templates'))->getBody());

            $deleted = $app->handle(TestApp::request('POST', '/announcements/templates/' . $id . '/delete', TestApp::csrf($container)));
            $this->assertSame('/announcements/templates', $deleted->getHeaderLine('Location'));
            $this->assertNull($templates->find($id));
            $this->assertStringContainsString('テンプレートを消しました。', (string) $app->handle(TestApp::request('GET', '/announcements/templates'))->getBody());
            $this->assertSame(404, $app->handle(TestApp::request('GET', '/announcements/templates/' . $id))->getStatusCode());
        } finally {
            TemporaryDirectory::remove($root);
        }
    }

    #[Test]
    public function keepsWhatWasTypedWhenAnEditIsRefused(): void
    {
        [$app, $container, $root] = TestApp::installed([ClockInterface::class => new FrozenClock()]);

        try {
            TestApp::logIn($app, $container);
            $templates = $container->get(AnnouncementTemplateRepository::class);
            assert($templates instanceof AnnouncementTemplateRepository);
            $templates->create('臨時休業', '明日は臨時休業します', "{名前} さん\n", false);
            $id = $templates->create('出社の判断', '明日の出社について', "{名前} さん\n", true);

            $refused = $app->handle(TestApp::request('POST', '/announcements/templates/' . $id, ['name' => '臨時休業', 'subject' => '明日は自宅待機です', 'body' => "{名前} さん\n", 'replies' => 'notice'] + TestApp::csrf($container)));
            $body = (string) $refused->getBody();

            $this->assertSame(200, $refused->getStatusCode());
            $this->assertStringContainsString('この名前のテンプレートはもうあります。', $body);
            // The name too: it is what has to be changed.
            $this->assertStringContainsString('name="name" value="臨時休業"', $body);
            $this->assertStringContainsString('value="明日は自宅待機です"', $body);
            $this->assertStringContainsString('name="replies" value="notice" checked', $body);
            // Still the form of this template, not of a new one.
            $this->assertStringContainsString('action="/announcements/templates/' . $id . '"', $body);
            $this->assertEquals(new AnnouncementTemplate($id, '出社の判断', '明日の出社について', "{名前} さん\n", true), $templates->find($id));
        } finally {
            TemporaryDirectory::remove($root);
        }
    }

    #[Test]
    public function findsNoTemplateToChange(): void
    {
        [$app, $container, $root] = TestApp::installed([ClockInterface::class => new FrozenClock()]);

        try {
            TestApp::logIn($app, $container);
            $fields = ['name' => '臨時休業', 'subject' => '明日は臨時休業します', 'body' => "{名前} さん\n", 'replies' => 'notice'];

            $this->assertSame(404, $app->handle(TestApp::request('POST', '/announcements/templates/999', $fields + TestApp::csrf($container)))->getStatusCode());
            $this->assertSame(404, $app->handle(TestApp::request('POST', '/announcements/templates/999/delete', TestApp::csrf($container)))->getStatusCode());
        } finally {
            TemporaryDirectory::remove($root);
        }
    }

    #[Test]
    public function listsWhetherEachAsksForReplies(): void
    {
        [$app, $container, $root] = TestApp::installed([ClockInterface::class => new FrozenClock()]);

        try {
            TestApp::logIn($app, $container);
            $templates = $container->get(AnnouncementTemplateRepository::class);
            assert($templates instanceof AnnouncementTemplateRepository);
            $templates->create('出社の判断', '明日の出社について', "{名前} さん\n", true);
            $templates->create('臨時休業', '明日は臨時休業します', "{名前} さん\n", false);

            $list = (string) $app->handle(TestApp::request('GET', '/announcements/templates'))->getBody();

            preg_match_all('#<td data-label="返信">([^<]*)</td>#', $list, $found);
            $this->assertSame(['返信を求める', '知らせるだけ'], $found[1]);
        } finally {
            TemporaryDirectory::remove($root);
        }
    }
}
