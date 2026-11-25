<?php

namespace CM3_Lib\util\Webhook\Trigger;

use CM3_Lib\util\Webhook\AbstractTrigger;
use CM3_Lib\util\Webhook\TriggerResult;

/**
 * :payloadAsQuery trigger — moves payload properties to query string.
 *
 * Priority 10 — runs first so later triggers see the resulting body.
 *
 * If IncludeProperties is specified, only those properties are moved to query.
 * Otherwise, all properties go to query and the body becomes empty.
 */
class PayloadAsQuery extends AbstractTrigger
{
    public static function getName(): string
    {
        return 'payloadAsQuery';
    }

    public static function getPriority(): int
    {
        return 10;
    }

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

        $pq = $config['triggerConfig'];

        // false / null → skip the trigger.  true → move everything (empty
        // config, same as no IncludeProperties).  Any other non-array value
        // is also ignored.
        if ($pq === false || $pq === null) {
            return new TriggerResult(headers: $config['headers'] ?? []);
        }
        if ($pq === true) {
            $pq = [];
        }
        if (!is_array($pq)) {
            return new TriggerResult(headers: $config['headers'] ?? []);
        }

        $includeProps = $pq['IncludeProperties'] ?? null;
        $repeatArrayKeys = $pq['RepeatArrayKeys'] ?? false;

        // Prefer compiled JSON $body over raw payload when available so
        // payload_template transformations are respected.
        $sourceData = $rawPayload;
        if ($body !== '') {
            $decodedBody = json_decode($body, true);
            if (is_array($decodedBody)) {
                $sourceData = $decodedBody;
            }
        }

        $queryParams = [];
        $remainingPayload = $sourceData;

        // Collect which property keys to process.
        $propKeys = ($includeProps !== null && is_array($includeProps))
            ? $includeProps
            : array_keys($sourceData);

        foreach ($propKeys as $prop) {
            if (!array_key_exists($prop, $sourceData)) {
                continue;
            }

            $value = $sourceData[$prop];

            // Exclude moved properties from the remaining body.
            unset($remainingPayload[$prop]);

            if (!is_array($value)) {
                // Scalar — simple key=value.
                $queryParams[] = urlencode($prop) . '=' . urlencode(self::toUrlValue($value));
            } elseif (array_is_list($value)) {
                // List array — bracket notation by default so receivers
                // don't overwrite earlier items.  RepeatArrayKeys keeps
                // the old duplicate-key behaviour for backward compat.
                if ($repeatArrayKeys) {
                    foreach ($value as $item) {
                        $queryParams[] = urlencode($prop) . '=' . urlencode(self::toUrlValue($item));
                    }
                } else {
                    foreach ($value as $item) {
                        $queryParams[] = urlencode($prop) . '[]=' . urlencode(self::toUrlValue($item));
                    }
                }
            } else {
                // Associative array — encode sub-keys (prop[subkey]=val).
                foreach ($value as $subKey => $subValue) {
                    $queryParams[] = urlencode($prop) . '[' . urlencode($subKey) . ']=' . urlencode(self::toUrlValue($subValue));
                }
            }
        }

        // Build remaining body.
        if (!empty($remainingPayload)) {
            $requestBody = json_encode($remainingPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } else {
            $requestBody = '';
        }

        return new TriggerResult(
            headers: $config['headers'] ?? [],
            body: $requestBody,
            queryParams: $queryParams
        );
    }

    /**
     * Convert a value to a URL-safe string for query parameters.
     */
    private static function toUrlValue($value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_scalar($value)) {
            return (string) $value;
        }
        if (is_array($value)) {
            return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';
        }
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';
    }
}
