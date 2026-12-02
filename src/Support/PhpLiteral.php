<?php

declare(strict_types=1);

namespace Grazulex\LaravelModelschema\Support;

use InvalidArgumentException;

/**
 * Helpers to embed schema values in generated PHP source code
 */
final class PhpLiteral
{
    /**
     * Pattern of a class name, optionally namespaced and/or fully qualified
     */
    private const CLASS_NAME_PATTERN = '/^\\\\?[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*(?:\\\\[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*)*$/';

    /**
     * Pattern of a PHP identifier (method, property or function name)
     */
    private const IDENTIFIER_PATTERN = '/^[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*$/';

    /**
     * Export a value as a PHP literal (strings are single-quoted and escaped)
     */
    public static function export(mixed $value): string
    {
        if ($value === null) {
            return 'null';
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_int($value) || is_float($value)) {
            return var_export($value, true);
        }

        if (is_array($value)) {
            $isList = array_is_list($value);
            $items = [];

            foreach ($value as $key => $item) {
                $items[] = $isList ? self::export($item) : self::export($key).' => '.self::export($item);
            }

            return '['.implode(', ', $items).']';
        }

        if (is_string($value)) {
            return var_export($value, true);
        }

        return var_export((string) json_encode($value), true);
    }

    /**
     * Check that a value can be used as a class name in generated code
     */
    public static function isClassName(string $value): bool
    {
        return preg_match(self::CLASS_NAME_PATTERN, $value) === 1;
    }

    /**
     * Check that a value can be used as a method, property or function name in generated code
     */
    public static function isIdentifier(string $value): bool
    {
        return preg_match(self::IDENTIFIER_PATTERN, $value) === 1;
    }

    /**
     * Return the class name or throw when it cannot be used in generated code
     *
     * @throws InvalidArgumentException
     */
    public static function className(string $value): string
    {
        if (! self::isClassName($value)) {
            throw new InvalidArgumentException("Invalid class name for code generation: '{$value}'");
        }

        return $value;
    }

    /**
     * Return the identifier or throw when it cannot be used in generated code
     *
     * @throws InvalidArgumentException
     */
    public static function identifier(string $value): string
    {
        if (! self::isIdentifier($value)) {
            throw new InvalidArgumentException("Invalid identifier for code generation: '{$value}'");
        }

        return $value;
    }
}
