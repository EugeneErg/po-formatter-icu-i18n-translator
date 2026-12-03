<?php

declare(strict_types=1);

namespace Tests;

use EugeneErg\PoFormatterIcuI18nTranslator\Exceptions\PoException;
use EugeneErg\PoFormatterIcuI18nTranslator\Gettext\PluralFormula;
use Gettext\Languages\Language;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function count;

/**
 * @internal
 */
final class PluralFormulaTest extends TestCase
{
    /**
     * Every formula gettext knows reads and stays within its forms.
     */
    #[Test]
    public function theFormulasOfAllLanguages(): void
    {
        $languages = Language::getAll();
        $this->assertGreaterThan(100, count($languages));

        foreach ($languages as $language) {
            $formula = new PluralFormula($language->formula);

            foreach ([0, 1, 2, 3, 5, 11, 12, 21, 22, 101, 111, 1_000_000] as $n) {
                $form = $formula($n);
                $this->assertTrue($form >= 0 && $form < count($language->categories), $language->id . ' ' . $language->formula . ' for ' . $n);
            }
        }
    }

    /**
     * @param list<int> $values for 0, 1, 2, 3, 5, 11, 21, 22, 25, 101, 111
     */
    #[Test]
    #[DataProvider('provideValuesCases')]
    public function values(string $expression, array $values): void
    {
        $this->assertSame($values, array_map(new PluralFormula($expression), [0, 1, 2, 3, 5, 11, 21, 22, 25, 101, 111]));
    }

    /**
     * @return iterable<string, array{string, list<int>}>
     */
    public static function provideValuesCases(): iterable
    {
        yield 'Russian, as files write it' => ['(n%10==1 && n%100!=11 ? 0 : n%10>=2 && n%10<=4 && (n%100<10 || n%100>=20) ? 1 : 2)', [2, 0, 1, 1, 2, 2, 0, 1, 2, 0, 2]];

        yield 'a boolean' => ['n != 1', [1, 0, 1, 1, 1, 1, 1, 1, 1, 1, 1]];

        yield 'not, and the truth of n' => ['!(n==1) && n ? 1 : 0', [0, 0, 1, 1, 1, 1, 1, 1, 1, 1, 1]];

        yield 'arithmetic, unary minus and integer division' => ['-1 + n * 2 / 4 - -1', [0, 0, 1, 1, 2, 5, 10, 11, 12, 50, 55]];

        yield 'a division by zero is 0' => ['n / 0 + n % 0', [0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0]];

        yield 'nested ternaries are right-associative' => ['n == 0 ? 0 : n == 1 ? 1 : 2', [0, 1, 2, 2, 2, 2, 2, 2, 2, 2, 2]];
    }

    #[Test]
    #[DataProvider('provideRefusedCases')]
    public function refused(string $expression, string $message): void
    {
        $this->expectException(PoException::class);
        $this->expectExceptionMessage($message);

        new PluralFormula($expression);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideRefusedCases(): iterable
    {
        $operand = 'expected "!", "-", n or a number or "("';

        yield 'a function' => ['exec("x")', 'Unexpected "e" at line 1, column 1, ' . $operand];

        yield 'a variable other than n' => ['m != 1', 'Unexpected "m" at line 1, column 1, ' . $operand];

        yield 'unbalanced' => ['(n != 1', 'Unexpected end of input at line 1, column 8, expected an operator, "?" or ")"'];

        yield 'a closing parenthesis' => ['n != 1)', 'Unexpected ")" at line 1, column 7, expected an operator, "?" or end of input'];

        yield 'a ternary without else' => ['n ? 1', 'Unexpected end of input at line 1, column 6, expected an operator, "?" or ":"'];

        yield 'two numbers' => ['n == 1 ? 0 : 1 2', 'Unexpected "2" at line 1, column 16'];

        yield 'nothing' => ['', 'Unexpected end of input at line 1, column 1, ' . $operand];

        yield 'an operator without an operand' => ['n ==', 'Unexpected end of input at line 1, column 5'];

        yield 'a group with two expressions' => ['(n 1)', 'Unexpected "1" at line 1, column 4, expected an operator, "?" or ")"'];

        yield 'an empty group' => ['()', 'Unexpected ")" at line 1, column 2'];

        yield 'a group after a value' => ['n (1)', 'Unexpected "(" at line 1, column 3'];

        yield 'parentheses too deep' => [str_repeat('(', 33) . 'n' . str_repeat(')', 33), 'parentheses nested deeper than 32'];
    }
}
