<?php

declare(strict_types=1);

namespace ReBuji\Announcements;

use Psr\Clock\ClockInterface;
use ReBuji\Database\Database;
use ReBuji\Time;

/**
 * The announcement templates.
 *
 * @author shimomo
 */
final class AnnouncementTemplateRepository
{
    private const string COLUMNS = 'id, name, subject, body, replies_wanted';

    public function __construct(private readonly Database $db, private readonly ClockInterface $clock)
    {
        //
    }

    /**
     * @return list<AnnouncementTemplate>
     */
    public function all(): array
    {
        return array_map(self::hydrate(...), $this->db->fetchAll('SELECT ' . self::COLUMNS . ' FROM announcement_templates ORDER BY id'));
    }

    public function find(int $id): ?AnnouncementTemplate
    {
        $row = $this->db->fetchOne('SELECT ' . self::COLUMNS . ' FROM announcement_templates WHERE id = ?', [$id]);

        return $row === null ? null : self::hydrate($row);
    }

    public function create(string $name, string $subject, string $body, bool $repliesWanted): int
    {
        $now = Time::format($this->clock->now());
        $this->db->execute(
            'INSERT INTO announcement_templates (name, subject, body, replies_wanted, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?)',
            [$name, $subject, $body, $repliesWanted ? 1 : 0, $now, $now],
        );

        return $this->db->lastInsertId();
    }

    public function update(int $id, string $name, string $subject, string $body, bool $repliesWanted): void
    {
        $this->db->execute(
            'UPDATE announcement_templates SET name = ?, subject = ?, body = ?, replies_wanted = ?, updated_at = ? WHERE id = ?',
            [$name, $subject, $body, $repliesWanted ? 1 : 0, Time::format($this->clock->now()), $id],
        );
    }

    public function delete(int $id): void
    {
        $this->db->execute('DELETE FROM announcement_templates WHERE id = ?', [$id]);
    }

    /**
     * Whether another template has the name. Compared in PHP: the database's collation would call some different names
     * the same.
     */
    public function nameTaken(string $name, ?int $exceptId = null): bool
    {
        foreach ($this->all() as $template) {
            if ($template->id !== $exceptId && $template->name === $name) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function hydrate(array $row): AnnouncementTemplate
    {
        return new AnnouncementTemplate(
            (int) $row['id'],
            (string) $row['name'],
            (string) $row['subject'],
            (string) $row['body'],
            (int) $row['replies_wanted'] === 1,
        );
    }
}
