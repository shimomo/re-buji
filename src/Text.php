<?php

declare(strict_types=1);

namespace ReBuji;

/**
 * Text as people type it in Japan, where a full-width space (U+3000) is as likely as an ASCII one.
 *
 * @author shimomo
 */
final class Text
{
    /**
     * Without the spaces at either end: ASCII whitespace and NUL as trim() removes them, and Unicode spaces such as the
     * full-width space and the no-break space. Spaces inside stay.
     */
    public static function trim(string $text): string
    {
        return preg_replace('/^[\s\p{Z}\x00]+|[\s\p{Z}\x00]+$/u', '', $text) ?? trim($text);
    }

    /**
     * What a form field or a stored record holds, when it is text; anything else (a missing field, a list) is as good
     * as left empty.
     */
    public static function of(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
