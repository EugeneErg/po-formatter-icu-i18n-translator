<?php

declare(strict_types=1);

namespace EugeneErg\PoFormatterIcuI18nTranslator;

use Closure;
use EugeneErg\IcuI18nTranslator\DataTransferObjects\FilePathContainer;
use EugeneErg\IcuI18nTranslator\DataTransferObjects\Message;
use EugeneErg\IcuI18nTranslator\DataTransferObjects\TranslationFile;
use EugeneErg\IcuI18nTranslator\FileLanguages;
use EugeneErg\IcuI18nTranslator\TemplateMergingFormatterInterface;
use EugeneErg\ICUMessageFormatParser\DataTransferObjects\AbstractSelect;
use EugeneErg\ICUMessageFormatParser\DataTransferObjects\Plural;
use EugeneErg\ICUMessageFormatParser\DataTransferObjects\Types;
use EugeneErg\PoFormatterIcuI18nTranslator\Exceptions\PoException;
use EugeneErg\PoFormatterIcuI18nTranslator\Gettext\PluralForms;
use EugeneErg\PoFormatterIcuI18nTranslator\Gettext\PluralFormula;
use EugeneErg\PoFormatterIcuI18nTranslator\Po\Block;
use EugeneErg\PoFormatterIcuI18nTranslator\Po\Entry;
use EugeneErg\PoFormatterIcuI18nTranslator\Po\MessageSyntax;
use EugeneErg\PoFormatterIcuI18nTranslator\Po\PoReader;
use EugeneErg\PoFormatterIcuI18nTranslator\Po\PoString;

use function array_fill;
use function array_slice;
use function array_unique;
use function count;

/**
 * gettext PO files: the source texts (msgid) and one translation (msgstr).
 *
 * - The key is the one gettext makes: msgctxt and msgid joined by EOT.
 * - Plural forms follow the file's Plural-Forms formula (see PluralForms), the source ones
 *   the formula of the source language.
 * - "c-format" and "php-format" texts are printf, the others plain text (see MessageSyntax).
 * - A fuzzy msgstr is a translation that waits for a person (Message::$machine); a fuzzy one
 *   with a previous msgid ("#|", msgmerge's guess from another text) or an empty one is none.
 *   On export a machine translation is written fuzzy, a person's without the flag.
 *
 * A .po is brought up to date with its .pot as msgmerge does (formatOverTemplate()).
 *
 * A PO file does not name its source language: it is given to the constructor, English by default.
 * The Language header is written as gettext writes it, "de_DE".
 */
final readonly class PoFormatter implements TemplateMergingFormatterInterface
{
    /**
     * @param string $printf the flag of a new entry with arguments: "c-format", or "php-format" for PHP
     *                       projects such as WordPress, whose tools check that flag; an entry already in a
     *                       file keeps its own
     *
     * @throws PoException for another flag
     */
    public function __construct(
        private string $sourceLocale = 'en',
        private PoReader $reader = new PoReader(),
        private MessageSyntax $syntax = new MessageSyntax(),
        private string $printf = 'c-format',
    ) {
        if ($printf !== 'c-format' && $printf !== 'php-format') {
            throw PoException::noPoForm('printf texts flagged "' . $printf . '": only c-format and php-format are printf flags');
        }
    }

    /**
     * The language as gettext names it: "de_DE", not "de-DE".
     */
    private static function language(string $locale): string
    {
        return str_replace('-', '_', $locale);
    }

    /**
     * The message as one plural over n: text around it goes into each form.
     */
    private static function plural(Types $message): Plural|null
    {
        $selects = array_keys(array_filter($message->types, static fn (object $type): bool => $type instanceof AbstractSelect));

        if ($selects === []) {
            return null;
        }

        $plural = $message->types[$selects[0]];

        if (count($selects) > 1 || !$plural instanceof Plural || $plural->value !== PluralForms::VARIABLE) {
            throw PoException::noPoForm('a select, a selectordinal, a plural over another variable than n, or several plurals');
        }

        $before = array_slice($message->types, 0, $selects[0]);
        $after = array_slice($message->types, $selects[0] + 1);

        return $plural->mapOptions(static fn (Types $option): Types => new Types([...$before, ...$option->types, ...$after]));
    }

    private static function hasArguments(Types $message): bool
    {
        return array_diff($message->getAllVariables(), [PluralForms::VARIABLE]) !== [];
    }

    /**
     * @param array<string, string> $headers
     */
    private static function targetForms(array $headers, string $target): PluralForms
    {
        if (isset($headers['Plural-Forms'])) {
            return PluralForms::fromHeader($headers['Plural-Forms'], $target);
        }

        return PluralForms::forLanguage($target) ?? throw PoException::invalid('no Plural-Forms header, and no known plural rule for "' . $target . '"');
    }

    /**
     * @param list<Block> $blocks
     *
     * @return array<string, string>
     */
    private static function headers(array $blocks): array
    {
        foreach ($blocks as $block) {
            if ($block->entry?->isHeader() === true) {
                $headers = [];

                foreach (explode("\n", $block->entry->msgstr[0] ?? '') as $line) {
                    $parts = explode(':', $line, 2);

                    if (count($parts) === 2) {
                        $headers[trim($parts[0])] = trim($parts[1]);
                    }
                }

                return $headers;
            }
        }

        return [];
    }

    /**
     * @param list<string> $comments
     * @param array<string, string> $headers
     */
    private static function headerBlock(array $comments, array $headers): string
    {
        $text = '';

        foreach ($headers as $name => $value) {
            $text .= $name . ': ' . $value . "\n";
        }

        return implode("\n", [...$comments, 'msgid ""', 'msgstr ""', ...array_map(static fn (string $line): string => '"' . PoString::escape($line) . '"', $text === '' ? [] : PoString::afterBreaks($text))]);
    }

    /**
     * @param array<int, string> $msgstr
     *
     * @return list<string>
     */
    private static function msgstrLines(array $msgstr, bool $plural): array
    {
        if (!$plural) {
            return [PoString::lines('msgstr', $msgstr[0] ?? '')];
        }

        $lines = [];

        foreach ($msgstr as $form => $text) {
            $lines[] = PoString::lines('msgstr[' . $form . ']', $text);
        }

        return $lines;
    }

    /**
     * The extracted comments ("#.") of an entry, one per line: what the programmer explains to a translator.
     */
    private static function note(Entry $entry): string|null
    {
        $lines = [];

        foreach ($entry->comments as $comment) {
            if (str_starts_with($comment, '#.')) {
                $lines[] = trim(substr($comment, 2));
            }
        }

        $note = trim(implode("\n", $lines));

        return $note === '' ? null : $note;
    }

    /**
     * @return list<string>
     */
    private static function comments(Block $block): array
    {
        return array_values(array_filter($block->lines, static fn (string $line): bool => str_starts_with($line, '#') && !str_starts_with($line, '#~')));
    }

    /**
     * An entry no longer in the source, kept as msgmerge keeps it: translator comments and flags,
     * the rest behind "#~".
     */
    private static function obsolete(Block $block): string
    {
        $lines = [];

        foreach ($block->lines as $line) {
            if (str_starts_with($line, '#')) {
                if (str_starts_with($line, '# ') || $line === '#' || str_starts_with($line, '#,') || str_starts_with($line, '#~')) {
                    $lines[] = $line;
                }
            } else {
                $lines[] = '#~ ' . $line;
            }
        }

        return implode("\n", $lines);
    }

    /**
     * The header of a .po with the POT-Creation-Date of its template, as msgmerge takes it.
     *
     * @param array<string, string> $headers of the .po
     * @param array<string, string> $template the headers of the template
     */
    private static function dated(Block $block, array $headers, array $template): string
    {
        $date = $template['POT-Creation-Date'] ?? null;

        return $date === null || ($headers['POT-Creation-Date'] ?? null) === $date
            ? $block->text()
            : self::headerBlock(self::comments($block), [...$headers, 'POT-Creation-Date' => $date]);
    }

    /**
     * Whether a comment line is a translator's ("# …"), which only the .po has.
     */
    private static function isTranslators(string $comment): bool
    {
        return $comment === '#' || str_starts_with($comment, '# ');
    }

    /**
     * An entry of the template as the .po has it, as msgmerge writes it: the translator's comments and the
     * translation of the .po; the notes, references and flags of the template; fuzzy, with its previous msgid,
     * when the .po has it fuzzy.
     *
     * @param Closure(): int $forms the number of plural forms of the translation
     */
    private static function merged(Block $block, Entry $entry, Entry|null $own, Closure $forms): string
    {
        $fuzzy = $own?->isFuzzy() === true;
        $flags = [...($fuzzy ? ['fuzzy'] : []), ...array_values(array_filter($entry->flags, static fn (string $flag): bool => $flag !== 'fuzzy'))];
        $comments = [
            ...array_filter($own === null ? [] : $own->comments, self::isTranslators(...)),
            ...array_filter(self::comments($block), static fn (string $comment): bool => !self::isTranslators($comment) && !str_starts_with($comment, '#,') && !str_starts_with($comment, '#|')),
            ...($flags === [] ? [] : ['#, ' . implode(', ', array_unique($flags))]),
            ...($fuzzy ? array_filter($own->comments, static fn (string $comment): bool => str_starts_with($comment, '#|')) : []),
        ];
        $plural = $entry->msgidPlural !== null;
        $msgstr = match (true) {
            $own !== null && ($own->msgidPlural !== null) === $plural => $own->msgstr,
            $plural => array_fill(0, $forms(), ''),
            default => [''],
        };

        return implode("\n", [...$comments, ...$entry->head, ...self::msgstrLines($msgstr, $plural)]);
    }

    private static function same(string $first, string $second): bool
    {
        return strtolower(str_replace('-', '_', $first)) === strtolower(str_replace('-', '_', $second));
    }

    public function languages(): FileLanguages
    {
        return FileLanguages::SourceAndTarget;
    }

    /**
     * @param string $locale the language of the translation when the header has no Language
     */
    public function parse(string $content, string $locale): TranslationFile
    {
        $blocks = $this->reader->read($content);
        $headers = self::headers($blocks);
        $target = ($headers['Language'] ?? '') !== '' ? $headers['Language'] : $locale;
        $translated = !self::same($target, $this->sourceLocale);
        $sourceForms = $this->sourceForms();
        $targetForms = null;
        $trees = [$this->sourceLocale => []];

        if ($translated) {
            $trees[$target] = [];
        }

        foreach ($blocks as $block) {
            $entry = $block->entry;

            if ($entry === null || $entry->isHeader()) {
                continue;
            }

            try {
                $plural = $entry->msgidPlural !== null;
                $note = self::note($entry);
                $trees[$this->sourceLocale][$entry->key()] = new Message(
                    $plural
                        ? new Types([$sourceForms->toIcu([$this->syntax->toIcu($entry->msgid, $entry->flags), $this->syntax->toIcu($entry->msgidPlural, $entry->flags)])])
                        : $this->syntax->toIcu($entry->msgid, $entry->flags),
                    $entry->msgctxt,
                    $note,
                );

                if ($translated && ($entry->isTranslated() || $entry->isMachine())) {
                    $targetForms ??= self::targetForms($headers, $target);
                    $trees[$target][$entry->key()] = new Message(
                        $plural
                            ? new Types([$targetForms->toIcu(array_values(array_map(fn (string $form): Types => $this->syntax->toIcu($form, $entry->flags), $entry->msgstr)))])
                            : $this->syntax->toIcu($entry->msgstr[0] ?? '', $entry->flags),
                        $entry->msgctxt,
                        $note,
                        $entry->isFuzzy(),
                    );
                }
            } catch (PoException $exception) {
                throw PoException::inEntry($entry->msgid, $exception);
            }
        }

        return new TranslationFile($this->sourceLocale, array_map(static fn (array $tree): FilePathContainer => new FilePathContainer($tree), $trees));
    }

    public function format(TranslationFile $file): string
    {
        [$target, $translations] = $this->target($file);
        $headers = ['MIME-Version' => '1.0', 'Content-Type' => 'text/plain; charset=UTF-8', 'Content-Transfer-Encoding' => '8bit'];

        if ($target !== null) {
            $headers = ['Language' => self::language($target), ...$headers];
            $forms = PluralForms::forLanguage($target);

            if ($forms !== null) {
                $headers['Plural-Forms'] = $forms->header();
            }
        }

        $blocks = [self::headerBlock([], $headers)];

        foreach ($this->sourceMessages($file) as $key => $message) {
            $blocks[] = $this->newEntry($key, $message, $translations?->children[$key] ?? null, $headers, $target);
        }

        return implode("\n\n", $blocks) . "\n";
    }

    /**
     * The file as it is, with the translations of $file written in: comments, references, flags,
     * obsolete entries and the header stay. An entry whose translation changed loses its fuzzy
     * flag; one no longer in the source becomes obsolete ("#~"), as msgmerge does; new ones are
     * added after the last entry.
     */
    public function formatOver(TranslationFile $file, string $base): string
    {
        [$target, $translations] = $this->target($file);
        $blocks = $this->reader->read($base);
        $headers = self::headers($blocks);
        $messages = $this->sourceMessages($file);

        if ($target !== null) {
            $language = $headers['Language'] ?? '';

            if ($language !== '' && !self::same($language, $target)) {
                throw PoException::invalid('the file is in "' . $language . '", not "' . $target . '"');
            }

            $added = $language === '' ? ['Language' => self::language($target)] : [];
            // msgfmt needs Plural-Forms for plural entries only
            $plurals = array_filter($messages, static fn (Message $message): bool => self::plural($message->types) !== null) !== [];
            $forms = isset($headers['Plural-Forms']) || !$plurals ? null : PluralForms::forLanguage($target);

            if ($forms !== null) {
                $added['Plural-Forms'] = $forms->header();
            }

            $headers = [...$headers, ...$added];
        } else {
            $added = [];
        }

        $texts = [];
        $obsolete = [];
        $seen = [];

        foreach ($blocks as $block) {
            $entry = $block->entry;

            if ($entry === null) {
                $obsolete[] = $block->text();
            } elseif ($entry->isHeader()) {
                $texts[] = $added === [] ? $block->text() : self::headerBlock(self::comments($block), $headers);
            } elseif (isset($messages[$entry->key()])) {
                $seen[$entry->key()] = true;
                $texts[] = $this->updated($block, $entry, $translations?->children[$entry->key()] ?? null, $headers, $target);
            } else {
                $obsolete[] = self::obsolete($block);
            }
        }

        foreach ($messages as $key => $message) {
            if (!isset($seen[$key])) {
                $texts[] = $this->newEntry($key, $message, $translations?->children[$key] ?? null, $headers, $target, true);
            }
        }

        return implode("\n\n", [...$texts, ...$obsolete]) . "\n";
    }

    /**
     * The .po brought up to date with its .pot, as msgmerge does: the entries and their order are those of the
     * template, and what it says of each (notes for translators, references, flags); the header, the translator's
     * comments, the translations and their fuzzy flag are those of the .po, which keeps an entry no longer in the
     * template as obsolete ("#~"); POT-Creation-Date is the template's. Then the translations of $file are
     * written in, as formatOver() does. The result is that of msgmerge --previous, but for the order of flags.
     */
    public function formatOverTemplate(TranslationFile $file, string $base, string $template): string
    {
        $header = null;
        $entries = [];
        $kept = [];
        $current = $this->reader->read($base);
        $blocks = $this->reader->read($template);

        foreach ($current as $block) {
            match (true) {
                $block->entry === null => $kept[] = $block->text(),
                $block->entry->isHeader() => $header ??= self::dated($block, self::headers($current), self::headers($blocks)),
                default => $entries[$block->entry->key()] = $block,
            };
        }

        [$target] = $this->target($file);
        $forms = static fn (): int => $target === null ? 2 : self::targetForms(self::headers($current), $target)->count;
        $texts = [];

        foreach ($blocks as $block) {
            $entry = $block->entry;

            if ($entry?->isHeader() === true) {
                $header ??= $block->text();
            } elseif ($entry !== null) {
                $texts[] = self::merged($block, $entry, ($entries[$entry->key()] ?? null)?->entry, $forms);
                unset($entries[$entry->key()]);
            }
        }

        // the entries of the .po the template no longer has: formatOver() keeps them obsolete
        foreach ($entries as $block) {
            $texts[] = $block->text();
        }

        return $this->formatOver($file, implode("\n\n", [...($header === null ? [] : [$header]), ...$texts, ...$kept]) . "\n");
    }

    /**
     * @return array{string|null, FilePathContainer|null} the target language and its texts
     */
    private function target(TranslationFile $file): array
    {
        $target = $file->targetLocales()[0] ?? null;

        return [$target === null ? null : str_replace('_', '-', $target), $target === null ? null : $file->trees[$target]];
    }

    /**
     * @return array<string, Message>
     */
    private function sourceMessages(TranslationFile $file): array
    {
        $messages = [];

        foreach (($file->source() ?? new FilePathContainer())->children as $key => $message) {
            if (!$message instanceof Message) {
                throw PoException::noPoForm('the group "' . $key . '": a PO file has flat keys');
            }

            $messages[(string) $key] = $message;
        }

        return $messages;
    }

    /**
     * An entry of the file with its translation written in, or as it was when it already says it.
     *
     * @param array<string, string> $headers
     */
    private function updated(Block $block, Entry $entry, FilePathContainer|Message|null $translation, array $headers, string|null $target): string
    {
        if (!$translation instanceof Message || $target === null) {
            return $block->text();
        }

        try {
            $msgstr = $this->msgstr($translation->types, $entry->flags, $entry->msgidPlural !== null, $headers, $target);
        } catch (PoException $exception) {
            throw PoException::inEntry($entry->msgid, $exception);
        }

        $machine = $translation->machine === true;

        if ($msgstr === $entry->msgstr && ($machine ? $entry->isMachine() : $entry->isTranslated())) {
            return $block->text();
        }

        // a translation is written: fuzzy only while it waits for a person; a previous msgid ("#|") goes
        $comments = [];
        $flagged = false;

        foreach (self::comments($block) as $comment) {
            if (str_starts_with($comment, '#,')) {
                $flags = array_values(array_filter(array_map('trim', explode(',', substr($comment, 2))), static fn (string $flag): bool => $flag !== '' && $flag !== 'fuzzy'));
                $flags = $machine && !$flagged ? ['fuzzy', ...$flags] : $flags;
                $flagged = $flagged || $machine;
                $comment = $flags === [] ? null : '#, ' . implode(', ', $flags);
            } elseif (str_starts_with($comment, '#|') && $entry->isFuzzy()) {
                $comment = null;
            }

            if ($comment !== null) {
                $comments[] = $comment;
            }
        }

        if ($machine && !$flagged) {
            $comments[] = '#, fuzzy'; // the flags come after the other comments
        }

        return implode("\n", [...$comments, ...$entry->head, ...self::msgstrLines($msgstr, $entry->msgidPlural !== null)]);
    }

    /**
     * The msgid of a message: as its key has it when they say the same, "%1$s" or "%s".
     *
     * @param list<string> $flags
     */
    private function msgid(string $key, Types $text, array $flags): string
    {
        try {
            $same = (string) $this->syntax->toIcu($key, $flags) === (string) $text;
        } catch (PoException) {
            $same = false; // a key that is not a text of the file
        }

        return $same ? $key : $this->syntax->fromIcu($text, $flags);
    }

    /**
     * @param array<string, string> $headers
     * @param bool $update an entry of a file that is updated has to be found by its text the next time: a message with a
     *                     key of its own, "menu.open" of a JSON file, would be a new entry every time, and what a person
     *                     wrote in the file would go to the obsolete ones
     */
    private function newEntry(string $key, Message $source, FilePathContainer|Message|null $translated, array $headers, string|null $target, bool $update = false): string
    {
        // a PO entry is known by its text: the source text is its msgid, a context stays its context
        [$msgctxt, $text] = Entry::split($key);
        $message = $source->types;
        $translation = $translated instanceof Message ? $translated->types : null;
        $msgid = $key;
        $flags = self::hasArguments($message) || ($translation !== null && self::hasArguments($translation)) ? [$this->printf] : [];
        $plural = self::plural($message);
        $lines = $source->note === null ? [] : array_map(
            static fn (string $line): string => rtrim('#. ' . $line),
            explode("\n", $source->note),
        );

        $written = $translated instanceof Message && $translated->machine === true ? ['fuzzy', ...$flags] : $flags;

        if ($written !== []) {
            $lines[] = '#, ' . implode(', ', $written);
        }

        try {
            if ($msgctxt !== null) {
                $lines[] = PoString::lines('msgctxt', $msgctxt);
            }

            if ($plural === null) {
                $msgid = $this->msgid($text, $message, $flags);
                $lines[] = PoString::lines('msgid', $msgid);
                $msgstr = $translation !== null && $target !== null ? $this->msgstr($translation, $flags, false, $headers, $target) : [''];
            } else {
                $source = $this->sourceForms()->fromIcu($plural);
                $msgid = $this->msgid($text, $source[0] ?? $plural->other, $flags);
                $lines[] = PoString::lines('msgid', $msgid);
                $lines[] = PoString::lines('msgid_plural', $this->syntax->fromIcu($source[1] ?? $plural->other, $flags));
                $msgstr = $translation !== null && $target !== null
                    ? $this->msgstr($translation, $flags, true, $headers, $target)
                    : array_fill(0, $target === null ? 2 : self::targetForms($headers, $target)->count, '');
            }
        } catch (PoException $exception) {
            throw PoException::inEntry($msgid, $exception);
        }

        if ($update && $msgid !== $text) {
            throw PoException::keyOfItsOwn($key);
        }

        return implode("\n", [...$lines, ...self::msgstrLines($msgstr, $plural !== null)]);
    }

    /**
     * The msgstr of a translation: one text, or the plural forms of the target language.
     *
     * @param list<string> $flags
     * @param array<string, string> $headers
     *
     * @return array<int, string>
     */
    private function msgstr(Types $translation, array $flags, bool $plural, array $headers, string $target): array
    {
        if (!$plural) {
            if (self::plural($translation) !== null) {
                throw PoException::noPoForm('a plural in an entry without msgid_plural');
            }

            return [$this->syntax->fromIcu($translation, $flags)];
        }

        $forms = self::targetForms($headers, $target);
        $icu = self::plural($translation);
        $texts = $icu === null ? array_fill(0, $forms->count, $translation) : $forms->fromIcu($icu);

        return array_map(fn (Types $form): string => $this->syntax->fromIcu($form, $flags), $texts);
    }

    private function sourceForms(): PluralForms
    {
        $forms = PluralForms::forLanguage($this->sourceLocale) ?? new PluralForms(2, new PluralFormula('n != 1'), 'en');

        if ($forms->count !== 2) {
            throw PoException::noPoForm('a source language of ' . $forms->count . ' plural forms: msgid and msgid_plural are two');
        }

        return $forms;
    }
}
