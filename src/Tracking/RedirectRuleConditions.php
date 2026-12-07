<?php

declare(strict_types=1);

namespace SimpleKuma\Tracking;

/**
 * Normalize redirect-rule conditions for AND matching.
 *
 * Legacy rules store a single token_name/operator/value on the rule object.
 * New rules may also include conditions[] (1..N). Legacy fields remain the
 * first condition so older Edge Workers / readers keep working.
 */
final class RedirectRuleConditions
{
    /**
     * @param array<string, mixed> $rule
     * @return list<array{token_name: string, token_source: string, operator: string, value: string, case_sensitive: bool}>
     */
    public static function fromRule(array $rule): array
    {
        $out = [];
        $raw = $rule['conditions'] ?? null;
        if (is_array($raw) && $raw !== []) {
            foreach ($raw as $cond) {
                if (!is_array($cond)) {
                    continue;
                }
                $normalized = self::normalizeCondition($cond);
                if ($normalized !== null) {
                    $out[] = $normalized;
                }
            }
        }

        if ($out === []) {
            $legacy = self::normalizeCondition([
                'token_name' => $rule['token_name'] ?? '',
                'token_source' => $rule['token_source'] ?? '',
                'operator' => $rule['operator'] ?? '',
                'value' => $rule['value'] ?? '',
                'case_sensitive' => !empty($rule['case_sensitive']),
            ]);
            if ($legacy !== null) {
                $out[] = $legacy;
            }
        }

        return $out;
    }

    /**
     * Mirror first condition onto legacy top-level keys for older consumers.
     *
     * @param list<array{token_name: string, token_source: string, operator: string, value: string, case_sensitive: bool}> $conditions
     * @param array<string, mixed> $rule
     * @return array<string, mixed>
     */
    public static function withLegacyFields(array $rule, array $conditions): array
    {
        $first = $conditions[0] ?? null;
        if ($first === null) {
            return $rule;
        }
        $rule['conditions'] = array_values($conditions);
        $rule['token_name'] = $first['token_name'];
        $rule['token_source'] = $first['token_source'];
        $rule['operator'] = $first['operator'];
        $rule['value'] = $first['value'];
        $rule['case_sensitive'] = $first['case_sensitive'];

        return $rule;
    }

    /**
     * @param array<string, mixed> $cond
     * @return array{token_name: string, token_source: string, operator: string, value: string, case_sensitive: bool}|null
     */
    private static function normalizeCondition(array $cond): ?array
    {
        $tokenName = trim((string) ($cond['token_name'] ?? ''));
        $operator = trim((string) ($cond['operator'] ?? ''));
        if ($tokenName === '' || $operator === '') {
            return null;
        }

        return [
            'token_name' => $tokenName,
            'token_source' => trim((string) ($cond['token_source'] ?? '')),
            'operator' => $operator,
            'value' => trim((string) ($cond['value'] ?? '')),
            'case_sensitive' => !empty($cond['case_sensitive']),
        ];
    }
}
