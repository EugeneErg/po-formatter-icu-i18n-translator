<?php

declare(strict_types=1);

namespace EugeneErg\PoFormatterIcuI18nTranslator\Po;

use function chr;
use function count;

/**
 * The C string escapes of PO files.
 */
final class PoString
{
    private const ESCAPES = ['n' => "\n", 't' => "\t", 'r' => "\r", 'a' => "\x07", 'b' => "\x08", 'f' => "\f", 'v' => "\v", '\\' => '\\', '"' => '"', '?' => '?', "'" => "'"];

    public static function unescape(string $text): string
    {
        return (string) preg_replace_callback(
            '/\\\\(?:([0-7]{1,3})|x([0-9a-fA-F]+)|(.))/s',
            static fn (array $match): string => match (true) {
                $match[1] !== '' => chr(octdec($match[1])&0xFF),
                $match[2] !== '' => chr(hexdec($match[2])&0xFF),
                default => self::ESCAPES[$match[3]] ?? '\\' . $match[3],
            },
            $text,
        );
    }

    public static function escape(string $text): string
    {
        return strtr($text, ['\\' => '\\\\', '"' => '\\"', "\n" => '\\n', "\t" => '\\t', "\r" => '\\r']);
    }

    /**
     * A keyword and its string as gettext writes them: on one line, or, when the text has
     * line breaks inside, an empty first line and a line after each break.
     */
    public static function lines(string $keyword, string $text): string
    {
        $pieces = self::afterBreaks($text);

        if (count($pieces) === 1) {
            return $keyword . ' "' . self::escape($text) . '"';
        }

        return $keyword . ' ""' . implode('', array_map(static fn (string $piece): string => "\n\"" . self::escape($piece) . '"', $pieces));
    }

    /**
     * The text split after each line break that has text after it.
     *
     * @return non-empty-list<string>
     */
    public static function afterBreaks(string $text): array
    {
        $pieces = preg_split('/(?<=\\n)(?=.)/s', $text);

        return $pieces === false || $pieces === [] ? [$text] : $pieces;
    }
}
