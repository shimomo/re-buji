<?php

declare(strict_types=1);

namespace ReBuji\Install;

use Closure;
use RuntimeException;

/**
 * Adds the line that runs bin/cron.php to the user's crontab through the crontab command, keeping every other line
 * as it is and never adding a second line for the same cron.php. A crontab is changed only when its new contents were
 * handed over whole. The command is run through a closure so tests never touch a real crontab. A PHP that stops
 * proc_open or escapeshellarg (disable_functions) still gets the line to register by hand, not a crash.
 *
 * @author shimomo
 */
final class Crontab
{
    private const string CANNOT_RUN = 'この PHP では proc_open が止められているため、crontab を動かせません。';

    private const string CUT_OFF = 'crontab に新しい中身を最後まで渡せませんでした。';

    private const string NO_TEMPORARY_FILE = 'crontab の出力を受ける一時ファイルを作れません。';

    /** @var Closure(list<string>, string): array{int, string, string} */
    private readonly Closure $run;

    private readonly bool $canRun;

    /**
     * @param (Closure(list<string>, string): array{int, string, string})|null $run Runs a command with an input and returns its status, output and error
     * @param bool|null $canRun whether PHP may start a command; null asks PHP, where a function stopped by disable_functions does not exist
     */
    public function __construct(?Closure $run = null, ?bool $canRun = null)
    {
        $this->run = $run ?? self::runCommand(...);
        $this->canRun = $canRun ?? function_exists('proc_open');
    }

    /**
     * The line that runs cron.php every $minutes minutes.
     */
    public static function line(int $minutes, string $php, string $cronPath): string
    {
        $every = $minutes === 1 ? '*' : '*/' . $minutes;

        return $every . ' * * * * ' . self::quote($php) . ' ' . self::quote($cronPath);
    }

    /**
     * Why the crontab cannot be used, or null when it can.
     */
    public function problem(): ?string
    {
        try {
            $this->read();
        } catch (RuntimeException $e) {
            return $e->getMessage();
        }

        return null;
    }

    /**
     * Adds $line unless a line that is not a comment already runs $cronPath, as written or quoted as line() writes it.
     * Returns whether it was added. A commented-out line stays, with the new one below it.
     *
     * @throws RuntimeException With the reason when the crontab cannot be read or written
     */
    public function add(string $line, string $cronPath): bool
    {
        $current = $this->read();

        foreach (explode("\n", $current) as $existing) {
            if (self::runs($existing, $cronPath)) {
                return false;
            }
        }

        $body = $current === '' || str_ends_with($current, "\n") ? $current : $current . "\n";
        [$status, , $error] = ($this->run)(['crontab', '-'], $body . $line . "\n");

        if ($status !== 0) {
            $error = trim($error);

            throw new RuntimeException($error !== '' ? $error : 'crontab - が状態 ' . $status . ' で終わりました。');
        }

        return true;
    }

    /**
     * @throws RuntimeException When the crontab cannot be used
     */
    private function read(): string
    {
        if (!$this->canRun) {
            throw new RuntimeException(self::CANNOT_RUN);
        }

        [$status, $output, $error] = ($this->run)(['crontab', '-l'], '');

        if ($status === 0) {
            return $output;
        }

        if (stripos($error, 'no crontab') !== false) {
            return '';
        }

        if ($status === 127) {
            throw new RuntimeException('crontab が見つかりません。');
        }

        $error = trim($error);

        throw new RuntimeException($error !== '' ? $error : 'crontab -l が状態 ' . $status . ' で終わりました。');
    }

    /**
     * Whether $line runs $cronPath: the path as written or as line() quotes it, standing alone (not part of a longer path)
     * and before any shell comment, so a commented-out line or a note naming the path does not count.
     */
    private static function runs(string $line, string $cronPath): bool
    {
        $command = self::withoutComment($line);

        foreach (array_unique([$cronPath, self::quote($cronPath)]) as $form) {
            if (preg_match('/(?<![^\s\'"=])' . preg_quote($form, '/') . '(?![^\s\'";|&>)])/', $command) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * The line up to the # that starts a shell comment: outside quotes, and at the start or after a space.
     */
    private static function withoutComment(string $line): string
    {
        $quote = null;
        $length = strlen($line);

        for ($i = 0; $i < $length; $i++) {
            $char = $line[$i];

            if ($char === '\\' && $quote !== "'") {
                $i++;
            } elseif ($quote !== null) {
                $quote = $char === $quote ? null : $quote;
            } elseif ($char === "'" || $char === '"') {
                $quote = $char;
            } elseif ($char === '#' && ($i === 0 || ctype_space($line[$i - 1]))) {
                return substr($line, 0, $i);
            }
        }

        return $line;
    }

    private static function quote(string $value): string
    {
        // As escapeshellarg() quotes, without it: disable_functions may stop it along with proc_open.
        $quoted = preg_match('/\A[A-Za-z0-9_.\/+-]+\z/', $value) === 1 ? $value : "'" . str_replace("'", "'\\''", $value) . "'";

        return str_replace('%', '\\%', $quoted);
    }

    /**
     * The default runner: runs $command with $input on its standard input. The error output goes to a temporary file, so
     * a command that writes much of it never waits on a pipe nobody reads. When the input cannot be handed over whole, the
     * command is stopped where proc_terminate is there, before it reads the end of its input: crontab installs only what
     * it read up to the end, so a cut-short crontab is never installed. What it wrote to its error output follows the
     * reason.
     *
     * @param list<string> $command
     * @return array{int, string, string}
     */
    public static function runCommand(array $command, string $input): array
    {
        $errors = tmpfile();

        if ($errors === false) {
            return [1, '', self::NO_TEMPORARY_FILE];
        }

        $process = @proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => $errors], $pipes);

        if (!is_resource($process)) {
            fclose($errors);

            return [127, '', ''];
        }

        $whole = @fwrite($pipes[0], $input) === strlen($input);

        if (!$whole && function_exists('proc_terminate')) {
            proc_terminate($process);
        }

        fclose($pipes[0]);
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $status = proc_close($process);
        rewind($errors);
        $error = (string) stream_get_contents($errors);
        fclose($errors);

        return $whole ? [$status, $output, $error] : [1, $output, self::CUT_OFF . trim($error)];
    }
}
