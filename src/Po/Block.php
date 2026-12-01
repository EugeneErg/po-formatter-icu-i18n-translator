<?php

declare(strict_types=1);

namespace EugeneErg\PoFormatterIcuI18nTranslator\Po;

/**
 * Lines of a PO file between blank lines: an entry, or only comments and obsolete "#~" lines.
 */
final readonly class Block
{
    /**
     * @param list<string> $lines as written
     */
    public function __construct(public array $lines, public Entry|null $entry)
    {
    }

    public function text(): string
    {
        return implode("\n", $this->lines);
    }
}
