<?php

declare(strict_types=1);

namespace ReBuji\Announcements;

use ReBuji\Text;

/**
 * The one placeholder an announcement's subject and body may hold (manual-contact design 4 and 5.3), and the checks on a wording. Any other
 * braces stay as written when sent, but are refused when a wording is saved.
 *
 * @author shimomo
 */
final class AnnouncementWording
{
    public const string NAME = '{名前}';

    public const int SUBJECT_LENGTH = 100;

    public const int BODY_LENGTH = 4000;

    public const int NAME_LENGTH = 50;

    /**
     * What a new template starts with (a new announcement opens blank) (manual-contact design 4).
     */
    public const string SAMPLE_BODY = "{名前} さん\n\n（ここに連絡の内容を書いてください）\n\nこのメールに返信してください。本文は空のままで構いません。\n";

    public static function fill(string $text, string $name): string
    {
        return str_replace(self::NAME, $name, $text);
    }

    /**
     * @return list<string>
     */
    public static function errors(string $subject, string $body): array
    {
        $errors = [];
        $subjectLength = mb_strlen($subject);

        if ($subjectLength < 1 || $subjectLength > self::SUBJECT_LENGTH) {
            $errors[] = '件名は 1〜' . self::SUBJECT_LENGTH . ' 文字にしてください。';
        }

        if (mb_strlen(Text::trim($body)) < 1 || mb_strlen($body) > self::BODY_LENGTH) {
            $errors[] = '本文は 1〜' . self::BODY_LENGTH . ' 文字にしてください。';
        }

        preg_match_all('/\{[^}]*\}/u', $subject . $body, $found);
        $unknown = array_values(array_unique(array_diff($found[0], [self::NAME])));

        if ($unknown !== []) {
            $errors[] = '文面に使えない差し込みがあります：' . implode('、', $unknown);
        }

        return $errors;
    }

    /**
     * @return list<string>
     */
    public static function nameErrors(string $name): array
    {
        $length = mb_strlen(Text::trim($name));

        return $length < 1 || $length > self::NAME_LENGTH ? ['名前は 1〜' . self::NAME_LENGTH . ' 文字にしてください。'] : [];
    }
}
