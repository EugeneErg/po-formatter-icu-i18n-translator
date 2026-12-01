<?php

declare(strict_types=1);

namespace EugeneErg\PoFormatterIcuI18nTranslator\Gettext;

use Closure;
use EugeneErg\PoFormatterIcuI18nTranslator\Exceptions\PoException;
use EugeneErg\StringParser\DataTransferObjects\Item;
use EugeneErg\StringParser\DataTransferObjects\Result;
use EugeneErg\StringParser\DataTransferObjects\Root;
use EugeneErg\StringParser\DataTransferObjects\Value;
use EugeneErg\StringParser\Exceptions\ParseException;
use EugeneErg\StringParser\Parser;

use function count;
use function in_array;
use function is_array;
use function is_string;
use function strlen;

/**
 * The "plural=" expression of a Plural-Forms header, read and evaluated without executing anything.
 *
 * The grammar of gettext: the only variable is n, a non-negative integer; literals are
 * integers; operators are those of C — ?:, ||, &&, == !=, < > <= >=, + -, * / %, unary ! and -,
 * and parentheses. Integer division; a division by zero gives 0. Anything else is refused.
 */
final readonly class PluralFormula
{
    private const TOKEN = '/\\G\\s*(\\d+|n|==|!=|<=|>=|&&|\\|\\||[<>+\\-*\\/%!?:])\\s*/';

    private const DEPTH = 32;

    /**
     * @var Closure(int): int
     */
    private Closure $evaluate;

    public function __construct(public string $expression)
    {
        try {
            $tree = (new Parser())->parse(self::grammar(self::DEPTH), $expression);
        } catch (ParseException $exception) {
            throw PoException::formula($expression, 'unbalanced parentheses', $exception);
        }

        $tokens = $this->tokens($tree);
        $position = 0;
        $this->evaluate = $this->ternary($tokens, $position);

        if ($position !== count($tokens)) {
            throw PoException::formula($expression, 'unexpected ' . self::describe($tokens[$position] ?? null));
        }
    }

    public function __invoke(int $n): int
    {
        return ($this->evaluate)($n);
    }

    private static function grammar(int $depth): Root
    {
        $group = null;

        for ($level = 0; $level < $depth; ++$level) {
            $group = new Item('\\(', '\\)', exclude: null, children: $group === null ? [] : ['group' => $group]);
        }

        // whitespace is kept: "1 2" is two numbers, not 12
        return new Root('formula', exclude: null, children: $group === null ? [] : ['group' => $group]);
    }

    /**
     * @param Closure(int): int $left
     * @param Closure(int): int $right
     *
     * @return Closure(int): int
     */
    private static function operation(string $operator, Closure $left, Closure $right): Closure
    {
        return match ($operator) {
            '||' => static fn (int $n): int => $left($n) !== 0 || $right($n) !== 0 ? 1 : 0,
            '&&' => static fn (int $n): int => $left($n) !== 0 && $right($n) !== 0 ? 1 : 0,
            '==' => static fn (int $n): int => $left($n) === $right($n) ? 1 : 0,
            '!=' => static fn (int $n): int => $left($n) !== $right($n) ? 1 : 0,
            '<' => static fn (int $n): int => $left($n) < $right($n) ? 1 : 0,
            '>' => static fn (int $n): int => $left($n) > $right($n) ? 1 : 0,
            '<=' => static fn (int $n): int => $left($n) <= $right($n) ? 1 : 0,
            '>=' => static fn (int $n): int => $left($n) >= $right($n) ? 1 : 0,
            '+' => static fn (int $n): int => $left($n) + $right($n),
            '-' => static fn (int $n): int => $left($n) - $right($n),
            '*' => static fn (int $n): int => $left($n) * $right($n),
            '/' => static fn (int $n): int => ($divisor = $right($n)) === 0 ? 0 : intdiv($left($n), $divisor),
            default => static fn (int $n): int => ($divisor = $right($n)) === 0 ? 0 : $left($n) % $divisor,
        };
    }

    private static function describe(mixed $token): string
    {
        return match (true) {
            $token === null => 'end',
            is_array($token) => '"("',
            default => '"' . (is_string($token) ? $token : '') . '"',
        };
    }

    /**
     * The tokens of the expression; a parenthesized group is one token, a list of tokens.
     *
     * @return list<array<mixed>|string>
     */
    private function tokens(Result $node, bool $group = false): array
    {
        $children = $node->children;

        if ($group) {
            array_pop($children); // the closing ")"
        }

        $tokens = [];

        foreach ($children as $child) {
            if ($child instanceof Result) {
                $tokens[] = $this->tokens($child, true);

                continue;
            }

            $tokens = [...$tokens, ...$this->split($child)];
        }

        return $tokens;
    }

    /**
     * @return list<string>
     */
    private function split(Value $value): array
    {
        $text = $value->value;
        $tokens = [];
        $offset = 0;

        while (trim(substr($text, $offset)) !== '') {
            if (preg_match(self::TOKEN, $text, $match, 0, $offset) !== 1) {
                throw PoException::formula($this->expression, 'unknown "' . substr($text, $offset) . '"');
            }

            $tokens[] = $match[1];
            $offset += strlen($match[0]);
        }

        return $tokens;
    }

    /**
     * @param list<array<mixed>|string> $tokens
     *
     * @return Closure(int): int
     */
    private function ternary(array $tokens, int &$position): Closure
    {
        $condition = $this->binary($tokens, $position, 0);

        if (($tokens[$position] ?? null) !== '?') {
            return $condition;
        }

        ++$position;
        $then = $this->ternary($tokens, $position);

        if (($tokens[$position] ?? null) !== ':') {
            throw PoException::formula($this->expression, '"?" without ":"');
        }

        ++$position;
        $else = $this->ternary($tokens, $position);

        return static fn (int $n): int => $condition($n) !== 0 ? $then($n) : $else($n);
    }

    /**
     * Binary operators by precedence, lowest first.
     *
     * @param list<array<mixed>|string> $tokens
     *
     * @return Closure(int): int
     */
    private function binary(array $tokens, int &$position, int $level): Closure
    {
        $levels = [['||'], ['&&'], ['==', '!='], ['<', '>', '<=', '>='], ['+', '-'], ['*', '/', '%']];

        if (!isset($levels[$level])) {
            return $this->unary($tokens, $position);
        }

        $left = $this->binary($tokens, $position, $level + 1);

        while (is_string($operator = $tokens[$position] ?? null) && in_array($operator, $levels[$level], true)) {
            ++$position;
            $right = $this->binary($tokens, $position, $level + 1);
            $left = self::operation($operator, $left, $right);
        }

        return $left;
    }

    /**
     * @param list<array<mixed>|string> $tokens
     *
     * @return Closure(int): int
     */
    private function unary(array $tokens, int &$position): Closure
    {
        $token = $tokens[$position++] ?? null;

        return match (true) {
            $token === '!' => (function () use ($tokens, &$position): Closure {
                $operand = $this->unary($tokens, $position);

                return static fn (int $n): int => $operand($n) === 0 ? 1 : 0;
            })(),
            $token === '-' => (function () use ($tokens, &$position): Closure {
                $operand = $this->unary($tokens, $position);

                return static fn (int $n): int => -$operand($n);
            })(),
            $token === 'n' => static fn (int $n): int => $n,
            is_string($token) && ctype_digit($token) => static fn (int $n): int => (int) $token,
            is_array($token) => $this->group($token),
            default => throw PoException::formula($this->expression, 'unexpected ' . self::describe($token)),
        };
    }

    /**
     * @param array<mixed> $tokens
     *
     * @return Closure(int): int
     */
    private function group(array $tokens): Closure
    {
        /** @var list<array<mixed>|string> $tokens */
        $position = 0;
        $inner = $this->ternary($tokens, $position);

        if ($position !== count($tokens)) {
            throw PoException::formula($this->expression, 'unexpected ' . self::describe($tokens[$position] ?? null));
        }

        return $inner;
    }
}
