<?php

declare(strict_types=1);

namespace SimpleKuma\Tracking;

/**
 * Shared redirect-rule operator evaluation (Redirector + LPRotator).
 * Callers apply case-sensitivity normalization before calling match().
 */
final class RedirectRuleOperators
{
    /**
     * Operators that intentionally match absent / empty token values.
     * Also includes equals so "equals ''" means is-empty (fbclid missing).
     *
     * @return list<string>
     */
    public static function emptyTokenOperators(): array
    {
        return [
            'equals',
            'not_equals',
            'not_in_list',
            'not_contains',
            'is_empty',
            'is_not_empty',
        ];
    }

    /**
     * Empty actual token values are evaluated for these operators
     * (others short-circuit as non-match).
     */
    public static function evaluateEmptyToken(string $operator): bool
    {
        return in_array($operator, self::emptyTokenOperators(), true);
    }

    /**
     * Save-time: match value may be blank for these operators.
     *
     * @return list<string>
     */
    public static function valueOptionalOperators(): array
    {
        return [
            'equals',
            'not_equals',
            'not_in_list',
            'is_empty',
            'is_not_empty',
        ];
    }

    public static function valueOptional(string $operator): bool
    {
        return in_array($operator, self::valueOptionalOperators(), true);
    }

    /**
     * @param string $tokenValue Already case-normalized by caller when needed
     * @param string $ruleValue Already case-normalized by caller when needed
     */
    public static function matches(string $operator, string $tokenValue, string $ruleValue): bool
    {
        switch ($operator) {
            case 'equals':
                return $tokenValue === $ruleValue;
            case 'not_equals':
                return $tokenValue !== $ruleValue;
            case 'contains':
                return $ruleValue !== '' && strpos($tokenValue, $ruleValue) !== false;
            case 'not_contains':
                // Missing / empty token does not contain the needle.
                return $ruleValue === '' || strpos($tokenValue, $ruleValue) === false;
            case 'starts_with':
                return $ruleValue !== '' && strpos($tokenValue, $ruleValue) === 0;
            case 'ends_with':
                return $ruleValue !== '' && substr($tokenValue, -strlen($ruleValue)) === $ruleValue;
            case 'in_list':
                return in_array($tokenValue, self::parseList($ruleValue), true);
            case 'not_in_list':
                return !in_array($tokenValue, self::parseList($ruleValue), true);
            case 'is_empty':
                return $tokenValue === '';
            case 'is_not_empty':
                return $tokenValue !== '';
            default:
                return false;
        }
    }

    /**
     * Comma- and/or newline-separated values (trimmed; empty parts dropped).
     *
     * @return list<string>
     */
    public static function parseList(string $raw): array
    {
        $parts = preg_split('/[\r\n,]+/', $raw) ?: [];
        $out = [];
        foreach ($parts as $part) {
            $part = trim((string) $part);
            if ($part !== '') {
                $out[] = $part;
            }
        }

        return $out;
    }
}
