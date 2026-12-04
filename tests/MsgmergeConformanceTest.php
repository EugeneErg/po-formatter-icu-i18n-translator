<?php

declare(strict_types=1);

namespace Tests;

use EugeneErg\IcuI18nTranslator\DataTransferObjects\TranslationFile;
use EugeneErg\PoFormatterIcuI18nTranslator\PoFormatter;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function array_shift;
use function explode;
use function file_get_contents;
use function implode;
use function preg_replace_callback;
use function sort;
use function str_replace;

/**
 * A .po brought up to date with its .pot against GNU msgmerge --previous itself (fixtures/msgmerge): the same file, but for
 * the order of flags — msgmerge sorts them by format, a .po keeps those of its .pot as they are.
 *
 * @internal
 */
final class MsgmergeConformanceTest extends TestCase
{
    private static function fixture(string $name): string
    {
        return (string) file_get_contents(__DIR__ . '/fixtures/msgmerge/' . $name);
    }

    /**
     * Flags in one order: fuzzy first, the rest sorted.
     */
    private static function flags(string $po): string
    {
        return (string) preg_replace_callback('/^#, (.+)$/m', static function (array $match): string {
            $flags = explode(', ', $match[1]);
            $fuzzy = $flags[0] === 'fuzzy' ? [array_shift($flags)] : [];
            sort($flags);

            return '#, ' . implode(', ', [...$fuzzy, ...$flags]);
        }, $po);
    }

    #[Test]
    public function theSameFileAsMsgmerge(): void
    {
        $formatter = new PoFormatter(printf: 'php-format');
        $template = self::fixture('shop.pot');
        $base = self::fixture('de.po');
        // what sync has: the messages of the .pot, the translations of the .po (its guesses are none)
        $file = new TranslationFile('en', [
            'en' => $formatter->parse($template, 'en')->first(),
            'de_DE' => $formatter->parse($base, 'en')->translations()['de_DE'] ?? self::fail('no translations'),
        ]);

        $this->assertSame(
            self::flags(self::fixture('de.msgmerge.po')),
            self::flags(str_replace("\r\n", "\n", $formatter->formatOverTemplate($file, $base, $template))),
        );
    }
}
