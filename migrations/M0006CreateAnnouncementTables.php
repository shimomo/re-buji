<?php

declare(strict_types=1);

namespace ReBuji\Migrations;

use Override;
use ReBuji\Database\Migration;

/**
 * Manual announcements, kept in earthquakes with the kind 'announce' (the subject in title), and their templates. An
 * announcement keeps its wording in body and whether replies are wanted in replies_wanted; the rows already there are
 * read as asking for replies. The template's name has no UNIQUE: MySQL's collation calls katakana and hiragana the same,
 * so a UNIQUE name would refuse a pair there that SQLite keeps. The app checks for a repeated name itself.
 *
 * @author shimomo
 */
final class M0006CreateAnnouncementTables implements Migration
{
    #[Override]
    public function version(): string
    {
        return '0006';
    }

    #[Override]
    public function description(): string
    {
        return '手動の連絡とテンプレート';
    }

    #[Override]
    public function statements(string $driver): array
    {
        $id = $driver === 'mysql' ? 'INT UNSIGNED AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
        $table = $driver === 'mysql' ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : '';
        $time = 'VARCHAR(20)';

        return [
            'ALTER TABLE earthquakes ADD COLUMN body TEXT NULL',
            'ALTER TABLE earthquakes ADD COLUMN replies_wanted INTEGER NOT NULL DEFAULT 1',
            "CREATE TABLE announcement_templates (id {$id}, name VARCHAR(255) NOT NULL, subject VARCHAR(255) NOT NULL, body TEXT NOT NULL, replies_wanted INTEGER NOT NULL, created_at {$time} NOT NULL, updated_at {$time} NOT NULL){$table}",
        ];
    }
}
