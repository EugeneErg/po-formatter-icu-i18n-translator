<?php

declare(strict_types=1);

namespace EugeneErg\PoFormatterIcuI18nTranslator\Gettext;

use Closure;
use EugeneErg\PegParser\Exceptions\ParseException;
use EugeneErg\PegParser\Grammar;
use EugeneErg\PegParser\Nodes\Node;
use EugeneErg\PegParser\Nodes\Token;
use EugeneErg\PegParser\Parser;
use EugeneErg\PegParser\Peg;
use EugeneErg\PoFormatterIcuI18nTranslator\Exceptions\PoException;

use function count;
use function intdiv;
use function max;
use function str_split;

/**
 * The "plural=" expression of a Plural-Forms header, read and evaluated without executing anything.
 *
 * The grammar of gettext: the only variable is n, a non-negative integer; literals are
 * integers; operators are those of C — ?:, ||, &&, == !=, < > <= >=, + -, * / %, unary ! and -,
 * and parentheses. Integer division; a division by zero gives 0. Anything else is refused.
 */
final readonly class PluralFormula
{
    /**
     * Parentheses nested deeper are refused: no formula of gettext needs more, and each level is a call.
     */
    private const DEPTH = 32;

    /**
     * Binary operators by precedence, lowest first: the rule of each level and the pattern of its operators.
     */
    private const LEVELS = ['or' => '\\|\\|', 'and' => '&&', 'equality' => '[=!]=', 'relation' => '[<>]=?', 'sum' => '[+\\-]', 'product' => '[*\\/%]'];

    /**
     * @var Closure(int): int
     */
    private Closure $evaluate;

    /**
     * @throws PoException
     */
    public function __construct(public string $expression)
    {
        if (self::depth($expression) > self::DEPTH) {
            throw PoException::formula($expression, 'parentheses nested deeper than ' . self::DEPTH);
        }

        try {
            $tree = (new Parser(self::grammar()))->parse($expression);
        } catch (ParseException $exception) {
            throw PoException::formula($expression, rtrim($exception->getMessage(), '.'), $exception);
        }

        $this->evaluate = self::compile($tree);
    }

    public function __invoke(int $n): int
    {
        return ($this->evaluate)($n);
    }

    private static function grammar(): Grammar
    {
        $space = Peg::pattern('\\s*+');
        $rules = [
            'formula' => Peg::seq($space, Peg::ref('ternary'), $space),
            // right-associative: "a ? b : c ? d : e" is "a ? b : (c ? d : e)"
            'ternary' => Peg::node('ternary', Peg::ref('or'), Peg::optional($space, '?', $space, Peg::ref('ternary'), $space, ':', $space, Peg::ref('ternary'))),
        ];
        $names = [...array_keys(self::LEVELS), 'unary'];

        foreach (array_keys(self::LEVELS) as $index => $level) {
            $operand = Peg::ref($names[$index + 1]);
            $rules[$level] = Peg::node('binary', $operand, Peg::many($space, Peg::token('operator', Peg::expected('an operator', Peg::pattern(self::LEVELS[$level]))), $space, $operand));
        }

        $rules['unary'] = Peg::choice(
            Peg::node('not', '!', $space, Peg::ref('unary')),
            Peg::node('negative', '-', $space, Peg::ref('unary')),
            Peg::ref('primary'),
        );
        $rules['primary'] = Peg::choice(
            Peg::expected('n or a number', Peg::choice(Peg::token('n', 'n'), Peg::token('number', Peg::pattern('\\d++')))),
            Peg::seq('(', $space, Peg::ref('ternary'), $space, ')'),
        );

        return new Grammar($rules, 'formula');
    }

    /**
     * @return Closure(int): int
     */
    private static function compile(Node|Token $node): Closure
    {
        if ($node instanceof Token) {
            $value = (int) $node->value;

            return $node->name === 'n' ? static fn (int $n): int => $n : static fn (int $n): int => $value;
        }

        $children = $node->children;

        return match ($node->name) {
            'formula' => self::compile($children[0]),
            'ternary' => count($children) === 1 ? self::compile($children[0]) : self::ternary(...array_map(self::compile(...), $children)),
            'not' => self::not(self::compile($children[0])),
            'negative' => self::negative(self::compile($children[0])),
            default => self::binary($children),
        };
    }

    /**
     * @param Closure(int): int $condition
     * @param Closure(int): int $then
     * @param Closure(int): int $else
     *
     * @return Closure(int): int
     */
    private static function ternary(Closure $condition, Closure $then, Closure $else): Closure
    {
        return static fn (int $n): int => $condition($n) !== 0 ? $then($n) : $else($n);
    }

    /**
     * @param Closure(int): int $operand
     *
     * @return Closure(int): int
     */
    private static function not(Closure $operand): Closure
    {
        return static fn (int $n): int => $operand($n) === 0 ? 1 : 0;
    }

    /**
     * @param Closure(int): int $operand
     *
     * @return Closure(int): int
     */
    private static function negative(Closure $operand): Closure
    {
        return static fn (int $n): int => -$operand($n);
    }

    /**
     * Operands and operators of one level, left to right: "a - b - c" is "(a - b) - c".
     *
     * @param list<Node|Token> $children
     *
     * @return Closure(int): int
     */
    private static function binary(array $children): Closure
    {
        $left = self::compile($children[0]);

        for ($index = 1; $index + 1 < count($children); $index += 2) {
            $operator = $children[$index];
            $left = self::operation($operator instanceof Token ? $operator->value : $operator->text, $left, self::compile($children[$index + 1]));
        }

        return $left;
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

    /**
     * How deep the parentheses nest.
     */
    private static function depth(string $expression): int
    {
        $depth = 0;
        $deepest = 0;

        foreach (str_split($expression) as $character) {
            $depth += match ($character) {
                '(' => 1,
                ')' => -1,
                default => 0,
            };
            $deepest = max($deepest, $depth);
        }

        return $deepest;
    }
}
