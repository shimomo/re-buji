<?php

declare(strict_types=1);

namespace ReBuji\Tests\Console;

use Closure;
use DateTimeImmutable;
use Nyholm\Psr7\Response;
use Override;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use ReBuji\Auth\AdminRepository;
use ReBuji\Config\Config;
use ReBuji\Config\ConfigFile;
use ReBuji\Config\Environment;
use ReBuji\Console\ConsoleIo;
use ReBuji\Console\InstallCommand;
use ReBuji\Container;
use ReBuji\Database\Database;
use ReBuji\Install\Crontab;
use ReBuji\Install\WebSide;
use ReBuji\Mail\Imap\Mailbox;
use ReBuji\Mail\Imap\MailboxUnavailable;
use ReBuji\Mail\Imap\RawMail;
use ReBuji\Mail\MailSender;
use ReBuji\Paths;
use ReBuji\Settings\Settings;
use ReBuji\Tests\Support\AnsweringMailbox;
use ReBuji\Tests\Support\ClosedPort;
use ReBuji\Tests\Support\FakeHttpClient;
use ReBuji\Tests\Support\FakeMailbox;
use ReBuji\Tests\Support\FrozenClock;
use ReBuji\Tests\Support\LoopbackHttpClient;
use ReBuji\Tests\Support\RecordingMailSender;
use ReBuji\Tests\Support\TemporaryDirectory;
use ReBuji\Tests\Support\TestApp;

/**
 * bin/console install from start to finish, with mail in memory, the web side answered by the app itself (whose base
 * path is empty, hence https://example.jp) and crontab answered without running it.
 *
 * @author shimomo
 */
final class InstallCommandTest extends TestCase
{
    private const string PHP = '/usr/local/php/8.3/bin/php';

    /**
     * The first admin's name, address and password.
     */
    private const string ADMIN = "管理 太郎\nadmin@example.jp\nlong-enough-pass\n";

    /**
     * The sender's address, the SMTP server, the defaults for port, encryption and user name, the password, and the
     * defaults for the IMAP server, port, encryption and user name.
     */
    private const string MAIL = "anpi@example.jp\nsmtp.example.jp\n\n\n\nsmtp-pass\n\n\n\n\n";

    /**
     * Every 5 minutes (the default), and yes, add the line.
     */
    private const string CRON = "\ny\n";

    private const string ANSWERS = self::ADMIN . self::MAIL . self::CRON;

    #[Test]
    public function installsFromAnswersAlone(): void
    {
        $root = $this->root();
        $dir = TemporaryDirectory::create();

        try {
            $sender = new RecordingMailSender();
            [$code, $io, $calls] = $this->install($root, $this->args($dir), self::ANSWERS, $sender, new AnsweringMailbox($sender));

            $this->assertSame(0, $code, $io->errors());
            $config = $this->config($root);
            $token = $config->get('status.token');
            $this->assertIsString($config->get('installed_at'));
            $this->assertIsString($token);
            $this->assertSame(realpath($dir . '/www'), $config->get('upgrade.public_dir'));
            $this->assertSame(1, $this->admins($root));
            $settings = $this->settings($root);
            $this->assertSame('smtp.example.jp', $settings->get('smtp.host'));
            $this->assertSame('smtp.example.jp', $settings->get('imap.host'));
            $this->assertSame('smtp-pass', $settings->get('smtp.password'));
            $this->assertFileExists($dir . '/www/index.php');
            $this->assertFileExists($dir . '/www/rebuji-root.php');
            $this->assertFileDoesNotExist($root . '/storage/install-key.txt');
            $this->assertSame(['*/5 * * * * ' . self::PHP . ' ' . $root . "/bin/cron.php\n"], $this->written($calls));
            $this->assertStringContainsString('✓ 返信を読めました', $io->output());
            $this->assertStringContainsString('✓ 設置を終えました（しきい値は震度5弱、1 時間に送る上限は 100 通。設定の画面で変えられます）', $io->output());
            $this->assertStringContainsString('✓ cron に足しました', $io->output());
            $this->assertStringContainsString('状態の URL：https://example.jp/status/' . $token, $io->output());
            $this->assertStringNotContainsString('見張りの URL', $io->output());
            $this->assertStringContainsString('ログイン：https://example.jp/', $io->output());
        } finally {
            TemporaryDirectory::remove($root);
            TemporaryDirectory::remove($dir);
        }
    }

    #[Test]
    public function asksOnlyWhatTheSetupFileLeavesOut(): void
    {
        $root = $this->root();
        $dir = TemporaryDirectory::create();

        try {
            $file = $this->setupFile($dir, "REBUJI_DOMAIN=anpi.example.jp\nREBUJI_SMTP_HOST=smtp.example.jp\nREBUJI_SMTP_PORT=465\nREBUJI_SMTP_ENCRYPTION=ssl\n"
                . "REBUJI_SMTP_USERNAME=anpi@example.jp\nREBUJI_MAIL_FROM_ADDRESS=anpi@example.jp\nREBUJI_IMAP_HOST=imap.example.jp\n"
                . "REBUJI_IMAP_PORT=993\nREBUJI_IMAP_ENCRYPTION=ssl\n");
            $sender = new RecordingMailSender();
            // The admin, the SMTP password, the default IMAP user name (the sender's), and cron.
            $input = self::ADMIN . "smtp-pass\n\n" . self::CRON;
            [$code, $io] = $this->install($root, [...$this->args($dir), '--config=' . $file], $input, $sender, new AnsweringMailbox($sender));

            $this->assertSame(0, $code, $io->errors());
            $this->assertStringContainsString('設定ファイルの REBUJI_DOMAIN は Docker だけで使う設定なので、使いません。', $io->output());
            $this->assertStringContainsString('設定ファイルから使います：REBUJI_SMTP_HOST=smtp.example.jp', $io->output());
            $this->assertStringNotContainsString('  サーバー名', $io->output());
            $this->assertStringNotContainsString('  ポート', $io->output());
            $this->assertStringNotContainsString('  暗号化', $io->output());
            $this->assertStringNotContainsString('  送信元のアドレス', $io->output());
            $this->assertStringContainsString('  パスワード：', $io->output());
            $this->assertStringContainsString('  ユーザー名 [送信と同じ]：', $io->output());
            $settings = $this->settings($root);
            $this->assertSame('465', $settings->get('smtp.port'));
            $this->assertSame('imap.example.jp', $settings->get('imap.host'));
            $this->assertStringNotContainsString('消してください', $io->output());
        } finally {
            TemporaryDirectory::remove($root);
            TemporaryDirectory::remove($dir);
        }
    }

    #[Test]
    public function asksEveryQuestionBeforeWaitingForTheReply(): void
    {
        $root = $this->root();
        $dir = TemporaryDirectory::create();

        try {
            $sender = new RecordingMailSender();
            [$code, $io] = $this->install($root, $this->args($dir), self::ANSWERS, $sender, new AnsweringMailbox($sender));

            $this->assertSame(0, $code, $io->errors());
            $output = $io->output();
            $waiting = strpos($output, '返信を待っています');
            $interval = strpos($output, 'cron を何分ごとに');
            $adding = strpos($output, '設置を終えたら、この行を');
            $read = strpos($output, '✓ 返信を読めました');
            $this->assertIsInt($waiting);
            $this->assertIsInt($interval);
            $this->assertIsInt($adding);
            $this->assertIsInt($read);
            $this->assertLessThan($waiting, $interval);
            $this->assertLessThan($waiting, $adding);
            $afterTheReply = substr($output, $read);
            $this->assertStringNotContainsString('[y/N]', $afterTheReply);
            $this->assertStringNotContainsString('[Y/n]', $afterTheReply);
            $this->assertStringNotContainsString('[5]', $afterTheReply);
        } finally {
            TemporaryDirectory::remove($root);
            TemporaryDirectory::remove($dir);
        }
    }

    #[Test]
    public function finishesOnlyAfterTheReplyIsRead(): void
    {
        $root = $this->root();
        $dir = TemporaryDirectory::create();

        try {
            [$code, $io, $calls, $slept] = $this->install($root, $this->args($dir), self::ANSWERS . "n\n", new RecordingMailSender(), new FakeMailbox());

            $this->assertSame(1, $code);
            $this->assertStringContainsString('返信を読めていないので、設置を終えていません。同じコマンドで、続きから流せます。', $io->errors());
            $this->assertNull($this->config($root)->get('installed_at'));
            $this->assertSame([], $this->written($calls));
            $this->assertSame(300, $slept);
        } finally {
            TemporaryDirectory::remove($root);
            TemporaryDirectory::remove($dir);
        }
    }

    #[Test]
    public function waitsAnotherFiveMinutesWhenAsked(): void
    {
        $root = $this->root();
        $dir = TemporaryDirectory::create();

        try {
            $sender = new RecordingMailSender();
            $mailbox = new AnsweringMailbox($sender);
            $mailbox->answering = false;
            $answerLater = static function (int $slept) use ($mailbox): void {
                if ($slept > 300) {
                    $mailbox->answering = true;
                }
            };
            // Enter at "もう少し待ちますか？" waits again.
            [$code, $io] = $this->install($root, $this->args($dir), self::ANSWERS . "\n", $sender, $mailbox, onSleep: $answerLater);

            $this->assertSame(0, $code, $io->errors());
            $this->assertSame(1, substr_count($io->output(), 'もう少し待ちますか？'));
            $this->assertSame(2, substr_count($io->output(), 'テストメールに返信してください。返信を待っています（5 分まで）…'));
        } finally {
            TemporaryDirectory::remove($root);
            TemporaryDirectory::remove($dir);
        }
    }

    #[Test]
    public function showsTheTimeLeftWhileWaitingForTheReply(): void
    {
        $root = $this->root();
        $dir = TemporaryDirectory::create();

        try {
            $sender = new RecordingMailSender();
            $mailbox = new AnsweringMailbox($sender);
            $mailbox->answering = false;
            $answerLater = static function (int $slept) use ($mailbox): void {
                if ($slept > 130) {
                    $mailbox->answering = true;
                }
            };
            [$code, $io] = $this->install($root, $this->args($dir), self::ANSWERS, $sender, $mailbox, onSleep: $answerLater);

            $this->assertSame(0, $code, $io->errors());
            $this->assertStringContainsString('  まだ届いていません（あと 4 分待ちます）', $io->output());
            $this->assertStringContainsString('  まだ届いていません（あと 3 分待ちます）', $io->output());
            $this->assertStringNotContainsString('あと 2 分待ちます', $io->output());
        } finally {
            TemporaryDirectory::remove($root);
            TemporaryDirectory::remove($dir);
        }
    }

    #[Test]
    public function startsTheTimeLeftAgainOnEveryRound(): void
    {
        $root = $this->root();
        $dir = TemporaryDirectory::create();

        try {
            $sender = new RecordingMailSender();
            $mailbox = new AnsweringMailbox($sender);
            $mailbox->answering = false;
            // The first five minutes pass without a reply; it comes 70 seconds into the second round.
            $answerLater = static function (int $slept) use ($mailbox): void {
                if ($slept > 370) {
                    $mailbox->answering = true;
                }
            };
            [$code, $io] = $this->install($root, $this->args($dir), self::ANSWERS . "\n", $sender, $mailbox, onSleep: $answerLater);

            $this->assertSame(0, $code, $io->errors());
            $this->assertSame(2, substr_count($io->output(), '  まだ届いていません（あと 4 分待ちます）'));
            $this->assertStringNotContainsString('あと 0 分', $io->output());
        } finally {
            TemporaryDirectory::remove($root);
            TemporaryDirectory::remove($dir);
        }
    }

    #[Test]
    public function looksWithANewMailboxAfterTheConnectionDrops(): void
    {
        $root = $this->root();
        $dir = TemporaryDirectory::create();

        try {
            $sender = new RecordingMailSender();
            $answering = new AnsweringMailbox($sender);
            $made = 0;
            // Made for the mail step, for the first round of the wait (whose connection drops), and for the second.
            $mailbox = static function () use (&$made, $answering): Mailbox {
                if (++$made !== 2) {
                    return $answering;
                }

                $dropped = new FakeMailbox();
                $dropped->unavailable = true;

                return $dropped;
            };
            // Enter at "もう少し待ちますか？" waits again.
            [$code, $io] = $this->install($root, $this->args($dir), self::ANSWERS . "\n", $sender, $mailbox);

            $this->assertSame(0, $code, $io->errors());
            $this->assertSame(1, substr_count($io->output(), '✕ 返信を読めませんでした'));
        } finally {
            TemporaryDirectory::remove($root);
            TemporaryDirectory::remove($dir);
        }
    }

    #[Test]
    public function stopsWaitingWhenTheInputHasEnded(): void
    {
        $root = $this->root();
        $dir = TemporaryDirectory::create();

        try {
            // Nothing is left to answer "もう少し待ちますか？", so waiting again would never stop.
            $endless = function (int $slept): void {
                if ($slept > 300) {
                    $this->fail('Kept waiting after the input had ended.');
                }
            };
            [$code, $io, , $slept] = $this->install($root, $this->args($dir), self::ANSWERS, new RecordingMailSender(), new FakeMailbox(), onSleep: $endless);

            $this->assertSame(1, $code);
            $this->assertStringContainsString('返信を読めていないので、設置を終えていません。同じコマンドで、続きから流せます。', $io->errors());
            $this->assertSame(300, $slept);
            $this->assertNull($this->config($root)->get('installed_at'));
        } finally {
            TemporaryDirectory::remove($root);
            TemporaryDirectory::remove($dir);
        }
    }

    #[Test]
    public function reportsAMailboxThatFailsDuringTheWait(): void
    {
        $root = $this->root();
        $dir = TemporaryDirectory::create();

        try {
            // The mail step's log-in works; every look for the reply after it fails.
            $mailbox = new class () implements Mailbox {
                private int $asked = 0;

                #[Override]
                public function unseen(DateTimeImmutable $since, int $limit): iterable
                {
                    return $this->look();
                }

                #[Override]
                public function answersTo(DateTimeImmutable $since, string $messageId, string $token, int $limit): iterable
                {
                    return $this->look();
                }

                #[Override]
                public function markSeen(RawMail $mail): void
                {
                    //
                }

                /**
                 * @return list<RawMail>
                 */
                private function look(): array
                {
                    if ($this->asked++ > 0) {
                        throw new MailboxUnavailable('Connection reset');
                    }

                    return [];
                }
            };
            [$code, $io] = $this->install($root, $this->args($dir), self::ANSWERS . "n\n", new RecordingMailSender(), $mailbox);

            $this->assertSame(1, $code);
            $this->assertStringContainsString('✕ 返信を読めませんでした：Connection reset', $io->output());
            $this->assertStringContainsString('もう少し待ちますか？', $io->output());
            $this->assertNull($this->config($root)->get('installed_at'));
        } finally {
            TemporaryDirectory::remove($root);
            TemporaryDirectory::remove($dir);
        }
    }

    #[Test]
    public function continuesFromWhereItStoppedWithoutASecondAdmin(): void
    {
        $root = $this->root();
        $dir = TemporaryDirectory::create();

        try {
            [$code] = $this->install($root, $this->args($dir), self::ANSWERS . "n\n", new RecordingMailSender(), new FakeMailbox());
            $this->assertSame(1, $code);

            $sender = new RecordingMailSender();
            // Without --public; every mail question and the interval by Enter (the password kept), then cron.
            $args = ['--url=https://example.jp', '--php=' . self::PHP];
            [$code, $io] = $this->install($root, $args, str_repeat("\n", 11) . "y\n", $sender, new AnsweringMailbox($sender));

            $this->assertSame(0, $code, $io->errors());
            $public = realpath($dir . '/www');
            $this->assertIsString($public);
            $this->assertStringContainsString('最初の管理者：管理 太郎（admin@example.jp）はもういます', $io->output());
            $this->assertStringContainsString('✓ ' . $public . ' に公開するファイルを置きました', $io->output());
            $this->assertStringContainsString('  パスワード [前のまま]：', $io->output());
            $this->assertSame(1, $this->admins($root));
            $this->assertIsString($this->config($root)->get('installed_at'));
            $this->assertSame('smtp-pass', $this->settings($root)->get('smtp.password'));
        } finally {
            TemporaryDirectory::remove($root);
            TemporaryDirectory::remove($dir);
        }
    }

    #[Test]
    public function asksForTheMailAgainAfterAFailure(): void
    {
        $root = $this->root();
        $dir = TemporaryDirectory::create();

        try {
            $sender = new RecordingMailSender();
            $answering = new AnsweringMailbox($sender);
            $made = 0;
            // The first mailbox is made with the first answers and cannot log in; the ones made after it can.
            $mailbox = static function () use (&$made, $answering): Mailbox {
                if ($made++ > 0) {
                    return $answering;
                }

                $failing = new FakeMailbox();
                $failing->unavailable = true;

                return $failing;
            };
            // Asked again, Enter alone keeps each answer before (the password too).
            $input = self::ADMIN . self::MAIL . str_repeat("\n", 10) . self::CRON;
            [$code, $io] = $this->install($root, $this->args($dir), $input, $sender, $mailbox);

            $this->assertSame(0, $code, $io->errors());
            $this->assertStringContainsString('メールを受信できませんでした：', $io->errors());
            $this->assertSame(1, substr_count($io->output(), '✓ 返信用のメールボックスにログインできました'));
        } finally {
            TemporaryDirectory::remove($root);
            TemporaryDirectory::remove($dir);
        }
    }

    #[Test]
    public function stopsWhenTheSetupFileHoldsEveryMailValueAndTheyFail(): void
    {
        $root = $this->root();
        $dir = TemporaryDirectory::create();

        try {
            $file = $this->setupFile($dir, "REBUJI_SMTP_HOST=smtp.example.jp\nREBUJI_SMTP_PORT=587\nREBUJI_SMTP_ENCRYPTION=starttls\n"
                . "REBUJI_SMTP_USERNAME=anpi@example.jp\nREBUJI_SMTP_PASSWORD=smtp-pass\nREBUJI_MAIL_FROM_ADDRESS=anpi@example.jp\n"
                . "REBUJI_MAIL_FROM_NAME=安否確認\nREBUJI_IMAP_HOST=imap.example.jp\nREBUJI_IMAP_PORT=993\nREBUJI_IMAP_ENCRYPTION=ssl\n"
                . "REBUJI_IMAP_USERNAME=anpi@example.jp\nREBUJI_IMAP_PASSWORD=imap-pass\n");
            $mailbox = new FakeMailbox();
            $mailbox->unavailable = true;
            [$code, $io] = $this->install($root, [...$this->args($dir), '--config=' . $file], self::ADMIN, new RecordingMailSender(), $mailbox);

            $this->assertSame(1, $code);
            $this->assertStringContainsString('設定ファイルの値を直して、もう一度流してください。', $io->errors());
            $this->assertNull($this->config($root)->get('installed_at'));

            foreach (['smtp-pass', 'imap-pass'] as $password) {
                $this->assertStringNotContainsString($password, $io->output() . $io->errors());
            }
        } finally {
            TemporaryDirectory::remove($root);
            TemporaryDirectory::remove($dir);
        }
    }

    #[Test]
    public function stopsBeforeAnyQuestionWhenTheUrlDoesNotReachThisCopy(): void
    {
        $root = $this->root();
        $dir = TemporaryDirectory::create();

        try {
            $overrides = [ClientInterface::class => new FakeHttpClient(404, [], false)];
            [$code, $io] = $this->install($root, $this->args($dir), self::ANSWERS, new RecordingMailSender(), new FakeMailbox(), $overrides);

            $this->assertSame(1, $code);
            $this->assertStringContainsString('（状態 404）', $io->errors());
            $this->assertStringNotContainsString('を開く URL', $io->output());
            $this->assertStringNotContainsString('最初の管理者', $io->output());
            $this->assertNull($this->config($root)->get('installed_at'));
        } finally {
            TemporaryDirectory::remove($root);
            TemporaryDirectory::remove($dir);
        }
    }

    #[Test]
    public function refusesAPublicDirectoryWithOtherFiles(): void
    {
        $root = $this->root();
        $dir = TemporaryDirectory::create();

        try {
            mkdir($dir . '/www');
            file_put_contents($dir . '/www/index.html', 'the host placed this');
            [$code, $io] = $this->install($root, $this->args($dir), self::ANSWERS, new RecordingMailSender(), new FakeMailbox());

            $this->assertSame(1, $code);
            $this->assertStringContainsString('にほかのファイルがあります（index.html）', $io->errors());
            $this->assertFileDoesNotExist($root . '/storage/config.php');
            $this->assertSame('the host placed this', file_get_contents($dir . '/www/index.html'));
            $this->assertFileDoesNotExist($dir . '/www/rebuji-root.php');
        } finally {
            TemporaryDirectory::remove($root);
            TemporaryDirectory::remove($dir);
        }
    }

    #[Test]
    public function refusesAnInstalledCopyDockerAndUnknownArguments(): void
    {
        $root = $this->root();
        $dir = TemporaryDirectory::create();

        try {
            (new ConfigFile($root . '/storage/config.php'))->save(new Config(['installed_at' => '2026-11-05T03:00:00Z']));
            [$code, $io] = $this->install($root, $this->args($dir), self::ANSWERS, new RecordingMailSender(), new FakeMailbox());

            $this->assertSame(1, $code);
            $this->assertStringContainsString("sh '" . $root . "/bin/upgrade.sh'", $io->errors());
            $this->assertStringContainsString('状態の URL は、ログインしたホーム画面の「見張り（状態の URL）」に出ています。', $io->errors());

            $docker = new Environment(['REBUJI_ENV_CONFIG' => '1']);
            [$code, $io] = $this->install($root, $this->args($dir), self::ANSWERS, new RecordingMailSender(), new FakeMailbox(), env: $docker);

            $this->assertSame(1, $code);
            $this->assertStringContainsString('Docker では使いません', $io->errors());

            [$code, $io] = $this->install($root, ['--yes'], '', new RecordingMailSender(), new FakeMailbox());

            $this->assertSame(2, $code);
            $this->assertStringContainsString('使い方：console install', $io->errors());
        } finally {
            TemporaryDirectory::remove($root);
            TemporaryDirectory::remove($dir);
        }
    }

    #[Test]
    public function tellsHowToRegisterCronWithoutCrontab(): void
    {
        $root = $this->root();
        $dir = TemporaryDirectory::create();

        try {
            $sender = new RecordingMailSender();
            [$code, $io] = $this->install($root, $this->args($dir), self::ADMIN . self::MAIL, $sender, new AnsweringMailbox($sender), listed: [127, '', '']);

            $this->assertSame(0, $code, $io->errors());
            $this->assertStringNotContainsString('cron を何分ごとに', $io->output());
            $this->assertStringContainsString('cron に次の行を登録してください（サーバーの管理画面か crontab -e で）：', $io->output());
            $this->assertStringContainsString('  */5 * * * * ' . self::PHP . ' ' . $root . '/bin/cron.php', $io->output());
            $this->assertStringContainsString('  間隔は、管理画面で選べるいちばん短いものにしてください。', $io->output());
            $this->assertStringNotContainsString('1 分ごとにできるサーバーなら、1 分ごとにしてください。', $io->output());
        } finally {
            TemporaryDirectory::remove($root);
            TemporaryDirectory::remove($dir);
        }
    }

    #[Test]
    public function tellsWhyCrontabCannotBeUsed(): void
    {
        $cases = [
            '✕ cron に足せませんでした：この PHP では proc_open が止められているため、crontab を動かせません。' => ['crontabRuns' => false],
            '✕ cron に足せませんでした：crontab が見つかりません。' => ['listed' => [127, '', '']],
        ];

        foreach ($cases as $reason => $crontab) {
            $root = $this->root();
            $dir = TemporaryDirectory::create();

            try {
                // No cron question comes, so only the admin and the mail are answered.
                $sender = new RecordingMailSender();
                [$code, $io, $calls] = $this->install($root, $this->args($dir), self::ADMIN . self::MAIL, $sender, new AnsweringMailbox($sender), ...$crontab);
                $manual = strpos($io->output(), 'cron に次の行を登録してください');

                $this->assertSame(0, $code, $io->errors());
                $this->assertStringNotContainsString('cron を何分ごとに', $io->output());
                $this->assertNotFalse($manual, $reason);
                $this->assertStringContainsString($reason, $io->output());
                $this->assertLessThan($manual, (int) strpos($io->output(), $reason));
                $this->assertSame([], $this->written($calls), $reason);
            } finally {
                TemporaryDirectory::remove($root);
                TemporaryDirectory::remove($dir);
            }
        }
    }

    #[Test]
    public function leavesCrontabAloneUnlessAnsweredYes(): void
    {
        // Enter alone is no.
        foreach (['n', ''] as $answer) {
            $root = $this->root();
            $dir = TemporaryDirectory::create();

            try {
                $sender = new RecordingMailSender();
                [$code, $io, $calls] = $this->install($root, $this->args($dir), self::ADMIN . self::MAIL . "1\n" . $answer . "\n", $sender, new AnsweringMailbox($sender));

                $this->assertSame(0, $code, $io->errors());
                $this->assertSame([], $this->written($calls));
                $this->assertStringContainsString('  * * * * * ' . self::PHP . ' ', $io->output());
            } finally {
                TemporaryDirectory::remove($root);
                TemporaryDirectory::remove($dir);
            }
        }
    }

    #[Test]
    public function stillFinishesWhenCrontabCannotBeWritten(): void
    {
        $root = $this->root();
        $dir = TemporaryDirectory::create();

        try {
            $sender = new RecordingMailSender();
            [$code, $io] = $this->install($root, $this->args($dir), self::ANSWERS, $sender, new AnsweringMailbox($sender), written: [1, '', 'errors in crontab file']);

            $this->assertSame(0, $code, $io->errors());
            $this->assertIsString($this->config($root)->get('installed_at'));
            $this->assertStringContainsString('✕ cron に足せませんでした：errors in crontab file', $io->output());
            $this->assertStringContainsString('cron に次の行を登録してください', $io->output());
        } finally {
            TemporaryDirectory::remove($root);
            TemporaryDirectory::remove($dir);
        }
    }

    #[Test]
    public function addsTheCronLineBeforeMarkingTheCopyInstalled(): void
    {
        $root = $this->root();
        $dir = TemporaryDirectory::create();

        try {
            $sender = new RecordingMailSender();
            /** @var list<bool> $marked whether the copy was marked installed, each time crontab - ran */
            $marked = [];
            $onWrite = function () use (&$marked, $root): void {
                $marked[] = $this->config($root)->get('installed_at') !== null;
            };
            [$code, $io] = $this->install($root, $this->args($dir), self::ANSWERS, $sender, new AnsweringMailbox($sender), onWrite: $onWrite);

            $this->assertSame(0, $code, $io->errors());
            $this->assertSame([false], $marked);
            $this->assertIsString($this->config($root)->get('installed_at'));
        } finally {
            TemporaryDirectory::remove($root);
            TemporaryDirectory::remove($dir);
        }
    }

    #[Test]
    public function readsNothingFromTheDatabaseOnceTheCopyIsMarked(): void
    {
        $root = $this->root();
        $dir = TemporaryDirectory::create();

        try {
            // Gone after the cron line is written: the end must already hold what it prints.
            $sender = new RecordingMailSender();
            $onWrite = function () use ($root): void {
                Database::fromConfig($this->config($root), new Paths($root))->execute('DROP TABLE settings');
            };
            [$code, $io] = $this->install($root, $this->args($dir), self::ANSWERS, $sender, new AnsweringMailbox($sender), onWrite: $onWrite);

            $this->assertSame(0, $code, $io->errors());
            $this->assertIsString($this->config($root)->get('installed_at'));
            $this->assertStringContainsString('✓ 設置を終えました（しきい値は震度5弱、1 時間に送る上限は 100 通。設定の画面で変えられます）', $io->output());
            $this->assertStringContainsString('状態の URL：https://example.jp/status/', $io->output());
        } finally {
            TemporaryDirectory::remove($root);
            TemporaryDirectory::remove($dir);
        }
    }

    #[Test]
    public function tellsHowToContinueWhenTheLastStepFails(): void
    {
        $cases = ['DELETE FROM admins' => '管理者がいません', 'DROP TABLE admins' => 'データベースにつなげません'];

        foreach ($cases as $sql => $failure) {
            $root = $this->root();
            $dir = TemporaryDirectory::create();

            try {
                $sender = new RecordingMailSender();
                $onWrite = function () use ($root, $sql): void {
                    Database::fromConfig($this->config($root), new Paths($root))->execute($sql);
                };
                [$code, $io, $calls] = $this->install($root, $this->args($dir), self::ANSWERS, $sender, new AnsweringMailbox($sender), onWrite: $onWrite);

                $this->assertSame(1, $code, $sql);
                $this->assertNull($this->config($root)->get('installed_at'), $sql);
                $this->assertCount(1, $this->written($calls), $sql);
                $this->assertStringContainsString($failure, $io->errors(), $sql);
                $this->assertStringContainsString('まだ設置を終えていません。直してから同じコマンドをもう一度流すと、続きから進みます。', $io->errors(), $sql);
                $this->assertStringContainsString('cron の行は、設置を終えるまで何もしません。もう一度流しても、二重には足しません。', $io->errors(), $sql);
                // After FinishStep's own words, which name what to fix.
                $this->assertLessThan((int) strpos($io->errors(), 'まだ設置を終えていません'), (int) strpos($io->errors(), $failure), $sql);
                $this->assertStringNotContainsString('✓ 設置を終えました', $io->output());
            } finally {
                TemporaryDirectory::remove($root);
                TemporaryDirectory::remove($dir);
            }
        }
    }

    #[Test]
    public function saysNothingOfTheCronLineWhenNoneWasAdded(): void
    {
        $root = $this->root();
        $dir = TemporaryDirectory::create();

        try {
            $sender = new RecordingMailSender();
            $onWrite = function () use ($root): void {
                Database::fromConfig($this->config($root), new Paths($root))->execute('DELETE FROM admins');
            };
            [$code, $io] = $this->install($root, $this->args($dir), self::ANSWERS, $sender, new AnsweringMailbox($sender), written: [1, '', 'crontab: permission denied'], onWrite: $onWrite);

            $this->assertSame(1, $code);
            $this->assertStringContainsString('✕ cron に足せませんでした：crontab: permission denied', $io->output());
            $this->assertStringContainsString('まだ設置を終えていません。直してから同じコマンドをもう一度流すと、続きから進みます。', $io->errors());
            $this->assertStringNotContainsString('cron の行は、設置を終えるまで何もしません', $io->errors());
        } finally {
            TemporaryDirectory::remove($root);
            TemporaryDirectory::remove($dir);
        }
    }

    #[Test]
    public function asksForTheUrlAndUsesItInOneForm(): void
    {
        $root = $this->root();
        $dir = TemporaryDirectory::create();

        try {
            $args = ['--public=' . $dir . '/www', '--php=' . self::PHP];
            // No scheme, then a query, then one to use: scheme and host in lower case, the port kept, no / at the end.
            $input = "example.jp\nhttps://example.jp/?from=mail\nHTTP://Example.JP:8080/anpi/\n" . self::ANSWERS;
            // The check that follows names the URL it used; it does not reach this copy, and the third try stops.
            $overrides = [ClientInterface::class => new FakeHttpClient(404, [], false)];
            [$code, $io] = $this->install($root, $args, $input, new RecordingMailSender(), new FakeMailbox(), $overrides);

            $this->assertSame(1, $code);
            $this->assertSame(2, substr_count($io->errors(), 'URL は https://example.jp/anpi のように、http:// か https:// で始めてください。'));
            $this->assertStringContainsString('サーバーから http://example.jp:8080/anpi を開きましたが', $io->errors());
            $this->assertStringContainsString('3 回とも通らなかったので、止めます', $io->errors());
            $this->assertStringNotContainsString('最初の管理者', $io->output());
        } finally {
            TemporaryDirectory::remove($root);
            TemporaryDirectory::remove($dir);
        }
    }

    #[Test]
    public function asksForTheUrlNamingTheDirectory(): void
    {
        $root = $this->root();
        $dir = TemporaryDirectory::create();
        $other = $this->root();

        try {
            $args = ['--public=' . $dir . '/www', '--php=' . self::PHP];
            $overrides = [ClientInterface::class => new FakeHttpClient(404, [], false)];
            [, $io] = $this->install($root, $args, "https://example.jp\n", new RecordingMailSender(), new FakeMailbox(), $overrides);

            $this->assertStringContainsString($dir . '/www を開く URL（例：https://anpi.example.jp）：', $io->output());

            // Without --public (and none remembered from a run before), the copy's own place is named.
            [, $io] = $this->install($other, ['--php=' . self::PHP], "https://example.jp\n", new RecordingMailSender(), new FakeMailbox(), $overrides);

            $this->assertStringContainsString($other . ' を開く URL（例：https://anpi.example.jp）：', $io->output());
        } finally {
            TemporaryDirectory::remove($root);
            TemporaryDirectory::remove($dir);
            TemporaryDirectory::remove($other);
        }
    }

    #[Test]
    public function asksAgainWhenATypedUrlDoesNotReachThisCopy(): void
    {
        $root = $this->root();
        $dir = TemporaryDirectory::create();

        try {
            $sender = new RecordingMailSender();
            $args = ['--public=' . $dir . '/www', '--php=' . self::PHP];
            $overrides = [ClientInterface::class => $this->copyAt('https://example.jp/anpi')];
            [$code, $io] = $this->install($root, $args, "https://example.jp/wrong\nhttps://example.jp/anpi\n" . self::ANSWERS, $sender, new AnsweringMailbox($sender), $overrides);

            $this->assertSame(0, $code, $io->errors());
            $this->assertStringContainsString('サーバーから https://example.jp/wrong を開きましたが', $io->errors());
            $this->assertSame(2, substr_count($io->output(), 'を開く URL（例：https://anpi.example.jp）：'));
            $this->assertStringContainsString('最初の管理者', $io->output());
            $this->assertStringNotContainsString('3 回とも通らなかった', $io->errors());
        } finally {
            TemporaryDirectory::remove($root);
            TemporaryDirectory::remove($dir);
        }
    }

    #[Test]
    public function stopsAfterThreeTypedUrlsThatDoNotReachThisCopy(): void
    {
        $root = $this->root();
        $dir = TemporaryDirectory::create();

        try {
            $args = ['--public=' . $dir . '/www', '--php=' . self::PHP];
            $overrides = [ClientInterface::class => new FakeHttpClient(404, [], false)];
            $input = "https://example.jp/a\nhttps://example.jp/b\nhttps://example.jp/c\n" . self::ANSWERS;
            [$code, $io] = $this->install($root, $args, $input, new RecordingMailSender(), new FakeMailbox(), $overrides);

            $this->assertSame(1, $code);
            $this->assertStringContainsString('3 回とも通らなかったので、止めます。同じコマンドで、もう一度流せます。', $io->errors());
            $this->assertStringNotContainsString('最初の管理者', $io->output());
        } finally {
            TemporaryDirectory::remove($root);
            TemporaryDirectory::remove($dir);
        }
    }

    #[Test]
    public function usesTheUrlItWasRedirectedToUntilTheEnd(): void
    {
        $root = $this->root();
        $dir = TemporaryDirectory::create();

        try {
            $sender = new RecordingMailSender();
            $args = ['--public=' . $dir . '/www', '--url=http://example.jp/anpi', '--php=' . self::PHP];
            $overrides = [ClientInterface::class => $this->copyAt('https://example.jp/anpi', 'http://example.jp/anpi')];
            [$code, $io] = $this->install($root, $args, self::ANSWERS, $sender, new AnsweringMailbox($sender), $overrides);

            $this->assertSame(0, $code, $io->errors());
            $this->assertStringContainsString('→ https://example.jp/anpi に転送されたので、こちらを使います', $io->output());
            $this->assertStringContainsString('状態の URL：https://example.jp/anpi/status/' . (string) $this->config($root)->get('status.token'), $io->output());
            $this->assertStringContainsString('ログイン：https://example.jp/anpi/', $io->output());
            $this->assertStringNotContainsString('注意：http の URL です。', $io->output());
        } finally {
            TemporaryDirectory::remove($root);
            TemporaryDirectory::remove($dir);
        }
    }

    #[Test]
    public function warnsAboutHttpOnlyForTheUrlInUse(): void
    {
        $root = $this->root();
        $dir = TemporaryDirectory::create();

        try {
            $sender = new RecordingMailSender();
            $args = ['--public=' . $dir . '/www', '--php=' . self::PHP];
            $overrides = [ClientInterface::class => $this->copyAt('https://example.jp/anpi', 'http://example.jp/anpi')];
            [$code, $io] = $this->install($root, $args, "http://example.jp/anpi\n" . self::ANSWERS, $sender, new AnsweringMailbox($sender), $overrides);

            $this->assertSame(0, $code, $io->errors());
            $this->assertStringNotContainsString('注意：http の URL です。', $io->output());
        } finally {
            TemporaryDirectory::remove($root);
            TemporaryDirectory::remove($dir);
        }
    }

    #[Test]
    public function warnsAboutHttpWhenTheUrlStaysHttp(): void
    {
        $root = $this->root();
        $dir = TemporaryDirectory::create();

        try {
            $sender = new RecordingMailSender();
            $args = ['--public=' . $dir . '/www', '--php=' . self::PHP];
            $overrides = [ClientInterface::class => $this->copyAt('http://example.jp/anpi')];
            [$code, $io] = $this->install($root, $args, "http://example.jp/anpi\n" . self::ANSWERS, $sender, new AnsweringMailbox($sender), $overrides);

            $this->assertSame(0, $code, $io->errors());
            $this->assertStringContainsString('注意：http の URL です。', $io->output());
        } finally {
            TemporaryDirectory::remove($root);
            TemporaryDirectory::remove($dir);
        }
    }

    #[Test]
    public function stopsAfterThreeRefusedAnswers(): void
    {
        $root = $this->root();
        $dir = TemporaryDirectory::create();

        try {
            $sender = new RecordingMailSender();
            [$code, $io] = $this->install($root, $this->args($dir), self::ADMIN . self::MAIL . "0\n11\nfive\n", $sender, new AnsweringMailbox($sender));

            $this->assertSame(1, $code);
            $this->assertSame(3, substr_count($io->errors(), '1〜10 の数を入れてください。'));
            $this->assertStringContainsString('3 回とも通らなかったので、止めます。同じコマンドで、もう一度流せます。', $io->errors());
            $this->assertStringNotContainsString('返信を待っています', $io->output());
            $this->assertNull($this->config($root)->get('installed_at'));
        } finally {
            TemporaryDirectory::remove($root);
            TemporaryDirectory::remove($dir);
        }
    }

    #[Test]
    public function stopsAfterThreeRefusedAdmins(): void
    {
        $root = $this->root();
        $dir = TemporaryDirectory::create();

        try {
            $refused = "管理 太郎\nadmin@example.jp\nshort\n";
            [$code, $io] = $this->install($root, $this->args($dir), str_repeat($refused, 3) . self::ANSWERS, new RecordingMailSender(), new FakeMailbox());

            $this->assertSame(1, $code);
            // Asked again after each reason.
            $this->assertSame(3, substr_count($io->output(), '最初の管理者'));
            $this->assertSame(3, substr_count($io->errors(), 'パスワードは 12 文字以上にしてください'));
            $this->assertStringContainsString('3 回とも通らなかったので、止めます。同じコマンドで、もう一度流せます。', $io->errors());
            $this->assertSame(0, $this->admins($root));

            $sender = new RecordingMailSender();
            [$code, $io] = $this->install($root, $this->args($dir), str_repeat($refused, 2) . self::ANSWERS, $sender, new AnsweringMailbox($sender));

            $this->assertSame(0, $code, $io->errors());
            $this->assertSame(1, $this->admins($root));
        } finally {
            TemporaryDirectory::remove($root);
            TemporaryDirectory::remove($dir);
        }
    }

    #[Test]
    public function stopsAfterThreeMailboxesThatCannotBeRead(): void
    {
        $root = $this->root();
        $dir = TemporaryDirectory::create();

        try {
            $mailbox = new FakeMailbox();
            $mailbox->unavailable = true;
            // Asked again, Enter alone keeps each answer before.
            [$code, $io] = $this->install($root, $this->args($dir), self::ADMIN . self::MAIL . str_repeat("\n", 20) . self::CRON, new RecordingMailSender(), $mailbox);

            $this->assertSame(1, $code);
            $this->assertSame(3, substr_count($io->errors(), 'メールを受信できませんでした：'));
            $this->assertStringContainsString('3 回とも通らなかったので、止めます。同じコマンドで、もう一度流せます。', $io->errors());
            $this->assertStringNotContainsString('cron を何分ごとに', $io->output());
            $this->assertNull($this->config($root)->get('installed_at'));
        } finally {
            TemporaryDirectory::remove($root);
            TemporaryDirectory::remove($dir);
        }
    }

    #[Test]
    public function refusesAUrlInAnotherForm(): void
    {
        $root = $this->root();
        $dir = TemporaryDirectory::create();

        try {
            foreach (['anpi.example.jp', 'ftp://example.jp', 'https://me@example.jp', 'https://example.jp/?a=1', 'https://example.jp/#a'] as $url) {
                [$code, $io] = $this->install($root, ['--public=' . $dir . '/www', '--url=' . $url], self::ANSWERS, new RecordingMailSender(), new FakeMailbox());

                $this->assertSame(1, $code, $url);
                $this->assertStringContainsString('URL は https://example.jp/anpi のように、http:// か https:// で始めてください。', $io->errors(), $url);
                // Given on the command line, it is not asked for.
                $this->assertStringNotContainsString('を開く URL', $io->output(), $url);
                $this->assertStringNotContainsString('最初の管理者', $io->output(), $url);
            }
        } finally {
            TemporaryDirectory::remove($root);
            TemporaryDirectory::remove($dir);
        }
    }

    #[Test]
    public function tellsToHideAndDeleteASetupFileWithAPassword(): void
    {
        foreach ([0644 => true, 0600 => false] as $mode => $warns) {
            $root = $this->root();
            $dir = TemporaryDirectory::create();

            try {
                $file = $this->setupFile($dir, "REBUJI_SMTP_HOST=smtp.example.jp\nREBUJI_SMTP_PASSWORD=smtp-pass\n");
                chmod($file, $mode);
                $sender = new RecordingMailSender();
                // What the file leaves out: the sender's address, port, encryption and user name, then the mailbox's.
                [$code, $io] = $this->install($root, [...$this->args($dir), '--config=' . $file], self::ADMIN . "anpi@example.jp\n" . str_repeat("\n", 8) . self::CRON, $sender, new AnsweringMailbox($sender));

                $this->assertSame(0, $code, $io->errors());
                $this->assertSame($warns, str_contains($io->output(), "注意：設定ファイルにパスワードが書いてあり、ほかの利用者にも読めます。chmod 600 '" . $file . "' で、自分だけが読めるようにしてください。"));
                $this->assertStringContainsString('パスワードを書いた設定ファイルは、もう要りません。消してください：' . $file, $io->output());
                $this->assertStringNotContainsString('smtp-pass', $io->output() . $io->errors());
            } finally {
                TemporaryDirectory::remove($root);
                TemporaryDirectory::remove($dir);
            }
        }
    }

    #[Test]
    public function leavesACronLineThatIsAlreadyThere(): void
    {
        $root = $this->root();
        $dir = TemporaryDirectory::create();

        try {
            $sender = new RecordingMailSender();
            [$code, $io, $calls] = $this->install($root, $this->args($dir), self::ANSWERS, $sender, new AnsweringMailbox($sender), [], [0, '* * * * * php ' . $root . "/bin/cron.php\n", '']);

            $this->assertSame(0, $code, $io->errors());
            $this->assertStringContainsString('✓ cron には、もう ' . $root . '/bin/cron.php の行があります。足していません。', $io->output());
            $this->assertSame([], $this->written($calls));
        } finally {
            TemporaryDirectory::remove($root);
            TemporaryDirectory::remove($dir);
        }
    }

    #[Test]
    public function writesTheCronLineWithThePhpThatRunsItUnlessTold(): void
    {
        $root = $this->root();
        $dir = TemporaryDirectory::create();

        try {
            $sender = new RecordingMailSender();
            [$code, $io, $calls] = $this->install($root, ['--public=' . $dir . '/www', '--url=https://example.jp'], self::ANSWERS, $sender, new AnsweringMailbox($sender));

            $this->assertSame(0, $code, $io->errors());
            $this->assertSame([Crontab::line(5, PHP_BINARY, $root . '/bin/cron.php') . "\n"], $this->written($calls));
        } finally {
            TemporaryDirectory::remove($root);
            TemporaryDirectory::remove($dir);
        }
    }

    #[Test]
    public function hidesTheMysqlPasswordWhenItCannotConnect(): void
    {
        $root = $this->root();
        $dir = TemporaryDirectory::create();

        try {
            $closed = new ClosedPort();
            $file = $this->setupFile($dir, "REBUJI_DB_DRIVER=mysql\nREBUJI_DB_HOST=127.0.0.1\nREBUJI_DB_PORT=" . $closed->port() . "\nREBUJI_DB_NAME=anpi\n"
                . "REBUJI_DB_USERNAME=anpi\nREBUJI_DB_PASSWORD=db-secret-pw\n");
            [$code, $io] = $this->install($root, [...$this->args($dir), '--config=' . $file], self::ANSWERS, new RecordingMailSender(), new FakeMailbox());

            // A PHP without pdo_mysql stops with the same words.
            $this->assertSame(1, $code);
            $this->assertStringContainsString('データベースに接続できません', $io->errors());
            $this->assertStringContainsString('正しい値を --config の設定ファイル（REBUJI_DB_*）に書いて', $io->errors());
            $this->assertStringNotContainsString('db-secret-pw', $io->output());
            $this->assertStringNotContainsString('db-secret-pw', $io->errors());
        } finally {
            TemporaryDirectory::remove($root);
            TemporaryDirectory::remove($dir);
        }
    }

    #[Test]
    public function stopsBeforePlacingAnythingWithoutMbstring(): void
    {
        $root = $this->root();
        $dir = TemporaryDirectory::create();

        try {
            $io = ConsoleIo::memory();
            $paths = new Paths($root);
            $container = Container::build($paths, [Environment::class => new Environment([]), ClientInterface::class => new LoopbackHttpClient($root)]);
            $crontab = new Crontab(static fn(): array => [1, '', 'no crontab for you']);
            $code = (new InstallCommand($paths, new Environment([]), $container, null, $crontab, static fn(string $extension): bool => $extension !== 'mbstring'))->run($this->args($dir), $io);

            // The php that runs this runs the cron too, and it could not read every phone's reply.
            $this->assertSame(1, $code);
            $this->assertStringContainsString('PHP の mbstring 拡張がありません（' . PHP_BINARY . '）。', $io->errors());
            $this->assertDirectoryDoesNotExist($dir . '/www');
            $this->assertFileDoesNotExist($root . '/storage/config.php');
        } finally {
            TemporaryDirectory::remove($root);
            TemporaryDirectory::remove($dir);
        }
    }

    /**
     * A web that serves this copy at $url only (the probe answers there, every other URL is 404). With $redirectFrom,
     * that URL answers the probe with a redirect to $url.
     */
    private function copyAt(string $url, ?string $redirectFrom = null): ClientInterface
    {
        return new class ($url, $redirectFrom) implements ClientInterface {
            public function __construct(private readonly string $url, private readonly ?string $redirectFrom)
            {
                //
            }

            #[Override]
            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $requested = (string) $request->getUri();

                if (preg_match('#\A(.*)/install/probe/([0-9a-f]+)\?from=console\z#', $requested, $match) !== 1) {
                    return new Response(404);
                }

                if ($match[1] === $this->redirectFrom) {
                    return new Response(302, ['Location' => $this->url . '/install/probe/' . $match[2] . '?from=console']);
                }

                if ($match[1] !== $this->url) {
                    return new Response(404);
                }

                return new Response(200, ['Content-Type' => 'application/json'], (new WebSide(null, ['sqlite', 'mysql'], true))->answer($match[2]));
            }
        };
    }

    /**
     * Runs bin/console install on $root.
     *
     * @param list<string> $args
     * @param Mailbox|(Closure(): Mailbox) $mailbox the mailbox, or how to make one each time it is built
     * @param array<string, mixed> $overrides more container entries
     * @param array{int, string, string} $listed what crontab -l answers
     * @param array{int, string, string} $written what crontab - answers
     * @param (Closure(int): void)|null $onSleep told the seconds slept so far, after each sleep
     * @param (Closure(): void)|null $onWrite called when crontab - runs, before it answers
     * @param bool $crontabRuns whether PHP may start crontab (false: proc_open is disabled)
     *
     * @return array{int, ConsoleIo, list<array{list<string>, string}>, int} the status, the streams, the crontab commands run with their input, and the seconds slept
     */
    private function install(
        string $root,
        array $args,
        string $input,
        RecordingMailSender $sender,
        Mailbox|Closure $mailbox,
        array $overrides = [],
        array $listed = [1, '', 'no crontab for you'],
        array $written = [0, '', ''],
        ?Closure $onSleep = null,
        Environment $env = new Environment([]),
        ?Closure $onWrite = null,
        bool $crontabRuns = true,
    ): array {
        $paths = new Paths($root);
        $container = Container::build($paths, $overrides + [
            Environment::class => $env,
            ClockInterface::class => new FrozenClock(),
            ClientInterface::class => new LoopbackHttpClient($root),
            MailSender::class => $sender,
            Mailbox::class => $mailbox,
        ]);
        /** @var list<array{list<string>, string}> $calls */
        $calls = [];
        $slept = 0;
        $crontab = new Crontab(static function (array $command, string $stdin) use (&$calls, $listed, $written, $onWrite): array {
            $calls[] = [$command, $stdin];

            if ($command === ['crontab', '-'] && $onWrite !== null) {
                $onWrite();
            }

            return $command === ['crontab', '-l'] ? $listed : $written;
        }, $crontabRuns);
        $sleep = static function (int $seconds) use (&$slept, $onSleep): void {
            $slept += $seconds;

            if ($onSleep !== null) {
                $onSleep($slept);
            }
        };
        $io = ConsoleIo::memory($input);
        $code = (new InstallCommand($paths, $env, $container, $sleep, $crontab))->run($args, $io);

        return [$code, $io, $calls, $slept];
    }

    /**
     * A root with the public files to place.
     */
    private function root(): string
    {
        $root = TestApp::root();
        mkdir($root . '/public/assets', 0755, true);
        file_put_contents($root . '/public/index.php', '<?php // index');
        file_put_contents($root . '/public/.htaccess', 'RewriteEngine On');
        file_put_contents($root . '/public/assets/app.css', 'body {}');

        return $root;
    }

    /**
     * @return list<string>
     */
    private function args(string $dir): array
    {
        return ['--public=' . $dir . '/www', '--url=https://example.jp', '--php=' . self::PHP];
    }

    private function setupFile(string $dir, string $contents): string
    {
        $path = $dir . '/rebuji.env';
        file_put_contents($path, $contents);
        chmod($path, 0600);

        return $path;
    }

    private function config(string $root): Config
    {
        return (new ConfigFile($root . '/storage/config.php'))->load();
    }

    private function settings(string $root): Settings
    {
        return new Settings(Database::fromConfig($this->config($root), new Paths($root)), new FrozenClock());
    }

    private function admins(string $root): int
    {
        return (new AdminRepository(Database::fromConfig($this->config($root), new Paths($root)), new FrozenClock()))->count();
    }

    /**
     * @param list<array{list<string>, string}> $calls
     *
     * @return list<string> what was given to crontab - each time
     */
    private function written(array $calls): array
    {
        $written = [];

        foreach ($calls as [$command, $stdin]) {
            if ($command === ['crontab', '-']) {
                $written[] = $stdin;
            }
        }

        return $written;
    }
}
