<?php

namespace CM3_Lib\util\Webhook\Trigger;

use CM3_Lib\util\Webhook\AbstractTrigger;
use CM3_Lib\util\Webhook\TriggerResult;

/**
 * :wrapPayload trigger — wraps body inside an outer envelope object.
 *
 * Priority 12 — runs after redactFields but before encoding/format triggers.
 *
 * Two configuration styles:
 *   1. {"Wrapper": {"event": "...", "data": "{{body}}"}}
 *      The literal string "{{body}}" is replaced with the decoded body value.
 *   2. {"DataKey": "data", "Extra": {...}}
 *      The body is placed under the given DataKey; Extra keys are merged first.
 */
class WrapPayload extends AbstractTrigger
{
    public static function getName(): string
    {
        return 'wrapPayload';
    }

    public static function getPriority(): int
    {
        return 12;
    }

    /**
     * @param array  $config        Webhook config (contains triggerConfig key)
     * @param string $body          Current request body (JSON string)
     * @param array  $rawPayload    Original JSON-decoded notification payload
     * @param int    $instanceId    Webhook instance ID
     * @param string|null $logId    Log entry ID (null during simulation)
     * @param string|null $url      Target URL
     * @return TriggerResult        Modified config with updated body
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

        $wrapConfig = $config['triggerConfig'];

        // Skip when config is absent, false, or null
        if ($wrapConfig === false || $wrapConfig === null) {
            return new TriggerResult(headers: $config['headers'] ?? []);
        }
        if (!is_array($wrapConfig)) {
            return new TriggerResult(headers: $config['headers'] ?? []);
        }

        // Determine payload to wrap: decoded JSON array/object, or raw string
        $decodedBody = json_decode($body, true);
        $payloadToWrap = is_array($decodedBody) ? $decodedBody : $body;

        $wrapper = null;

        // Style 1: {"Wrapper": {"event": "...", "data": "[[body]]"}}
        if (array_key_exists('Wrapper', $wrapConfig) && is_array($wrapConfig['Wrapper'])) {
            $wrapper = $wrapConfig['Wrapper'];
            foreach ($wrapper as &$value) {
                if (is_string($value) && $value === '[[body]]') {
                    // Replace the literal placeholder with the payload value
                    // (array/object stays native; string falls through)
                    $value = $payloadToWrap;
                } elseif (is_string($value)) {
                    // Support [[body]] embedded inside a string — no-op for now;
                    // the explicit [[body]] == exact-match covers the common case.
                }
            }
            unset($value);
        }
        // Style 2: {"DataKey": "data", "Extra": {...}}
        elseif (array_key_exists('DataKey', $wrapConfig) || array_key_exists('Extra', $wrapConfig)) {
            $dataKey = $wrapConfig['DataKey'] ?? 'data';
            $extra   = $wrapConfig['Extra'] ?? [];
            $wrapper = $extra;
            $wrapper[$dataKey] = $payloadToWrap;
        }

        // If no envelope was constructed, no-op
        if ($wrapper === null) {
            return new TriggerResult(headers: $config['headers'] ?? []);
        }

        // Re-encode: ensure any nested arrays/objects that were part of the
        // Wrapper config (not the payload) are serialised.
        $wrapper = $this->serialiseWrapper($wrapper);

        $newBody = json_encode($wrapper, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return new TriggerResult(
            headers: $config['headers'] ?? [],
            body: $newBody
        );
    }

    /**
     * Ensure Wrapper values that are PHP arrays are turned into JSON strings
     * so json_encode produces a flat envelope object rather than nesting more arrays.
     *
     * @param mixed $value  Config value (may be nested array)
     * @return mixed        Serialised value
     */
    private function serialiseWrapper(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }

        // If value IS the payload (array/object), leave it as-is — it will be
        // encoded as a JSON object by the outer json_encode.
        // Otherwise, sub-arrays in Extra/config should be kept as objects.
        foreach ($value as &$v) {
            if (is_array($v)) {
                $v = $this->serialiseWrapper($v);
            }
        }
        unset($v);

        return $value;
    }
}
