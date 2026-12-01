<?php

/**
 * Menu Manager – rename, hide, move and add entries of the GLPI main menu.
 *
 * @link      https://developer-labs.com/en/glpi-development/
 * @copyright Developer Labs LLC
 * @license   GPL-3.0-or-later – see LICENSE
 * @version   0.9.0
 * @created   2026-10-23
 */

namespace GlpiPlugin\Menumanager;

/**
 * Type-safe conversion of untyped values (database rows, session values, GLPI's menu array).
 */
final class Cast
{
    /**
     * Integer value of a number or numeric string; anything else gives $default.
     */
    public static function int(mixed $value, int $default = 0): int
    {
        return is_numeric($value) ? (int) $value : $default;
    }

    /**
     * String value of a scalar (string, number, bool); anything else gives $default.
     */
    public static function string(mixed $value, string $default = ''): string
    {
        return is_scalar($value) ? (string) $value : $default;
    }

    /**
     * Boolean value of a scalar (database flags 0/1 or "0"/"1"); anything else gives false.
     */
    public static function bool(mixed $value): bool
    {
        return is_scalar($value) && (bool) $value;
    }

    /**
     * The value if it is an array, else an empty array.
     *
     * @return array<mixed>
     */
    public static function array(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }
}
