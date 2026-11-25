<?php

namespace CM3_Lib\util\Webhook\Trigger;

use CM3_Lib\util\Webhook\AbstractTrigger;
use CM3_Lib\util\Webhook\TriggerResult;

/**
 * :fireCondition trigger — conditionally skip/continue webhook delivery.
 *
 * Priority 20 — runs between idempotencyKey and basicAuth.
 *
 * Config shapes:
 *   Single-rule shorthand: {"Field": "badge.type", "Operator": "in", "Value": [12, 15]}
 *   Multi-rule group:      {"Match": "all"|"any", "Rules": [ ... ]}
 *   (Defaults Match to "all" when omitted.)
 *
 * When the condition evaluates to false, the trigger returns bypass: true
 * with a human-readable fireReason so the Compiler can stop further triggers.
 */
class FireCondition extends AbstractTrigger
{
    public static function getName(): string
    {
        return 'fireCondition';
    }

    public static function getPriority(): int
    {
        return 20;
    }

    /**
     * @param array  $config        Webhook config (contains triggerConfig key)
     * @param string $body          Current request body (JSON string)
     * @param array  $rawPayload    Original JSON-decoded notification payload
     * @param int    $instanceId    Webhook instance ID
     * @param string|null $logId    Log entry ID (null during simulation)
     * @param string|null $url      Target URL
     * @return TriggerResult        Modified config with optional bypass
     */
    public function apply(
        array $config,
        string $body,
        array $rawPayload,
        int $instanceId,
        ?string $logId,
        ?string $url
    ): TriggerResult {
        if (!array_key_exists('triggerConfig', $config)) {
            return new TriggerResult(headers: $config['headers'] ?? []);
        }

        $fcConfig = $config['triggerConfig'];

        // Skip when absent, false, null, "", or true-without-rules
        if ($fcConfig === false || $fcConfig === null || $fcConfig === '' || $fcConfig === true) {
            return new TriggerResult(headers: $config['headers'] ?? []);
        }

        // If config is a list, treat it as a single-rule group (implicit Match=all)
        if (is_array($fcConfig) && $this->isRuleList($fcConfig)) {
            $fcConfig = ['Rules' => $fcConfig];
        }

        if (!is_array($fcConfig)) {
            return $this->failClosed($config, 'Config is not an object or rule list.');
        }

        // Normalise: ensure we have a Rules array
        if (!array_key_exists('Rules', $fcConfig) || !is_array($fcConfig['Rules'])) {
            // Shorthand single rule — wrap it
            if (array_key_exists('Field', $fcConfig) && array_key_exists('Operator', $fcConfig)) {
                $fcConfig = ['Rules' => [$fcConfig]];
            } else {
                return $this->failClosed($config, 'Missing "Rules" array or shorthand fields (Field + Operator).');
            }
        }

        if ($fcConfig['Rules'] === []) {
            return new TriggerResult(headers: $config['headers'] ?? []);
        }

        $match = strtolower((string) ($fcConfig['Match'] ?? 'all'));
        $headers = $config['headers'] ?? [];

        foreach ($fcConfig['Rules'] as $idx => $rule) {
            if (!is_array($rule)) {
                return $this->failClosed($config, "Rule [$idx] is not an object.");
            }

            // Recurse into nested groups
            if (array_key_exists('Rules', $rule) || array_key_exists('Match', $rule)) {
                $result = $this->evaluateGroup($rule, $rawPayload, $body, "Rule [$idx]");
                if (!$result) {
                    return new TriggerResult(
                        headers: $headers,
                        bypass: true,
                        fireReason: "Nested group [$idx] did not match."
                    );
                }
                continue;
            }

            $field = $rule['Field'] ?? null;
            $op = $rule['Operator'] ?? null;
            $value = $rule['Value'] ?? null;

            if ($field === null || $field === '') {
                return $this->failClosed($config, "Rule [$idx] is missing \"Field\".");
            }

            if ($op === null || $op === '') {
                return $this->failClosed($config, "Rule [$idx] is missing \"Operator\".");
            }

            $opNorm = $this->normalizeOperator($op);
            if ($opNorm === null) {
                return $this->failClosed($config, "Rule [$idx] has unknown operator \"$op\".");
            }

            $actual = $this->resolveValue($rawPayload, $body, (string) $field);

            $pass = $this->evaluateOperator($opNorm, $actual, $value, $rule);

            if (!$pass) {
                $actualDisplay = $this->displayValue($actual);
                return new TriggerResult(
                    headers: $headers,
                    bypass: true,
                    fireReason: "Condition [$idx] failed: '$field' $op \"$actualDisplay\""
                );
            }
        }

        return new TriggerResult(headers: $headers);
    }

    /**
     * Check if an array is a plain list of rules (no "Match"/"Rules" keys at top level).
     *
     * @param array $arr
     * @return bool
     */
    private function isRuleList(array $arr): bool
    {
        // A rule list has numeric keys and at least one rule with Field/Operator
        if (array_is_list($arr)) {
            return $arr !== [];
        }
        return false;
    }

    /**
     * Evaluate a nested group (Match + Rules).
     *
     * @param array  $group
     * @param array  $rawPayload
     * @param string $pathPrefix  e.g. "Rule [0]"
     * @return bool
     */
    private function evaluateGroup(array $group, array $rawPayload, string $body, string $pathPrefix): bool
    {
        $match = strtolower((string) ($group['Match'] ?? 'all'));
        $rules = $group['Rules'] ?? [];

        if (!is_array($rules) || $rules === []) {
            return $match === 'all'; // empty rules with "all" passes
        }

        foreach ($rules as $idx => $rule) {
            if (!is_array($rule)) {
                continue;
            }

            // Recurse deeper
            if (array_key_exists('Rules', $rule) || array_key_exists('Match', $rule)) {
                $nestedPath = $pathPrefix . " [$idx]";
                if (!$this->evaluateGroup($rule, $rawPayload, $body, $nestedPath)) {
                    return $match === 'any';
                }
                continue;
            }

            $field = $rule['Field'] ?? null;
            $op = $rule['Operator'] ?? null;
            $value = $rule['Value'] ?? null;

            if ($field === null || $field === '') {
                return $match === 'any';
            }
            if ($op === null || $op === '') {
                return $match === 'any';
            }

            $opNorm = $this->normalizeOperator($op);
            if ($opNorm === null) {
                return $match === 'any';
            }

            $actual = $this->resolveValue($rawPayload, $body, (string) $field);
            $pass = $this->evaluateOperator($opNorm, $actual, $value, $rule);

            if (!$pass) {
                return $match === 'any';
            }
        }

        return true;
    }

    /**
     * Resolve a field value from rawPayload or body via dot-notation.
     *
     * @param array  $rawPayload
     * @param string $body
     * @param string $path
     * @return array|mixed|null
     */
    private function resolveValue(array $rawPayload, string $body, string $path): mixed
    {
        // Check for wildcard — if the path contains *, we need array traversal
        if (str_contains($path, '*')) {
            return $this->resolveWildcardPath($rawPayload, $path);
        }

        $segments = explode('.', $path);
        $current = $rawPayload;
        $fallbackDecoded = null;
        $fallbackUsed = false;

        foreach ($segments as $seg) {
            if (is_array($current) && array_key_exists($seg, $current)) {
                $current = $current[$seg];
            } elseif ($fallbackDecoded === null) {
                // Fallback to JSON-decoded body
                $fallbackDecoded = json_decode($body, true);
                $fallbackUsed = true;
                if (is_array($fallbackDecoded) && array_key_exists($seg, $fallbackDecoded)) {
                    $current = $fallbackDecoded[$seg];
                } else {
                    return null;
                }
            } else {
                return null;
            }
        }

        return $current;
    }

    /**
     * Resolve a path with wildcard segment(s).
     * Returns an array of all values matched by the wildcard path.
     *
     * @param array  $input
     * @param string $path  e.g. "items[*].name"
     * @return array
     */
    private function resolveWildcardPath(array $input, string $path): array
    {
        $segments = explode('.', $path);
        $results = [];
        $this->traverseWildcard($input, $segments, 0, $results);
        return $results;
    }

    /**
     * @param array  $current
     * @param string[] $segments
     * @param int    $index
     * @param array  &$results
     */
    private function traverseWildcard(array $current, array $segments, int $index, array &$results): void
    {
        if ($index >= count($segments)) {
            return;
        }

        $seg = $segments[$index];

        if ($seg === '*' && is_array($current)) {
            foreach ($current as $item) {
                if (is_array($item)) {
                    $this->traverseWildcard($item, $segments, $index + 1, $results);
                }
            }
        } elseif (is_array($current) && array_key_exists($seg, $current)) {
            if ($index === count($segments) - 1) {
                $results[] = $current[$seg];
            } else {
                if (is_array($current[$seg])) {
                    $this->traverseWildcard($current[$seg], $segments, $index + 1, $results);
                }
            }
        }
    }

    /**
     * Normalise an operator string (supports both names and symbolic forms).
     *
     * @param mixed $op
     * @return string|null  Normalised operator name or null if unknown
     */
    private function normalizeOperator(mixed $op): ?string
    {
        static $map = [
            // Named forms
            'equals' => 'equals',
            'equal' => 'equals',
            '==' => 'equals',
            '===' => 'equals',
            'not_equals' => 'not_equals',
            'not_equal' => 'not_equals',
            '!=' => 'not_equals',
            '<>' => 'not_equals',
            '!==' => 'not_equals',
            'in' => 'in',
            'not_in' => 'not_in',
            'notin' => 'not_in',
            'not in' => 'not_in',
            'contains' => 'contains',
            'not_contains' => 'not_contains',
            'notcontains' => 'not_contains',
            'not contains' => 'not_contains',
            'contains_ci' => 'contains_ci',
            'contains_case_insensitive' => 'contains_ci',
            'starts_with' => 'starts_with',
            'startswith' => 'starts_with',
            'starts' => 'starts_with',
            'ends_with' => 'ends_with',
            'endswith' => 'ends_with',
            'ends' => 'ends_with',
            'regex' => 'regex',
            'regexp' => 'regex',
            'gt' => 'gt',
            'greater' => 'gt',
            'greater_than' => 'gt',
            '>' => 'gt',
            '>=' => 'gte',
            'gte' => 'gte',
            'ge' => 'gte',
            'greater_or_equal' => 'gte',
            'greater_than_or_equal' => 'gte',
            'lt' => 'lt',
            'less' => 'lt',
            'less_than' => 'lt',
            '<' => 'lt',
            'lte' => 'lte',
            'le' => 'lte',
            'less_or_equal' => 'lte',
            'less_than_or_equal' => 'lte',
            '<=' => 'lte',
            'exists' => 'exists',
            'present' => 'exists',
            'not_exists' => 'not_exists',
            'notexists' => 'not_exists',
            'not exists' => 'not_exists',
            'absent' => 'not_exists',
        ];

        $key = strtolower(trim((string) $op));
        return $map[$key] ?? null;
    }

    /**
     * Evaluate a normalised operator against an actual value.
     *
     * @param string  $opNorm
     * @param mixed   $actual
     * @param mixed   $expected
     * @param array   $rule   Full rule for context (e.g. CaseSensitive)
     * @return bool
     */
    private function evaluateOperator(string $opNorm, mixed $actual, mixed $expected, array $rule): bool
    {
        // Special: exists / not_exists only check presence, not value
        if ($opNorm === 'exists') {
            return $actual !== null;
        }
        if ($opNorm === 'not_exists') {
            return $actual === null;
        }

        // For all other operators, if actual is null the condition fails
        if ($actual === null) {
            return false;
        }

        return match ($opNorm) {
            'equals' => $this->cmpEqual($actual, $expected),
            'not_equals' => !$this->cmpEqual($actual, $expected),
            'in' => in_array($expected, [$actual], strict: false) || in_array($actual, (array) $expected, strict: false),
            'not_in' => !in_array($expected, [$actual], strict: false) && !in_array($actual, (array) $expected, strict: false),
            'contains', 'contains_ci' => $this->opContains($actual, $expected, $opNorm === 'contains_ci'),
            'not_contains', 'not_contains_ci' => !$this->opContains($actual, $expected, $opNorm === 'not_contains_ci'),
            'starts_with' => $this->opStartsEnds($actual, $expected, false),
            'ends_with' => $this->opStartsEnds($actual, $expected, true),
            'regex' => $this->opRegex($actual, $expected),
            'gt', 'gte', 'lt', 'lte' => $this->opCompare($actual, $expected, $opNorm),
        };
    }

    /**
     * Case-insensitive string comparison with numeric fallback.
     */
    private function cmpEqual(mixed $a, mixed $b): bool
    {
        // When expected is an array, check if actual matches any element
        if (is_array($b)) {
            foreach ($b as $item) {
                if ($this->scalarCmp($a, $item)) {
                    return true;
                }
            }
            return false;
        }

        return $this->scalarCmp($a, $b);
    }

    /**
     * Compare two scalars: if both look numeric, compare numerically;
     * otherwise compare as strings.
     */
    private function scalarCmp(mixed $a, mixed $b): bool
    {
        if (is_numeric($a) && is_numeric($b)) {
            return (float) $a === (float) $b;
        }
        return (string) $a === (string) $b;
    }

    /**
     * Handle in / not_in — check if needle is in haystack (either direction).
     */
    private function opContains(mixed $actual, mixed $expected, bool $ci): bool
    {
        $actual = $this->toString($actual);
        $expected = $this->toString($expected);

        if ($ci) {
            $actual = mb_strtolower($actual);
            $expected = mb_strtolower($expected);
            return str_contains($actual, $expected);
        }

        return str_contains($actual, $expected);
    }

    /**
     * Handle starts_with / ends_with.
     */
    private function opStartsEnds(mixed $actual, mixed $expected, bool $atEnd): bool
    {
        $actual = $this->toString($actual);
        $expected = $this->toString($expected);

        if ($atEnd) {
            return str_ends_with($actual, $expected);
        }

        return str_starts_with($actual, $expected);
    }

    /**
     * Handle regex with safe @ prefix.
     */
    private function opRegex(mixed $actual, mixed $expected): bool
    {
        $actual = $this->toString($actual);
        $expected = $this->toString($expected);
        return @preg_match($expected, $actual) === 1;
    }

    /**
     * Handle gt / gte / lt / lte with numeric/lexical comparison.
     */
    private function opCompare(mixed $actual, mixed $expected, string $op): bool
    {
        $a = $this->toNumber($actual);
        $b = $this->toNumber($expected);

        return match ($op) {
            'gt' => $a > $b,
            'gte' => $a >= $b,
            'lt' => $a < $b,
            'lte' => $a <= $b,
        };
    }

    /**
     * Convert a value to string for string operations.
     *
     * @return string
     */
    private function toString(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_null($value)) {
            return '';
        }
        return (string) $value;
    }

    /**
     * Try to convert a value to a number.
     */
    private function toNumber(mixed $value): float
    {
        if (is_numeric($value)) {
            return (float) $value;
        }
        return (float) $this->toString($value);
    }

    /**
     * Display a value for error messages.
     */
    private function displayValue(mixed $value): string
    {
        if (is_null($value)) {
            return 'null';
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_array($value)) {
            return '[' . implode(', ', array_map($this->displayValue(...), $value)) . ']';
        }
        return (string) $value;
    }

    /**
     * Return a fail-closed result: bypass with a descriptive reason and a warning log.
     *
     * @param array  $config
     * @param string $reason
     * @return TriggerResult
     */
    private function failClosed(array $config, string $reason): TriggerResult
    {
        $headers = $config['headers'] ?? [];
        $fireReason = "fireCondition: $reason";

        // Log a warning so operators can diagnose malformed configs
        try {
            error_log("[Webhook][fireCondition] $fireReason");
        } catch (\Throwable) {
            // Best-effort — nothing to do if logging fails
        }

        return new TriggerResult(
            headers: $headers,
            bypass: true,
            fireReason: $fireReason
        );
    }
}
