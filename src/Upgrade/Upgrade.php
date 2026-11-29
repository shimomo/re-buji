<?php

declare(strict_types=1);

namespace ReBuji\Upgrade;

use FilesystemIterator;
use Psr\Clock\ClockInterface;
use ReBuji\Config\Config;
use ReBuji\Config\ConfigFile;
use ReBuji\Database\Database;
use ReBuji\Database\Migration;
use ReBuji\Database\Migrator;
use ReBuji\Paths;
use ReBuji\PrivateFile;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use Throwable;

/**
 * Puts the copy unpacked at $source in place of the installed copy at $target (bin/upgrade.sh): everything but storage/
 * is replaced, a copy of what was there is kept in storage/upgrade-backups/ first, and the database changes are applied.
 * $source is the new version, so the steps here always match the version being installed.
 *
 * @author shimomo
 */
final class Upgrade
{
    /**
     * Where a copy of the replaced files and the database is kept, inside storage/ so the web never serves it.
     */
    public const string BACKUPS = 'upgrade-backups';

    /**
     * The key in storage/config.php that remembers the public directory when only public/ is in the document root.
     */
    public const string PUBLIC_DIR = 'upgrade.public_dir';

    private ?Database $db = null;

    /**
     * @param list<Migration> $migrations the new version's migrations
     */
    public function __construct(
        private readonly string $source,
        private readonly string $target,
        private readonly array $migrations,
        private readonly ClockInterface $clock,
    ) {
        //
    }

    /**
     * The version a copy says it is, read from its src/Version.php without loading it (the class is already loaded from
     * the new copy).
     */
    public static function versionOf(string $root): ?string
    {
        $code = @file_get_contents($root . '/src/Version.php');

        return is_string($code) && preg_match("/CURRENT = '([^']+)'/", $code, $match) === 1 ? $match[1] : null;
    }

    public function config(): ConfigFile
    {
        return new ConfigFile($this->target . '/storage/config.php');
    }

    /**
     * @return list<Migration> the new version's changes the installed database does not have yet
     */
    public function pendingMigrations(): array
    {
        return $this->migrator()->pending();
    }

    /**
     * Why $directory cannot be the public directory of this copy, or null when it can: it must hold index.php and a
     * rebuji-root.php that points at $target.
     */
    public function publicDirProblem(string $directory): ?string
    {
        if (!is_file($directory . '/index.php')) {
            return $directory . ' に index.php がありません。';
        }

        $pointer = $directory . '/rebuji-root.php';

        if (!is_file($pointer)) {
            return $directory . ' に rebuji-root.php がありません。';
        }

        /** @psalm-suppress UnresolvableInclude */
        $root = (string) require $pointer;

        if (realpath($root) !== realpath($this->target)) {
            return $directory . '/rebuji-root.php が ' . $this->target . ' を指していません（' . $root . '）。';
        }

        return null;
    }

    /**
     * Copies everything but storage/ to $directory/files and the SQLite database to $directory/database.sqlite. MySQL
     * is not copied: the caller says to use mysqldump.
     */
    public function backUp(string $directory): void
    {
        self::makeDirectory($directory, 0700);

        foreach ($this->entries($this->target) as $name) {
            self::copy($this->target . '/' . $name, $directory . '/files/' . $name);
        }

        $db = $this->database();

        if ($db->driver() === 'sqlite') {
            // Private before anything is written to it, like `console backup`.
            if (!PrivateFile::create($directory . '/database.sqlite')) {
                throw new RuntimeException('Cannot create ' . $directory . '/database.sqlite');
            }

            $db->execute('VACUUM INTO ?', [$directory . '/database.sqlite']);
        }
    }

    /**
     * Removes the copies kept by earlier upgrades, once this one has finished: each holds the employees' addresses
     * (design 6.5). Only directories named exactly like a copy ({version}-{Ymd-His}, the version as X.Y.Z) go; anything
     * else in storage/upgrade-backups/ is left alone, and a link is never followed.
     *
     * @param string $keep the full path of the copy this upgrade made
     *
     * @return array{removed: list<string>, left: list<string>} full paths in name order; left: still there after removing
     */
    public function removeBackupsBut(string $keep): array
    {
        $result = ['removed' => [], 'left' => []];
        $names = @scandir($this->target . '/storage/' . self::BACKUPS);

        if ($names === false) {
            return $result;
        }

        foreach ($names as $name) {
            $path = $this->target . '/storage/' . self::BACKUPS . '/' . $name;

            if (preg_match('/\A\d+\.\d+\.\d+-\d{8}-\d{6}\z/', $name) !== 1 || $path === $keep || is_link($path) || !is_dir($path)) {
                continue;
            }

            try {
                self::remove($path);
            } catch (Throwable) {
                // A folder that cannot be opened (made by root, say): the upgrade has finished all the same, and what
                // is still there is reported below.
            }

            $result[file_exists($path) ? 'left' : 'removed'][] = $path;
        }

        return $result;
    }

    /**
     * Puts each entry of the new copy (but storage/) in place. The entry is first copied next to the copy (inside
     * storage/, so on the same disk) and then renamed in, with the old entry renamed out of the way just before: a request
     * never finds a half-copied directory. The new copy itself is left as it is, because this runs from it and still
     * loads classes from it.
     *
     * @return list<string> the entries replaced
     */
    public function replace(): array
    {
        $work = $this->target . '/storage/upgrade-trash-' . bin2hex(random_bytes(4));
        self::makeDirectory($work . '/new', 0700);
        self::makeDirectory($work . '/old', 0700);
        $names = $this->entries($this->source);
        /** @var array<string, bool> $swapped entry => whether an old one was moved away */
        $swapped = [];

        try {
            // Every entry is copied before the first swap, so the copy is never left half new by a copy that fails,
            // and the old and new files sit side by side only for the few renames below.
            foreach ($names as $name) {
                $old = $this->target . '/' . $name;
                $new = $work . '/new/' . $name;
                self::copy($this->source . '/' . $name, $new);

                // With the whole copy in the document root there is no pointer; with only public/ there, it lives in
                // the document root. Either way one left in public/ by hand is kept.
                if ($name === 'public' && is_file($old . '/rebuji-root.php') && !file_exists($new . '/rebuji-root.php')) {
                    self::copy($old . '/rebuji-root.php', $new . '/rebuji-root.php');
                }
            }

            foreach ($names as $name) {
                $old = $this->target . '/' . $name;
                $hadOld = file_exists($old) || is_link($old);

                if ($hadOld && !rename($old, $work . '/old/' . $name)) {
                    throw new RuntimeException('Cannot move ' . $old);
                }

                $swapped[$name] = $hadOld;

                if (!rename($work . '/new/' . $name, $old)) {
                    throw new RuntimeException('Cannot move ' . $work . '/new/' . $name . ' to ' . $old);
                }
            }
        } catch (Throwable $exception) {
            if (!$this->putBack($swapped, $work)) {
                // Leave work/ alone: it holds the old entries that could not be moved back.
                throw new PartialReplace($exception->getMessage() . '（元に戻せなかったものが ' . $work . '/old にあります）', 0, $exception);
            }

            self::remove($work);

            throw $exception;
        }

        self::remove($work);

        return $names;
    }

    /**
     * @return list<string> the versions applied
     */
    public function migrate(): array
    {
        return $this->migrator()->migrate();
    }

    /**
     * Copies the new public/index.php and public/assets/ into the public directory. Its .htaccess and rebuji-root.php
     * are left as they are.
     */
    public function updatePublicDir(string $directory): void
    {
        $suffix = bin2hex(random_bytes(4));
        $assets = $directory . '/assets';
        $newAssets = $directory . '/assets-new-' . $suffix;
        $oldAssets = $directory . '/assets-old-' . $suffix;
        $newIndex = $directory . '/index.php.new-' . $suffix;

        try {
            // assets/ first and index.php last, as for an upload by hand; each is written under another name and
            // renamed in, so a request never reads half a file.
            self::copy($this->target . '/public/assets', $newAssets);

            if (is_dir($assets) && !rename($assets, $oldAssets)) {
                throw new RuntimeException('Cannot move ' . $assets);
            }

            if (!rename($newAssets, $assets)) {
                // Never leave the public directory without assets/.
                if (is_dir($oldAssets)) {
                    @rename($oldAssets, $assets);
                }

                throw new RuntimeException('Cannot move ' . $newAssets . ' to ' . $assets);
            }

            self::copy($this->target . '/public/index.php', $newIndex);

            if (!rename($newIndex, $directory . '/index.php')) {
                throw new RuntimeException('Cannot move ' . $newIndex);
            }
        } finally {
            self::remove($newAssets);
            self::remove($oldAssets);
            self::remove($newIndex);
        }
    }

    public function rememberPublicDir(string $directory): void
    {
        $config = $this->config();
        $values = $config->load()->all();

        if (($values[self::PUBLIC_DIR] ?? null) !== $directory) {
            $config->save(new Config([self::PUBLIC_DIR => $directory] + $values));
        }
    }

    /**
     * Undoes the renames of replace() in reverse order: each new entry moved back out, each old one moved back in.
     *
     * @param array<string, bool> $swapped
     *
     * @return bool whether everything is back as it was
     */
    private function putBack(array $swapped, string $work): bool
    {
        $restored = true;

        foreach (array_reverse($swapped, true) as $name => $hadOld) {
            $path = $this->target . '/' . $name;

            // The new entry got in when it is no longer waiting in work/new: move it back out of the way.
            if (!file_exists($work . '/new/' . $name) && (file_exists($path) || is_link($path))) {
                @rename($path, $work . '/new/' . $name);
            }

            if ($hadOld && !@rename($work . '/old/' . $name, $path)) {
                $restored = false;
            }
        }

        return $restored;
    }

    /**
     * @return list<string> the top-level names of a copy, storage/ left out
     */
    private function entries(string $root): array
    {
        $names = array_values(array_diff((array) scandir($root), ['.', '..', 'storage']));
        sort($names);

        return array_map('strval', $names);
    }

    private function database(): Database
    {
        return $this->db ??= Database::fromConfig($this->config()->load(), new Paths($this->target));
    }

    private function migrator(): Migrator
    {
        return new Migrator($this->database(), $this->migrations, $this->clock, $this->target . '/storage/migrate.lock');
    }

    private static function makeDirectory(string $directory, int $mode): void
    {
        error_clear_last();

        if (!is_dir($directory) && !@mkdir($directory, $mode, true)) {
            // Why, from the warning the @ kept off the screen: "Permission denied", without "mkdir(): ".
            $warning = error_get_last();

            throw new RuntimeException('Cannot create ' . $directory . ($warning === null ? '' : ': ' . (string) preg_replace('/\A\w+\(\): /', '', $warning['message'])));
        }

        // mkdir() is masked by the umask of whoever runs this (an SSH session may have 077).
        if (!chmod($directory, $mode)) {
            throw new RuntimeException('Cannot set the permissions of ' . $directory);
        }
    }

    /**
     * Copies a file or a directory tree, keeping each file's permissions.
     */
    private static function copy(string $from, string $to): void
    {
        if (is_link($from) || is_file($from)) {
            if (!is_dir(dirname($to))) {
                self::makeDirectory(dirname($to), 0755);
            }

            if (!@copy($from, $to) || !chmod($to, self::mode($from))) {
                throw new RuntimeException('Cannot copy ' . $from . ' to ' . $to);
            }

            return;
        }

        self::makeDirectory($to, self::mode($from));
        $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);

        /** @var SplFileInfo $item */
        foreach ($items as $item) {
            $path = $to . substr($item->getPathname(), strlen($from));

            if ($item->isDir()) {
                self::makeDirectory($path, $item->getPerms() & 0777);
            } elseif (!@copy($item->getPathname(), $path) || !chmod($path, $item->getPerms() & 0777)) {
                throw new RuntimeException('Cannot copy ' . $item->getPathname());
            }
        }
    }

    private static function mode(string $path): int
    {
        $perms = fileperms($path);

        if ($perms === false) {
            throw new RuntimeException('Cannot read the permissions of ' . $path);
        }

        return $perms & 0777;
    }

    private static function remove(string $path): void
    {
        if (!file_exists($path) && !is_link($path)) {
            return;
        }

        if (is_link($path) || is_file($path)) {
            @unlink($path);

            return;
        }

        $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);

        /** @var SplFileInfo $item */
        foreach ($items as $item) {
            $item->isDir() && !$item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }

        @rmdir($path);
    }
}
