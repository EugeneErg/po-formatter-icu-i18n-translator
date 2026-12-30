<?php

declare(strict_types=1);

namespace EugeneErg\PoFormatterIcuI18nTranslator\Exceptions;

use EugeneErg\IcuI18nTranslator\Exceptions\TranslatorExceptionInterface;
use RuntimeException;
use Throwable;

/**
 * Not a PO file this formatter can carry without changing what it says.
 */
final class PoException extends RuntimeException implements TranslatorExceptionInterface
{
    public static function invalid(string $why, Throwable|null $previous = null): self
    {
        return new self('Not a valid PO file: ' . $why . '.', 0, $previous);
    }

    public static function formula(string $formula, string $why, Throwable|null $previous = null): self
    {
        return new self('Not a gettext plural formula: "' . $formula . '": ' . $why . '.', 0, $previous);
    }

    public static function noPoForm(string $what, Throwable|null $previous = null): self
    {
        return new self('A PO file has no form for ' . $what . '.', 0, $previous);
    }

    public static function keyOfItsOwn(string $key): self
    {
        return new self('A PO file cannot be updated from messages with keys of their own, as "' . $key . '": its entries are known by their texts. Write a new one with getFile(), or keep the source in a PO file.');
    }

    public static function inEntry(string $msgid, self $exception): self
    {
        return new self('msgid "' . $msgid . '": ' . $exception->getMessage(), 0, $exception);
    }
}
