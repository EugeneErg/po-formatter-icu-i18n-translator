<?php

declare(strict_types=1);

namespace Tests;

use EugeneErg\ICUMessageFormatParser\DataTransferObjects\Plural;
use EugeneErg\ICUMessageFormatParser\DataTransferObjects\Types;
use EugeneErg\ICUMessageFormatParser\Parser;
use EugeneErg\PoFormatterIcuI18nTranslator\Exceptions\PoException;
use EugeneErg\PoFormatterIcuI18nTranslator\Gettext\PluralForms;
use EugeneErg\PoFormatterIcuI18nTranslator\Gettext\PluralFormula;
use MessageFormatter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
final class PluralFormsTest extends TestCase
{
    private static function plural(string $icu): Plural
    {
        $plural = (new Parser())->parse($icu)->types[0] ?? null;
        self::assertInstanceOf(Plural::class, $plural);

        return $plural;
    }

    private static function text(string $text): Types
    {
        return (new Parser())->parse($text);
    }

    /**
     * The ICU plural shows, for every number, the form the formula picks; and gives the forms back.
     */
    #[Test]
    #[DataProvider('provideLanguagesCases')]
    public function languages(string $locale, string $header): void
    {
        $forms = PluralForms::fromHeader($header, $locale);
        $texts = array_map(static fn (int $form): Types => new Types([(new Parser())->parse('form ' . $form)->types[0]]), range(0, $forms->count - 1));
        $plural = $forms->toIcu($texts);

        foreach ([...range(0, 300), 1_000_000, 2_000_000] as $n) {
            $shown = MessageFormatter::formatMessage($locale, (string) $plural, ['n' => $n]);
            $this->assertSame('form ' . $forms->formula->__invoke($n), $shown, $plural . ' for ' . $n);
        }

        $this->assertSame(array_map('strval', $texts), array_map('strval', $forms->fromIcu($plural)));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideLanguagesCases(): iterable
    {
        yield 'Russian' => ['ru', 'nplurals=3; plural=(n%10==1 && n%100!=11 ? 0 : n%10>=2 && n%10<=4 && (n%100<10 || n%100>=20) ? 1 : 2);'];

        yield 'French: 0 is singular, millions are "many"' => ['fr', 'nplurals=3; plural=(n == 0 || n == 1) ? 0 : ((n != 0 && n % 1000000 == 0) ? 1 : 2);'];

        yield 'Arabic' => ['ar', 'nplurals=6; plural=(n==0 ? 0 : n==1 ? 1 : n==2 ? 2 : n%100>=3 && n%100<=10 ? 3 : n%100>=11 ? 4 : 5);'];

        yield 'Japanese' => ['ja', 'nplurals=1; plural=0;'];

        yield 'a formula that differs from CLDR' => ['en', 'nplurals=2; plural=n > 1;'];
    }

    #[Test]
    public function aCategoryWithoutWholeNumbersTakesTheFormOfLargeOnes(): void
    {
        $plural = PluralForms::forLanguage('ru')?->toIcu([self::text('a'), self::text('b'), self::text('c')]);

        $this->assertInstanceOf(Plural::class, $plural);
        $this->assertSame('c', (string) $plural->other);
    }

    #[Test]
    public function aPluralTheFormulaCannotSayIsRefused(): void
    {
        $forms = PluralForms::fromHeader('nplurals=2; plural=n != 1;', 'en');

        $this->expectException(PoException::class);
        $this->expectExceptionMessage('text for 2 differs');

        $forms->fromIcu(self::plural('{n, plural, =2 {two} one {one} other {other}}'));
    }

    #[Test]
    public function anOffsetIsRefused(): void
    {
        $this->expectException(PoException::class);
        $this->expectExceptionMessage('offset');

        PluralForms::fromHeader('nplurals=2; plural=n != 1;', 'en')->fromIcu(self::plural('{n, plural, offset:1 other {x}}'));
    }

    #[Test]
    #[DataProvider('provideRefusedCases')]
    public function refused(string $header, string $message): void
    {
        $this->expectException(PoException::class);
        $this->expectExceptionMessage($message);

        PluralForms::fromHeader($header, 'en');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideRefusedCases(): iterable
    {
        yield 'not a header' => ['plural=n != 1', 'is not "nplurals=N; plural=…;"'];

        yield 'no forms' => ['nplurals=0; plural=0;', 'at least 1'];

        yield 'a form beyond nplurals' => ['nplurals=2; plural=n;', 'it gives 2 for 2, nplurals is 2'];
    }

    #[Test]
    public function aFormulaFarFromCldrIsRefused(): void
    {
        $this->expectException(PoException::class);
        $this->expectExceptionMessage('differs from CLDR on more than 1000 numbers');

        PluralForms::fromHeader('nplurals=20; plural=n % 20;', 'ja')->toIcu(array_map(static fn (int $form): Types => self::text('form ' . $form), range(0, 19)));
    }

    #[Test]
    public function theFormCountMustMatch(): void
    {
        $this->expectException(PoException::class);
        $this->expectExceptionMessage('1 plural forms where Plural-Forms says 2');

        (new PluralForms(2, new PluralFormula('n != 1'), 'en'))->toIcu([self::text('x')]);
    }

    #[Test]
    public function unknownLanguagesHaveNoForms(): void
    {
        $this->assertNull(PluralForms::forLanguage('xx'));
    }
}
