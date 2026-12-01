<?php

declare(strict_types=1);

namespace EugeneErg\PoFormatterIcuI18nTranslator\Po;

use EugeneErg\PoFormatterIcuI18nTranslator\Exceptions\PoException;
use EugeneErg\StringParser\DataTransferObjects\Item;
use EugeneErg\StringParser\DataTransferObjects\Result;
use EugeneErg\StringParser\DataTransferObjects\Root;
use EugeneErg\StringParser\DataTransferObjects\Value;
use EugeneErg\StringParser\Exceptions\ParseException;
use EugeneErg\StringParser\Parser;

use function in_array;

/**
 * Reads a PO file into blocks: entries are separated by blank lines, as gettext writes them.
 * The keywords and quoted strings of an entry are read by eugene-erg/string-parser.
 */
final readonly class PoReader
{
    private const STRING_END = '(?<!\\\\)(?:\\\\\\\\)*"';

    private Root $grammar;

    public function __construct(private Parser $parser = new Parser())
    {
        $this->grammar = new Root('entry', children: [
            'comment' => new Item('#', '\\n', save: false, exclude: null),
            'string' => new Item('"', self::STRING_END, exclude: null),
        ]);
    }

    /**
     * The content of a quoted string: its values without the closing quote.
     */
    private static function text(Result $string): string
    {
        return substr(implode('', array_map(static fn (Result|Value $part): string => $part instanceof Value ? $part->value : '', $string->children)), 0, -1);
    }

    /**
     * @return list<Block>
     */
    public function read(string $content): array
    {
        if (str_starts_with($content, "\xEF\xBB\xBF")) {
            $content = substr($content, 3);
        }

        $lines = preg_split('/\\r\\n|\\n|\\r/', $content);
        $lines = $lines === false ? [] : $lines;
        $blocks = [];
        $current = [];
        $start = 1;

        foreach ($lines as $number => $line) {
            if (trim($line) === '') {
                if ($current !== []) {
                    $blocks[] = $this->block($current, $start);
                }

                $current = [];
                $start = $number + 2;

                continue;
            }

            $current[] = $line;
        }

        if ($current !== []) {
            $blocks[] = $this->block($current, $start);
        }

        return $blocks;
    }

    /**
     * @param list<string> $lines
     */
    private function block(array $lines, int $start): Block
    {
        try {
            $tree = $this->parser->parse($this->grammar, implode("\n", $lines) . "\n");
        } catch (ParseException $exception) {
            throw PoException::invalid('line ' . ($start + $exception->lineNumber - 1) . ': an unclosed string', $exception);
        }

        $values = [];
        $keyword = null;

        foreach ($tree->children as $child) {
            if ($child instanceof Value) {
                $keyword = $child->value;
                $values[$keyword] ??= '';
            } elseif ($child->name === 'string') {
                if ($keyword === null) {
                    throw PoException::invalid('line ' . $start . ': a string without a keyword');
                }

                $values[$keyword] .= PoString::unescape(self::text($child));
            }
        }

        if (!isset($values['msgid'])) {
            if ($values !== []) {
                throw PoException::invalid('line ' . $start . ': an entry without msgid');
            }

            return new Block($lines, null); // comments and obsolete entries only
        }

        $msgstr = [];

        foreach ($values as $name => $value) {
            if ($name === 'msgstr') {
                $msgstr[0] = $value;
            } elseif (preg_match('/^msgstr\\[(\\d+)\\]$/', $name, $match) === 1) {
                $msgstr[(int) $match[1]] = $value;
            } elseif (!in_array($name, ['msgctxt', 'msgid', 'msgid_plural'], true)) {
                throw PoException::invalid('line ' . $start . ': unknown keyword "' . $name . '"');
            }
        }

        if ($msgstr === []) {
            throw PoException::invalid('line ' . $start . ': an entry without msgstr');
        }

        ksort($msgstr);
        $comments = array_values(array_filter($lines, static fn (string $line): bool => str_starts_with($line, '#') && !str_starts_with($line, '#~')));
        $flags = [];

        foreach ($comments as $comment) {
            if (str_starts_with($comment, '#,')) {
                $flags = [...$flags, ...array_values(array_filter(array_map('trim', explode(',', substr($comment, 2))), static fn (string $flag): bool => $flag !== ''))];
            }
        }

        $head = [];

        foreach ($lines as $line) {
            if (str_starts_with($line, 'msgstr')) {
                break;
            }

            if (!str_starts_with($line, '#')) {
                $head[] = $line;
            }
        }

        return new Block($lines, new Entry(
            $values['msgctxt'] ?? null,
            $values['msgid'],
            $values['msgid_plural'] ?? null,
            $msgstr,
            $comments,
            $flags,
            $head,
        ));
    }
}
