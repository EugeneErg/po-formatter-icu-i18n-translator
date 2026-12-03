<?php

declare(strict_types=1);

namespace EugeneErg\PoFormatterIcuI18nTranslator\Po;

use EugeneErg\PegParser\Exceptions\ParseException;
use EugeneErg\PegParser\Grammar;
use EugeneErg\PegParser\Nodes\Token;
use EugeneErg\PegParser\Parser;
use EugeneErg\PegParser\Peg;
use EugeneErg\PoFormatterIcuI18nTranslator\Exceptions\PoException;

use function in_array;

/**
 * Reads a PO file into blocks: entries are separated by blank lines, as gettext writes them.
 * The keywords and quoted strings of an entry are read by a grammar of eugene-erg/peg-parser.
 */
final readonly class PoReader
{
    private Parser $parser;

    public function __construct()
    {
        $space = Peg::pattern('\\s*+');
        $this->parser = new Parser(new Grammar([
            'entry' => Peg::seq($space, Peg::many(Peg::choice(
                Peg::pattern('#[^\\n]*+'), // a comment: kept from the lines, not from here
                Peg::expected('a closed string', Peg::token('string', Peg::pattern('"(?<text>(?:[^"\\\\]++|\\\\.)*+)"', 's'))),
                Peg::token('keyword', Peg::pattern('[^\\s"#]++')),
            ), $space)),
        ], 'entry'));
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
            $tree = $this->parser->parse(implode("\n", $lines) . "\n");
        } catch (ParseException $exception) {
            // only a quote can stop the grammar: the string it opens is not closed
            throw PoException::invalid('line ' . ($start + $exception->lineNumber - 1) . ': an unclosed string', $exception);
        }

        $values = [];
        $keyword = null;

        // the grammar gives tokens only: keywords and strings
        foreach ($tree->children as $child) {
            if ($child->name === 'keyword') {
                $keyword = $child->text;
                $values[$keyword] ??= '';
            } elseif ($keyword === null) {
                throw PoException::invalid('line ' . $start . ': a string without a keyword');
            } else {
                $values[$keyword] .= PoString::unescape($child instanceof Token ? $child->groups['text'] ?? '' : '');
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
