<?php

declare(strict_types=1);

namespace EugeneErg\PoFormatterIcuI18nTranslator\Po;

use function count;
use function in_array;

/**
 * One entry of a PO file, with the lines it was written in.
 */
final readonly class Entry
{
    /**
     * @param array<int, string> $msgstr the translation, or its plural forms by index
     * @param list<string> $comments comment lines as written ("#. …", "#: …", "#, …"), without the obsolete "#~"
     * @param list<string> $flags from "#," lines: fuzzy, c-format…
     * @param list<string> $head the lines of msgctxt, msgid and msgid_plural, as written
     */
    public function __construct(
        public string|null $msgctxt,
        public string $msgid,
        public string|null $msgidPlural,
        public array $msgstr,
        public array $comments,
        public array $flags,
        public array $head,
    ) {
    }

    public static function keyOf(string|null $msgctxt, string $msgid): string
    {
        return $msgctxt === null ? $msgid : $msgctxt . "\x04" . $msgid;
    }

    /**
     * @return array{string|null, string} the context and the text of a key
     */
    public static function split(string $key): array
    {
        $parts = explode("\x04", $key, 2);

        return count($parts) === 2 ? [$parts[0], $parts[1]] : [null, $key];
    }

    /**
     * The key gettext itself makes: the context and the text, joined by EOT.
     */
    public function key(): string
    {
        return self::keyOf($this->msgctxt, $this->msgid);
    }

    public function isHeader(): bool
    {
        return $this->msgctxt === null && $this->msgid === '';
    }

    public function isFuzzy(): bool
    {
        return in_array('fuzzy', $this->flags, true);
    }

    /**
     * A translation that is there: not fuzzy, no empty form.
     */
    public function isTranslated(): bool
    {
        return !$this->isFuzzy() && $this->hasText();
    }

    /**
     * A translation that waits for a person: fuzzy, with every form, and made for this msgid. A
     * fuzzy entry with a previous msgid ("#|") is msgmerge's guess from another text: no translation.
     */
    public function isMachine(): bool
    {
        if (!$this->isFuzzy() || !$this->hasText()) {
            return false;
        }

        foreach ($this->comments as $comment) {
            if (str_starts_with($comment, '#|')) {
                return false;
            }
        }

        return true;
    }

    private function hasText(): bool
    {
        return $this->msgstr !== [] && !in_array('', $this->msgstr, true);
    }
}
