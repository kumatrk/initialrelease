<?php

declare(strict_types=1);

namespace SimpleKuma\Tracking;

/**
 * Shared AND evaluation of redirect-rule conditions (Redirector + LPRotator).
 */
final class RedirectRuleEvaluator
{
    /**
     * @param array<string, mixed> $rule
     * @param array<string, array<string, mixed>> $tokenMap display name => type info
     * @param array<string, string> $builtInValues
     * @param array<string, mixed> $params inbound query params
     */
    public static function ruleMatches(
        array $rule,
        array $tokenMap,
        array $builtInValues,
        array $params
    ): bool {
        $conditions = RedirectRuleConditions::fromRule($rule);
        if ($conditions === []) {
            return false;
        }

        foreach ($conditions as $cond) {
            if (!self::conditionMatches($cond, $tokenMap, $builtInValues, $params)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array{token_name: string, token_source: string, operator: string, value: string, case_sensitive: bool} $cond
     * @param array<string, array<string, mixed>> $tokenMap
     * @param array<string, string> $builtInValues
     * @param array<string, mixed> $params
     */
    public static function conditionMatches(
        array $cond,
        array $tokenMap,
        array $builtInValues,
        array $params
    ): bool {
        $tokenDisplayName = $cond['token_name'];
        if ($tokenDisplayName === '' || !isset($tokenMap[$tokenDisplayName])) {
            return false;
        }

        $tokenInfo = $tokenMap[$tokenDisplayName];
        $tokenValue = self::resolveTokenValue($tokenInfo, $builtInValues, $params);
        $tokenValue = trim((string) $tokenValue);
        $operator = (string) ($cond['operator'] ?? '');

        if ($tokenValue === '' && !RedirectRuleOperators::evaluateEmptyToken($operator)) {
            return false;
        }

        $ruleValue = (string) ($cond['value'] ?? '');
        if (empty($cond['case_sensitive'])) {
            $tokenValue = mb_strtolower($tokenValue);
            $ruleValue = mb_strtolower($ruleValue);
        }

        return RedirectRuleOperators::matches($operator, $tokenValue, $ruleValue);
    }

    /**
     * @param array<string, mixed> $tokenInfo
     * @param array<string, string> $builtInValues
     * @param array<string, mixed> $params
     */
    private static function resolveTokenValue(array $tokenInfo, array $builtInValues, array $params): string
    {
        $type = (string) ($tokenInfo['type'] ?? '');
        if ($type === 'builtin') {
            $column = (string) ($tokenInfo['column'] ?? '');

            return (string) ($builtInValues[$column] ?? '');
        }

        if ($type !== 'custom' && $type !== 'traffic_source') {
            return '';
        }

        $paramName = (string) ($tokenInfo['param'] ?? '');
        if ($paramName === '') {
            return '';
        }

        if (isset($params[$paramName]) && $params[$paramName] !== '') {
            return (string) $params[$paramName];
        }

        $paramNameWithId = $paramName . '_id';
        if (isset($params[$paramNameWithId])) {
            return (string) $params[$paramNameWithId];
        }

        $commonMappings = [
            'campid' => ['campaign_id', 'campaign'],
            'adgroup' => ['adset_id', 'adset', 'ad_group_id'],
            'bann' => ['ad_id', 'ad', 'banner_id'],
            'subid' => ['sub_id', 'sub'],
            'zoneid' => ['zone_id', 'zone'],
            'itemid' => ['item_id', 'item'],
            'prodid' => ['product_id', 'product'],
            'targetid' => ['target_id', 'target'],
            'dev' => ['device', 'device_id'],
            'brw' => ['browser', 'browser_id'],
            'os' => ['os', 'os_id'],
            'ctry' => ['country', 'country_id'],
            'regi' => ['region', 'region_id'],
            'conn' => ['connection', 'connection_id'],
            'acti' => ['activity', 'activity_id'],
            'ztp' => ['zone_type', 'zone_type_id'],
        ];
        if (isset($commonMappings[$paramName])) {
            foreach ($commonMappings[$paramName] as $mappedParam) {
                if (isset($params[$mappedParam])) {
                    return (string) $params[$mappedParam];
                }
            }
        }

        // Present but empty string still counts as resolved empty
        if (array_key_exists($paramName, $params)) {
            return (string) $params[$paramName];
        }

        return '';
    }
}
