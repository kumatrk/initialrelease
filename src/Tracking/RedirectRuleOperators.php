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
     * Empty token values are skipped except for operators that intentionally
     * match "absent" params (not_equals / not_in_list).
     */
    public static function evaluateEmptyToken(string $operator): bool
    {
        return in_array($operator, ['not_equals', 'not_in_list'], true);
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
            case 'starts_with':
                return $ruleValue !== '' && strpos($tokenValue, $ruleValue) === 0;
            case 'ends_with':
                return $ruleValue !== '' && substr($tokenValue, -strlen($ruleValue)) === $ruleValue;
            case 'in_list':
                return in_array($tokenValue, self::parseList($ruleValue), true);
            case 'not_in_list':
                return !in_array($tokenValue, self::parseList($ruleValue), true);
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
