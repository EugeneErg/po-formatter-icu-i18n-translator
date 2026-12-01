<?php

declare(strict_types=1);

namespace EugeneErg\PoFormatterIcuI18nTranslator\Po;

use EugeneErg\ICUMessageFormatParser\DataTransferObjects\Contracts\ICUTypeInterface;
use EugeneErg\ICUMessageFormatParser\DataTransferObjects\Number;
use EugeneErg\ICUMessageFormatParser\DataTransferObjects\Pattern;
use EugeneErg\ICUMessageFormatParser\DataTransferObjects\Text;
use EugeneErg\ICUMessageFormatParser\DataTransferObjects\Types;
use EugeneErg\ICUMessageFormatParser\DataTransferObjects\Variable;
use EugeneErg\ICUMessageFormatParser\Parser;
use EugeneErg\PoFormatterIcuI18nTranslator\Exceptions\PoException;
use EugeneErg\PrintfFormatParser\Dialect;
use EugeneErg\PrintfFormatParser\Exceptions\PrintfExceptionInterface;
use EugeneErg\PrintfFormatParser\Icu\IcuConverter;
use EugeneErg\PrintfFormatParser\PrintfParser;
use EugeneErg\PrintfFormatParser\Specifier;

use function count;
use function in_array;

/**
 * How the text of an entry is written, by its flags: "c-format" and "php-format" are printf
 * (argument N is the ICU variable argN), no flag or "no-…-format" is plain text. Other formats
 * (python-format, javascript-format…) are refused.
 *
 * A specifier other than %d, %s and %f keeps its conversion in the variable name ({arg1_ld},
 * {arg2_u}), so it comes back as it was: an ICU number does not say "long" or "unsigned".
 */
final readonly class MessageSyntax
{
    private const NAME = '/\\Aarg([1-9]\\d*)(?:_([a-zA-Z]+))?\\z/';

    private PrintfParser $printf;

    private IcuConverter $converter;

    public function __construct(private Parser $icu = new Parser())
    {
        $this->printf = new PrintfParser(Dialect::C);
        $this->converter = new IcuConverter(Dialect::C, $icu);
    }

    /**
     * @param list<string> $flags
     */
    public static function isPrintf(array $flags): bool
    {
        foreach ($flags as $flag) {
            if (preg_match('/^(?!no-)([a-z0-9+-]+)-format$/', $flag, $match) === 1 && !in_array($match[1], ['c', 'php'], true)) {
                throw PoException::noPoForm('the flag "' . $flag . '": only c-format and php-format are supported');
            }
        }

        return in_array('c-format', $flags, true) || in_array('php-format', $flags, true);
    }

    /**
     * @param list<string> $flags
     */
    public function toIcu(string $text, array $flags): Types
    {
        if (!self::isPrintf($flags)) {
            return $this->icu->parse($this->icu->quote($text));
        }

        try {
            $parts = $this->printf->parse($text);
            $icu = $this->converter->toIcu($text);
        } catch (PrintfExceptionInterface $exception) {
            throw PoException::noPoForm('"' . $text . '" as a printf format: ' . $exception->getMessage(), $exception);
        }

        $names = [];
        $next = 1;

        foreach ($parts as $part) {
            if ($part instanceof Specifier && $part->takesArgument()) {
                $position = $part->index ?? $next;
                $next = $position + 1;
                $conversion = $part->length . $part->conversion;
                $names[] = 'arg' . $position . (in_array($conversion, ['d', 's', 'f'], true) ? '' : '_' . $conversion);
            }
        }

        return $this->icu->parse($icu)->map(static function (ICUTypeInterface $type) use (&$names): ICUTypeInterface {
            return match (true) {
                $type instanceof Variable => new Variable((string) array_shift($names)),
                $type instanceof Number => new Number((string) array_shift($names), $type->options, $type->fromExplicitSkeleton),
                default => $type,
            };
        });
    }

    /**
     * @param list<string> $flags
     */
    public function fromIcu(Types $message, array $flags): string
    {
        $printf = self::isPrintf($flags);
        $tokens = [];

        foreach ($message->types as $type) {
            $tokens[] = match (true) {
                $type instanceof Pattern, $type instanceof Text => ['text' => $type->value],
                $printf && ($type instanceof Variable || $type instanceof Number) => $this->specifier($type),
                default => throw PoException::noPoForm((string) new Types([$type]) . ($printf ? '' : ' in an entry without c-format')),
            };
        }

        $positions = array_column($tokens, 'argument');
        $natural = $positions === range(1, max(1, count($positions))) || $positions === [];
        $isFormat = $printf; // a c-format text goes through printf: "%" is "%%" even without arguments
        $text = '';

        foreach ($tokens as $token) {
            $text .= isset($token['text'])
                ? ($isFormat ? str_replace('%', '%%', $token['text']) : $token['text'])
                : ($natural ? (string) preg_replace('/\\A%\\d+\\$/', '%', $token['specifier']) : $token['specifier']);
        }

        return $text;
    }

    /**
     * @return array{specifier: string, argument: int}
     */
    private function specifier(Number|Variable $type): array
    {
        if (preg_match(self::NAME, $type->value, $match) !== 1) {
            throw PoException::noPoForm('the placeholder {' . $type->value . '}: printf arguments are named arg1, arg2…');
        }

        $position = max(1, (int) $match[1]);

        try {
            $parts = $this->printf->parse($this->converter->fromIcu(new Types([$type]), [$type->value => $position]));
        } catch (PrintfExceptionInterface $exception) {
            throw PoException::noPoForm((string) new Types([$type]), $exception);
        }

        $specifier = $parts[0] ?? null;

        if (!$specifier instanceof Specifier) {
            throw PoException::noPoForm((string) new Types([$type])); // @codeCoverageIgnore
        }

        $conversion = ($match[2] ?? '') === '' ? $specifier->length . $specifier->conversion : $match[2];

        return [
            'specifier' => (string) new Specifier(substr($conversion, -1), $position, $specifier->flags, $specifier->width, $specifier->precision, substr($conversion, 0, -1)),
            'argument' => $position,
        ];
    }
}
