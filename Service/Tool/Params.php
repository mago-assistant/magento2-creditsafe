<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Creditsafe\Service\Tool;

/**
 * Reading the model's arguments, which can arrive as any JSON type
 */
class Params
{
    /**
     * @param array<string, mixed> $params
     */
    public static function string(array $params, string $key): string
    {
        $value = $params[$key] ?? '';

        return is_scalar($value) ? trim((string)$value) : '';
    }

    /**
     * An ISO 3166 alpha-2 code, or '' when the value is not one
     *
     * @param array<string, mixed> $params
     */
    public static function country(array $params): string
    {
        $country = strtoupper(self::string($params, 'country'));

        return preg_match('/^[A-Z]{2}$/', $country) === 1 ? $country : '';
    }
}
