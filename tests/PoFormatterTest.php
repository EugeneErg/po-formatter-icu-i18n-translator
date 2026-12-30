<?php

declare(strict_types=1);

namespace Tests;

use EugeneErg\IcuI18nTranslator\DataTransferObjects\FilePathContainer;
use EugeneErg\IcuI18nTranslator\DataTransferObjects\Message;
use EugeneErg\IcuI18nTranslator\DataTransferObjects\TranslationFile;
use EugeneErg\IcuI18nTranslator\FileLanguages;
use EugeneErg\IcuI18nTranslator\ImportMode;
use EugeneErg\IcuI18nTranslator\Testing\InMemoryTranslator;
use EugeneErg\ICUMessageFormatParser\Parser;
use EugeneErg\PoFormatterIcuI18nTranslator\Exceptions\PoException;
use EugeneErg\PoFormatterIcuI18nTranslator\PoFormatter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function strlen;

/**
 * @internal
 */
final class PoFormatterTest extends TestCase
{
    private const INTEGER = '::precision-integer ,_';

    /**
     * @param array<string, string> $source
     * @param array<string, string> $russian
     */
    private static function file(array $source, array $russian): TranslationFile
    {
        $parse = static fn (string $icu): Message => new Message((new Parser())->parse($icu));

        return new TranslationFile('en', ['en' => new FilePathContainer(array_map($parse, $source)), 'ru' => new FilePathContainer(array_map($parse, $russian))]);
    }

    /**
     * @return array<array-key, string>
     */
    private static function plain(FilePathContainer $tree): array
    {
        return array_map(static fn (Message $child): string => (string) $child->types, array_filter($tree->children, static fn (FilePathContainer|Message $child): bool => $child instanceof Message));
    }

    #[Test]
    public function aByteOrderMarkAndNoFinalLineBreak(): void
    {
        $file = (new PoFormatter())->parse("\xEF\xBB\xBFmsgid \"\"\nmsgstr \"Language: de\\n\"\n\nmsgid \"a\"\nmsgstr \"b\"", 'fr');

        $this->assertSame(['a' => 'b'], self::plain($file->trees['de']));
    }

    #[Test]
    public function msgctxtIsTheContextAndExtractedCommentsAreTheNote(): void
    {
        $po = "msgid \"\"\nmsgstr \"Language: fr\\n\"\n\n"
            . "#  translator comment\n#. A button\n#.\n#. on the toolbar\n#: src/a.php:1\nmsgctxt \"menu\"\nmsgid \"Open\"\nmsgstr \"Ouvrir\"\n\n"
            . "msgid \"Close\"\nmsgstr \"\"\n";
        $file = (new PoFormatter())->parse($po, 'fr');

        foreach (['en', 'fr'] as $locale) {
            $open = $file->trees[$locale]->children["menu\x04Open"] ?? null;
            $this->assertInstanceOf(Message::class, $open);
            $this->assertSame('menu', $open->context);
            $this->assertSame("A button\n\non the toolbar", $open->note);
        }

        $close = $file->trees['en']->children['Close'] ?? null;
        $this->assertInstanceOf(Message::class, $close);
        $this->assertNull($close->context);
        $this->assertNull($close->note);
    }

    #[Test]
    public function aNewEntryGetsItsNoteAsExtractedComments(): void
    {
        $file = new TranslationFile('en', ['en' => new FilePathContainer([
            "menu\x04Open %d" => new Message((new Parser())->parse('Open {arg1_d}'), 'menu', "A button\n\non the toolbar"),
        ])]);

        $this->assertSame(
            "#. A button\n#.\n#. on the toolbar\n#, c-format\nmsgctxt \"menu\"\nmsgid \"Open %d\"\nmsgstr \"\"\n",
            substr((new PoFormatter())->format($file), strlen("msgid \"\"\nmsgstr \"\"\n\"MIME-Version: 1.0\\n\"\n\"Content-Type: text/plain; charset=UTF-8\\n\"\n\"Content-Transfer-Encoding: 8bit\\n\"\n\n")),
        );
    }

    #[Test]
    public function updatingWithoutATranslationLeavesTheEntry(): void
    {
        $base = "msgid \"a\"\nmsgstr \"\"\n";

        $this->assertSame($base, (new PoFormatter())->formatOver(new TranslationFile('en', ['en' => new FilePathContainer(['a' => new Message((new Parser())->parse('a'))])]), $base));
        $this->assertSame($base, (new PoFormatter())->formatOver(self::file(['a' => 'a'], []), $base));
    }

    #[Test]
    public function aTextForAllFormsAndAPluralWhereNoneIs(): void
    {
        $base = "msgid \"\"\nmsgstr \"Language: ru\\n\"\n\nmsgid \"a\"\nmsgid_plural \"as\"\nmsgstr[0] \"\"\nmsgstr[1] \"\"\nmsgstr[2] \"\"\n";

        $this->assertStringContainsString("msgstr[0] \"x\"\nmsgstr[1] \"x\"\nmsgstr[2] \"x\"", (new PoFormatter())->formatOver(self::file(['a' => '{n, plural, one {a} other {as}}'], ['a' => 'x']), $base));

        $this->expectException(PoException::class);
        $this->expectExceptionMessage('msgid "b": A PO file has no form for a plural in an entry without msgid_plural');

        (new PoFormatter())->formatOver(self::file(['b' => 'b'], ['b' => '{n, plural, other {x}}']), "msgid \"b\"\nmsgstr \"\"\n");
    }

    #[Test]
    public function theSourceLanguageNeedsTwoForms(): void
    {
        $this->expectException(PoException::class);
        $this->expectExceptionMessage('a source language of 1 plural forms');

        (new PoFormatter('ja'))->parse("msgid \"a\"\nmsgid_plural \"as\"\nmsgstr[0] \"\"\n", 'ja');
    }

    #[Test]
    public function anUnknownSourceLanguageCountsAsEnglish(): void
    {
        $file = (new PoFormatter('xx'))->parse("msgid \"a\"\nmsgid_plural \"as\"\nmsgstr[0] \"\"\nmsgstr[1] \"\"\n", 'xx');

        $this->assertSame(['a' => '{n, plural, one {a} other {as}}'], self::plain($file->trees['xx']));
    }

    #[Test]
    public function groupsAndNumbersWithoutPrintfFormAreRefused(): void
    {
        try {
            (new PoFormatter())->format(new TranslationFile('en', ['en' => new FilePathContainer(['g' => new FilePathContainer()])]));
            self::fail('No exception');
        } catch (PoException $exception) {
            $this->assertStringContainsString('flat keys', $exception->getMessage());
        }

        $this->expectException(PoException::class);
        $this->expectExceptionMessage('{arg1, number, ::percent}');

        (new PoFormatter())->formatOver(self::file(['a' => 'a'], ['a' => '{arg1, number, ::percent}']), "#, c-format\nmsgid \"a\"\nmsgstr \"\"\n");
    }

    #[Test]
    public function languages(): void
    {
        $this->assertSame(FileLanguages::SourceAndTarget, (new PoFormatter())->languages());
    }

    #[Test]
    public function aFileIsReadAsIcu(): void
    {
        $file = (new PoFormatter())->parse($this->fixture('ru.po'), 'de');
        $number = '{arg1, number, ' . self::INTEGER . '}';

        $this->assertSame(['en', 'ru'], array_keys($file->trees));
        $this->assertSame([
            "menu\x04Open %s" => 'Open {arg1}',
            'Hello, world' => 'Hello, world',
            '%d file' => '{n, plural, one {' . $number . ' file} other {' . $number . ' files}}',
            'Discount: 100% {sure}' => "Discount: 100% '{'sure'}'",
            "Line one\nLine two" => "Line one\nLine two",
        ], self::plain($file->trees['en']));
        // the fuzzy and the empty entries are not translations
        $this->assertSame([
            "menu\x04Open %s" => 'Открыть {arg1}',
            '%d file' => '{n, plural, one {' . $number . ' файл} few {' . $number . ' файла} many {' . $number . ' файлов} other {' . $number . ' файлов}}',
            "Line one\nLine two" => "Строка один\nСтрока два",
        ], self::plain($file->trees['ru']));
    }

    #[Test]
    public function aFileIsUpdatedInPlace(): void
    {
        $base = $this->fixture('ru.po');
        $memory = new InMemoryTranslator(['po' => new PoFormatter()], ['Hello, world' => 'Привет, мир', 'Discount: 100% {sure}' => 'Скидка: 100% {точно}']);
        $memory->translator->addFile('po', 'messages', $base, 'en');

        // machine translations are written fuzzy; the fuzzy guess loses its "#|"; nothing else changes
        $this->assertSame($this->fixture('ru.updated.po'), $memory->translator->updateFile('po', 'messages', $base));
        $this->assertSame(['Hello, world', 'Discount: 100% {sure}'], $memory->machine->requests);
    }

    #[Test]
    public function aFuzzyTranslationWaitsForAPerson(): void
    {
        $po = "msgid \"\"\nmsgstr \"Language: ru\\n\"\n\n#, fuzzy\nmsgid \"Yes\"\nmsgstr \"Да\"\n\n#, fuzzy\n#| msgid \"Old\"\nmsgid \"No\"\nmsgstr \"Старое\"\n\nmsgid \"Ok\"\nmsgstr \"Хорошо\"\n";
        $ru = (new PoFormatter())->parse($po, 'ru')->trees['ru']->children;

        $this->assertInstanceOf(Message::class, $ru['Yes'] ?? null);
        $this->assertTrue($ru['Yes']->machine);
        $this->assertArrayNotHasKey('No', $ru, 'msgmerge\'s guess from another text');
        $this->assertInstanceOf(Message::class, $ru['Ok'] ?? null);
        $this->assertFalse($ru['Ok']->machine);
    }

    #[Test]
    public function theMarkFollowsWhoMadeTheTranslation(): void
    {
        $base = "msgid \"\"\nmsgstr \"Language: ru\\n\"\n\n#, fuzzy, c-format\nmsgid \"A %d\"\nmsgstr \"А %d\"\n\n#: x.c:1\nmsgid \"B\"\nmsgstr \"Б\"\n\nmsgid \"C\"\nmsgstr \"В\"\n";
        $file = new TranslationFile('en', [
            'en' => new FilePathContainer([
                'A %d' => new Message((new Parser())->parse('A {arg1_d}')),
                'B' => new Message((new Parser())->parse('B')),
                'C' => new Message((new Parser())->parse('C')),
            ]),
            'ru' => new FilePathContainer([
                'A %d' => new Message((new Parser())->parse('А {arg1_d}'), machine: false),
                'B' => new Message((new Parser())->parse('Б'), machine: true),
                'C' => new Message((new Parser())->parse('В'), machine: false),
            ]),
        ]);

        $this->assertSame(
            "msgid \"\"\nmsgstr \"Language: ru\\n\"\n\n#, c-format\nmsgid \"A %d\"\nmsgstr \"А %d\"\n\n#: x.c:1\n#, fuzzy\nmsgid \"B\"\nmsgstr \"Б\"\n\nmsgid \"C\"\nmsgstr \"В\"\n",
            (new PoFormatter())->formatOver($file, $base),
        );
    }

    #[Test]
    public function aNewEntryOfAMachineTranslationIsFuzzy(): void
    {
        $file = new TranslationFile('en', [
            'en' => new FilePathContainer(['A %d' => new Message((new Parser())->parse('A {arg1_d}'))]),
            'ru' => new FilePathContainer(['A %d' => new Message((new Parser())->parse('А {arg1_d}'), machine: true)]),
        ]);

        $this->assertStringEndsWith("\n\n#, fuzzy, c-format\nmsgid \"A %d\"\nmsgstr \"А %d\"\n", (new PoFormatter())->format($file));
    }

    #[Test]
    public function aPhpProjectFlagsItsNewEntriesPhpFormat(): void
    {
        $file = new TranslationFile('en', [
            'en' => new FilePathContainer(['A %d' => new Message((new Parser())->parse('A {arg1_d}')), 'B' => new Message((new Parser())->parse('B'))]),
            'de-DE' => new FilePathContainer(['A %d' => new Message((new Parser())->parse('Ein {arg1_d}'))]),
        ]);
        $php = new PoFormatter(printf: 'php-format');

        $this->assertStringEndsWith("\n\n#, php-format\nmsgid \"A %d\"\nmsgstr \"Ein %d\"\n\nmsgid \"B\"\nmsgstr \"\"\n", $php->format($file));
        $this->assertStringContainsString(
            "#, c-format\nmsgid \"A %d\"\nmsgstr \"Ein %d\"\n\n#, php-format\nmsgid \"B %s\"",
            $php->formatOver(new TranslationFile('en', [
                'en' => new FilePathContainer(['A %d' => new Message((new Parser())->parse('A {arg1_d}')), 'B %s' => new Message((new Parser())->parse('B {arg1_s}'))]),
                'de-DE' => new FilePathContainer(['A %d' => new Message((new Parser())->parse('Ein {arg1_d}'))]),
            ]), "msgid \"\"\nmsgstr \"Language: de_DE\\n\"\n\n#, c-format\nmsgid \"A %d\"\nmsgstr \"\"\n"),
            'an entry in the file keeps its flag, a new one takes the project\'s',
        );
    }

    #[Test]
    public function theLanguageIsWrittenAsGettextWritesIt(): void
    {
        $file = new TranslationFile('en', [
            'en' => new FilePathContainer(['a' => new Message((new Parser())->parse('a'))]),
            'pt-BR' => new FilePathContainer(['a' => new Message((new Parser())->parse('á'))]),
        ]);

        $this->assertStringContainsString('"Language: pt_BR\\n"', (new PoFormatter())->format($file));
        $this->assertStringContainsString('"Language: pt_BR\\n"', (new PoFormatter())->formatOver($file, "msgid \"\"\nmsgstr \"\"\n\nmsgid \"a\"\nmsgstr \"\"\n"));
        $this->assertSame(['a' => 'á'], self::plain((new PoFormatter())->parse((new PoFormatter())->format($file), 'en')->trees['pt_BR'] ?? new FilePathContainer([])), 'read back; the translator takes pt_BR as pt-BR');
    }

    #[Test]
    public function onlyPrintfFlagsMarkPrintfTexts(): void
    {
        $this->expectExceptionObject(PoException::noPoForm('printf texts flagged "python-format": only c-format and php-format are printf flags'));

        new PoFormatter(printf: 'python-format');
    }

    #[Test]
    public function entriesNoLongerInTheSourceBecomeObsoleteAndNewOnesAreAdded(): void
    {
        $base = "# header comment\nmsgid \"\"\nmsgstr \"Language: ru\\n\"\n\n#. note\n#: a.c:1\n# kept\n#, c-format\nmsgid \"Old %s\"\nmsgstr \"Старое %s\"\n\n#~ msgid \"Older\"\n#~ msgstr \"Древнее\"\n";
        $file = self::file(['New' => 'New'], ['New' => 'Новое']);

        $this->assertSame(
            "# header comment\nmsgid \"\"\nmsgstr \"Language: ru\\n\"\n\n"
            . "msgid \"New\"\nmsgstr \"Новое\"\n\n"
            . "# kept\n#, c-format\n#~ msgid \"Old %s\"\n#~ msgstr \"Старое %s\"\n\n#~ msgid \"Older\"\n#~ msgstr \"Древнее\"\n",
            (new PoFormatter())->formatOver($file, $base),
        );
    }

    /**
     * A JSON file has keys of its own: every update would add the entries anew and take away what people wrote.
     */
    #[Test]
    public function aFileIsNotUpdatedFromMessagesWithKeysOfTheirOwn(): void
    {
        $file = self::file(['menu.open' => 'Open'], ['menu.open' => 'Открыть']);
        $formatter = new PoFormatter();
        $written = $formatter->format($file);

        $this->assertStringContainsString("msgid \"Open\"\nmsgstr \"Открыть\"", $written);
        $this->assertStringContainsString("msgid \"Open %s\"", $formatter->format(self::file(['100%' => 'Open {arg1}'], [])), 'a key that is no printf text');
        $this->expectException(PoException::class);
        $this->expectExceptionMessage('with keys of their own, as "menu.open"');

        $formatter->formatOver($file, $written);
    }

    #[Test]
    public function aNewEntryKeepsTheMsgidOfItsKey(): void
    {
        $file = self::file(["menu\x04Save %1\$s" => 'Save {arg1}', '100%' => '100%'], []);

        $this->assertSame(
            "msgid \"\"\nmsgstr \"Language: ru\\n\"\n\n#, c-format\nmsgctxt \"menu\"\nmsgid \"Save %1\$s\"\nmsgstr \"\"\n\nmsgid \"100%\"\nmsgstr \"\"\n",
            (new PoFormatter())->formatOver($file, "msgid \"\"\nmsgstr \"Language: ru\\n\"\n"),
        );
    }

    #[Test]
    public function aFileIsBroughtUpToDateWithItsTemplateAsMsgmergeDoes(): void
    {
        $template = $this->fixture('de.pot');
        $base = $this->fixture('de.po');
        $memory = new InMemoryTranslator(['po' => new PoFormatter(printf: 'php-format')], ['New' => 'Neu', 'item' => 'Artikel', 'items' => 'Artikel']);
        $memory->translator->addFile('po', 'shop', $template, 'en');
        $memory->translator->importTranslations('po', 'shop', $base, 'de_DE', mode: ImportMode::Changes);

        // the entries, notes, references and flags of the .pot; the header, the translator's comments and the
        // translations of the .po; a guess ("#|") goes with its translation; an entry the .pot lost is obsolete
        $this->assertSame($this->fixture('de.merged.po'), $memory->translator->updateFileFromTemplate('po', 'shop', $base, $template, 'de_DE'));
    }

    #[Test]
    public function anEntryWithoutATranslationGetsTheFormsOfTheLanguage(): void
    {
        $template = "#: a.c:1\n#, php-format\nmsgid \"%d file\"\nmsgid_plural \"%d files\"\nmsgstr[0] \"\"\nmsgstr[1] \"\"\n\n#: b.c:1\nmsgid \"Was plural\"\nmsgstr \"\"\n";
        $base = "#, c-format\nmsgid \"Was plural\"\nmsgid_plural \"Were plural\"\nmsgstr[0] \"Было\"\nmsgstr[1] \"Были\"\nmsgstr[2] \"Были\"\n";
        $file = self::file(['%d file' => '{n, plural, one {# file} other {# files}}', 'Was plural' => 'Was plural'], []);

        $this->assertSame(
            "#: a.c:1\n#, php-format\nmsgid \"%d file\"\nmsgid_plural \"%d files\"\nmsgstr[0] \"\"\nmsgstr[1] \"\"\nmsgstr[2] \"\"\n\n#: b.c:1\nmsgid \"Was plural\"\nmsgstr \"\"\n",
            (new PoFormatter())->formatOverTemplate($file, $base, $template),
            'no header: the template has none either; the flags are the template\'s; a plural no longer one starts anew',
        );
    }

    #[Test]
    public function withoutAHeaderTheFileTakesTheOneOfTheTemplate(): void
    {
        $template = "msgid \"\"\nmsgstr \"Content-Type: text/plain; charset=UTF-8\\n\"\n\nmsgid \"Yes\"\nmsgstr \"\"\n";
        $file = self::file(['Yes' => 'Yes'], ['Yes' => 'Да']);

        $this->assertSame(
            "msgid \"\"\nmsgstr \"\"\n\"Content-Type: text/plain; charset=UTF-8\\n\"\n\"Language: ru\\n\"\n\nmsgid \"Yes\"\nmsgstr \"Да\"\n",
            (new PoFormatter())->formatOverTemplate($file, "msgid \"Yes\"\nmsgstr \"Да\"\n", $template),
        );
    }

    #[Test]
    public function aTemplateGetsItsLanguage(): void
    {
        $template = "msgid \"\"\nmsgstr \"\"\n\"Content-Type: text/plain; charset=UTF-8\\n\"\n\nmsgid \"Yes\"\nmsgstr \"\"\n\nmsgid \"file\"\nmsgid_plural \"files\"\nmsgstr[0] \"\"\nmsgstr[1] \"\"\n";
        $memory = new InMemoryTranslator(['po' => new PoFormatter()], ['Yes' => 'Oui', 'file' => 'fichier', 'files' => 'fichiers']);
        $memory->translator->addFile('po', 'messages', $template, 'en');

        $this->assertSame(
            "msgid \"\"\nmsgstr \"\"\n\"Content-Type: text/plain; charset=UTF-8\\n\"\n\"Language: fr\\n\"\n\"Plural-Forms: nplurals=3; plural=(n == 0 || n == 1) ? 0 : ((n != 0 && n % 1000000 == 0) ? 1 : 2);\\n\"\n\n#, fuzzy\nmsgid \"Yes\"\nmsgstr \"Oui\"\n\n#, fuzzy\nmsgid \"file\"\nmsgid_plural \"files\"\nmsgstr[0] \"fichier\"\nmsgstr[1] \"fichiers\"\nmsgstr[2] \"fichiers\"\n",
            $memory->translator->updateFile('po', 'messages', $template, 'fr'),
        );
    }

    #[Test]
    public function aNewFile(): void
    {
        $file = self::file(
            ["ctx\x04Open {arg1}" => 'Open {arg1}', 'n' => '{n, plural, one {{arg1, number, ' . self::INTEGER . '} file} other {{arg1, number, ' . self::INTEGER . '} files}}', 'lines' => "a\nb"],
            ["ctx\x04Open {arg1}" => 'Открыть {arg1}', 'n' => '{n, plural, one {{arg1, number, ' . self::INTEGER . '} файл} few {{arg1, number, ' . self::INTEGER . '} файла} other {{arg1, number, ' . self::INTEGER . '} файлов}}', 'lines' => "а\nб"],
        );

        $this->assertSame($this->fixture('new.po'), (new PoFormatter())->format($file));
    }

    #[Test]
    public function aSourceOnlyFile(): void
    {
        $file = new TranslationFile('en', ['en' => new FilePathContainer([
            'Yes' => new Message((new Parser())->parse('Yes')),
            'n' => new Message((new Parser())->parse('{n, plural, one {file} other {files}}')),
        ])]);

        $this->assertSame(
            "msgid \"\"\nmsgstr \"\"\n\"MIME-Version: 1.0\\n\"\n\"Content-Type: text/plain; charset=UTF-8\\n\"\n\"Content-Transfer-Encoding: 8bit\\n\"\n\n"
            . "msgid \"Yes\"\nmsgstr \"\"\n\nmsgid \"file\"\nmsgid_plural \"files\"\nmsgstr[0] \"\"\nmsgstr[1] \"\"\n",
            (new PoFormatter())->format($file),
        );
    }

    #[Test]
    #[DataProvider('provideCFormatsComeBackAsTheyWereCases')]
    public function cFormatsComeBackAsTheyWere(string $text, string $icu): void
    {
        $header = "msgid \"\"\nmsgstr \"Language: fr\\n\"\n\n#, c-format\nmsgid \"x\"\nmsgstr ";
        $file = (new PoFormatter())->parse($header . '"' . $text . "\"\n", 'fr');
        $translation = $file->trees['fr']->children['x'] ?? null;

        $this->assertInstanceOf(Message::class, $translation);
        $this->assertSame($icu, (string) $translation->types);
        // written into the file, whose entry says c-format
        $this->assertSame($header . '"' . $text . "\"\n", (new PoFormatter())->formatOver($file, $header . "\"\"\n"));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideCFormatsComeBackAsTheyWereCases(): iterable
    {
        yield 'positions and lengths' => ['%2$s owes %1$ld', '{arg2} owes {arg1_ld, number, ' . self::INTEGER . '}'];

        yield 'unsigned and precision' => ['%u at %.2f%%', '{arg1_u, number, ' . self::INTEGER . '} at {arg2, number, ::.00 ,_ rounding-mode-half-even}%'];

        yield 'a percent sign without arguments' => ['100%%', '100%'];
    }

    #[Test]
    #[DataProvider('provideInvalidFilesAreRefusedCases')]
    public function invalidFilesAreRefused(string $po, string $message): void
    {
        $this->expectException(PoException::class);
        $this->expectExceptionMessage($message);

        (new PoFormatter())->parse($po, 'fr');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideInvalidFilesAreRefusedCases(): iterable
    {
        yield 'an unclosed string' => ["msgid \"a\"\nmsgstr \"b\n", 'line 2: an unclosed string'];

        yield 'an unknown keyword' => ["msgid \"a\"\nmsgfoo \"b\"\n", 'unknown keyword "msgfoo"'];

        yield 'no msgstr' => ["msgid \"a\"\n", 'without msgstr'];

        yield 'no msgid' => ["msgstr \"a\"\n", 'without msgid'];

        yield 'a string without a keyword' => ["\"a\"\nmsgid \"b\"\nmsgstr \"c\"\n", 'a string without a keyword'];

        yield 'python-format' => ["#, python-format\nmsgid \"%(a)s\"\nmsgstr \"\"\n", 'only c-format and php-format'];

        yield 'not a printf format' => ["#, c-format\nmsgid \"%5s\"\nmsgstr \"\"\n", 'as a printf format'];

        yield 'wrong number of forms' => ["msgid \"\"\nmsgstr \"Language: ru\\n\"\n\nmsgid \"a\"\nmsgid_plural \"b\"\nmsgstr[0] \"x\"\nmsgstr[1] \"y\"\n", '2 plural forms where Plural-Forms says 3'];

        yield 'no plural rule' => ["msgid \"\"\nmsgstr \"Language: xx\\n\"\n\nmsgid \"a\"\nmsgid_plural \"b\"\nmsgstr[0] \"x\"\n", 'no known plural rule for "xx"'];
    }

    #[Test]
    #[DataProvider('provideMessagesWithoutPoFormAreRefusedCases')]
    public function messagesWithoutPoFormAreRefused(string $icu, string $message): void
    {
        $this->expectException(PoException::class);
        $this->expectExceptionMessage($message);

        (new PoFormatter())->format(self::file(['k' => 'k'], ['k' => $icu]));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideMessagesWithoutPoFormAreRefusedCases(): iterable
    {
        yield 'a select' => ['{g, select, a {x} other {y}}', 'a select'];

        yield 'a plural over another variable' => ['{count, plural, other {x}}', 'another variable than n'];

        yield 'a placeholder in text' => ['Hi {name}', 'placeholder {name}'];

        yield 'a date' => ['{arg1, date}', 'no form for'];
    }

    #[Test]
    public function aFileOfAnotherLanguageIsRefused(): void
    {
        $this->expectException(PoException::class);
        $this->expectExceptionMessage('the file is in "de", not "ru"');

        (new PoFormatter())->formatOver(self::file(['a' => 'a'], ['a' => 'а']), "msgid \"\"\nmsgstr \"Language: de\\n\"\n");
    }

    private function fixture(string $name): string
    {
        return (string) file_get_contents(__DIR__ . '/fixtures/' . $name);
    }
}
