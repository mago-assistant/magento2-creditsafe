<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Creditsafe\Service\Tool;

/**
 * Reading values out of Creditsafe's responses, whose types differ per country
 */
class Values
{
    public static function text(mixed $value): string
    {
        return is_scalar($value) ? trim((string)preg_replace('/\s+/', ' ', (string)$value)) : '';
    }

    /**
     * The date part of an ISO date-time, e.g. "2025-12-31T00:00:00Z" becomes "2025-12-31"
     */
    public static function date(mixed $value): string
    {
        $text = self::text($value);

        return preg_match('/^\d{4}-\d{2}-\d{2}/', $text, $match) === 1 ? $match[0] : $text;
    }

    /**
     * Amounts arrive as numbers or as numeric strings ("credit limit" is a string in the spec)
     */
    public static function number(mixed $value): int|float|null
    {
        if (is_int($value) || is_float($value)) {
            return $value;
        }

        if (is_string($value) && is_numeric(trim($value))) {
            return trim($value) + 0;
        }

        return null;
    }
}
