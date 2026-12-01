<?php

declare(strict_types=1);

namespace EugeneErg\PoFormatterIcuI18nTranslator\Gettext;

use EugeneErg\ICUMessageFormatParser\DataTransferObjects\Plural;
use EugeneErg\ICUMessageFormatParser\DataTransferObjects\Types;
use EugeneErg\PoFormatterIcuI18nTranslator\Exceptions\PoException;
use Gettext\Languages\Language;
use MessageFormatter;

use function count;
use function is_string;

/**
 * The plural forms of a language as gettext numbers them, and their ICU plural.
 *
 * The formula is asked, not imitated: for every whole number it says which msgstr[i] shows,
 * php-intl says its CLDR category. On import a form becomes the category most of its numbers
 * fall into, the numbers where gettext and CLDR differ become "=N". On export each form gets
 * the text the ICU message shows for its numbers, which must all agree.
 *
 * Numbers 0…1099 are compared (formulas repeat every 10 or 100) and a few large ones, so a
 * rule on millions (French "many") is seen too.
 */
final class PluralForms
{
    public const VARIABLE = 'n';

    private const MAX_NUMBERS = 1_000;

    private const CATEGORIES = '{n, plural, zero{zero} one{one} two{two} few{few} many{many} other{other}}';

    /**
     * @var array<string, array<int, string>>
     */
    private static array $categories = [];

    /**
     * @var array<int, int>
     */
    private array $forms = [];

    public function __construct(public readonly int $count, public readonly PluralFormula $formula, public readonly string $locale)
    {
        if ($count < 1) {
            throw PoException::formula($formula->expression, 'nplurals must be at least 1');
        }

        foreach (self::samples() as $number) {
            $form = $formula($number);

            if ($form < 0 || $form >= $count) {
                throw PoException::formula($formula->expression, 'it gives ' . $form . ' for ' . $number . ', nplurals is ' . $count);
            }

            $this->forms[$number] = $form;
        }
    }

    /**
     * From a Plural-Forms header value: "nplurals=3; plural=(n%10==1 ? 0 : …);".
     */
    public static function fromHeader(string $header, string $locale): self
    {
        if (preg_match('/^\\s*nplurals\\s*=\\s*(\\d+)\\s*;\\s*plural\\s*=\\s*(.+?)\\s*;?\\s*$/s', $header, $match) !== 1) {
            throw PoException::invalid('"Plural-Forms: ' . $header . '" is not "nplurals=N; plural=…;"');
        }

        return new self((int) $match[1], new PluralFormula($match[2]), $locale);
    }

    /**
     * The formula gettext uses for the language (CLDR data of gettext/languages), null if unknown.
     */
    public static function forLanguage(string $locale): self|null
    {
        $language = Language::getById(str_replace('-', '_', $locale));

        return $language === null ? null : new self(count($language->categories), new PluralFormula($language->formula), $locale);
    }

    /**
     * @return list<int>
     */
    private static function samples(): array
    {
        return [...range(0, 1_099), 10_000, 100_000, 1_000_000, 2_000_000, 10_000_000];
    }

    /**
     * @param non-empty-list<int> $values
     */
    private static function mostCommon(array $values): int
    {
        $counts = array_count_values($values);
        $best = $values[0];

        foreach ($values as $value) {
            if ($counts[$value] > $counts[$best]) {
                $best = $value;
            }
        }

        return $best;
    }

    public function header(): string
    {
        return 'nplurals=' . $this->count . '; plural=' . $this->formula->expression . ';';
    }

    /**
     * The ICU plural of the forms, as the formula picks them.
     *
     * @param list<Types> $forms msgstr[0], msgstr[1]…
     */
    public function toIcu(array $forms): Plural
    {
        if (count($forms) !== $this->count) {
            throw PoException::invalid(count($forms) . ' plural forms where Plural-Forms says ' . $this->count);
        }

        $byCategory = [];

        foreach ($this->forms as $number => $form) {
            $byCategory[$this->category($number)][] = $form;
        }

        $options = [];

        foreach ($byCategory as $category => $indexes) {
            $options[$category] = self::mostCommon($indexes);
        }

        // no whole number is "other" (ru, pl): fractions get the form of large numbers
        $options['other'] ??= $this->forms[10_000_000];
        $numbers = [];

        foreach ($this->forms as $number => $form) {
            if ($form !== $options[$this->category($number)]) {
                $numbers[$number] = $forms[$form];
            }
        }

        if (count($numbers) > self::MAX_NUMBERS) {
            throw PoException::noPoForm('a formula that differs from CLDR on more than ' . self::MAX_NUMBERS . ' numbers');
        }

        return new Plural(
            self::VARIABLE,
            other: $forms[$options['other']],
            zero: isset($options['zero']) ? $forms[$options['zero']] : null,
            one: isset($options['one']) ? $forms[$options['one']] : null,
            two: isset($options['two']) ? $forms[$options['two']] : null,
            few: isset($options['few']) ? $forms[$options['few']] : null,
            many: isset($options['many']) ? $forms[$options['many']] : null,
            numbers: $numbers,
        );
    }

    /**
     * The forms of an ICU plural: each one the text the message shows for its numbers.
     *
     * @return list<Types> msgstr[0], msgstr[1]…
     */
    public function fromIcu(Plural $plural): array
    {
        if ($plural->offset !== 0) {
            throw PoException::noPoForm('a plural offset');
        }

        $texts = [];

        foreach ($this->forms as $number => $form) {
            $text = $plural->numbers[$number] ?? $plural->getOptions()[$this->category($number)] ?? $plural->other;

            if (isset($texts[$form]) && (string) $texts[$form] !== (string) $text) {
                throw PoException::noPoForm('a plural whose text for ' . $number . ' differs from the other numbers of msgstr[' . $form . ']: ' . $plural);
            }

            $texts[$form] = $text;
        }

        $forms = [];

        for ($form = 0; $form < $this->count; ++$form) {
            $forms[] = $texts[$form] ?? $plural->other; // a form no whole number reaches
        }

        return $forms;
    }

    private function category(int $number): string
    {
        if (!isset(self::$categories[$this->locale][$number])) {
            $formatter = MessageFormatter::create(str_replace('-', '_', $this->locale), self::CATEGORIES);
            $category = $formatter->format(['n' => $number]);
            self::$categories[$this->locale][$number] = is_string($category) ? $category : 'other';
        }

        return self::$categories[$this->locale][$number];
    }
}
