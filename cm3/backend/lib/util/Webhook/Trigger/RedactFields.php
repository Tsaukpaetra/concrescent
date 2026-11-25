<?php

namespace CM3_Lib\util\Webhook\Trigger;

use CM3_Lib\util\Webhook\AbstractTrigger;
use CM3_Lib\util\Webhook\TriggerResult;

/**
 * :redactFields trigger — removes specified fields from JSON body.
 *
 * Priority 5 — runs first so masked fields never reach the signature.
 *
 * Config: {"Fields": ["password", "user.ssn", "items[*].secret", ...]}
 * Supports dot-notation paths and wildcard `*` for array segments.
 */
class RedactFields extends AbstractTrigger
{
    public static function getName(): string
    {
        return 'redactFields';
    }

    public static function getPriority(): int
    {
        return 5;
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

        $redactConfig = $config['triggerConfig'];

        // Skip when config is absent, false, or null
        if ($redactConfig === false || $redactConfig === null) {
            return new TriggerResult(headers: $config['headers'] ?? []);
        }
        // true with no Fields means no-op
        if ($redactConfig === true) {
            return new TriggerResult(headers: $config['headers'] ?? []);
        }
        if (!is_array($redactConfig)) {
            return new TriggerResult(headers: $config['headers'] ?? []);
        }

        $fields = $redactConfig['Fields'] ?? [];
        if (!is_array($fields) || $fields === []) {
            return new TriggerResult(headers: $config['headers'] ?? []);
        }

        // Decode body; if not a JSON object/array, no-op
        $data = json_decode($body, true);
        if (!is_array($data)) {
            return new TriggerResult(headers: $config['headers'] ?? []);
        }

        foreach ($fields as $fieldPath) {
            if (!is_string($fieldPath) || $fieldPath === '') {
                continue;
            }
            $this->redactPath($data, $fieldPath);
        }

        $newBody = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return new TriggerResult(
            headers: $config['headers'] ?? [],
            body: $newBody
        );
    }

    /**
     * Recursively walk $data following dot-separated path segments,
     * deleting the leaf key. Supports `*` as a wildcard matching all
     * items in an array.
     *
     * @param array $data   Reference to current level
     * @param int   $path  Current segment index
     */
    private function redactPath(array &$data, string $path): void
    {
        $segments = explode('.', $path);
        $this->redactSegments($data, $segments, 0);
    }

    /**
     * @param array  $data    Reference to current nesting level
     * @param string[] $segments  Dot-path segments remaining
     * @param int    $index   Current segment index
     */
    private function redactSegments(array &$data, array $segments, int $index): void
    {
        if ($index >= count($segments)) {
            return;
        }

        $seg = $segments[$index];

        if ($seg === '*') {
            // Wildcard: recurse into every element of a list
            if (array_is_list($data)) {
                foreach ($data as &$item) {
                    if (is_array($item)) {
                        $this->redactSegments($item, $segments, $index + 1);
                    }
                }
            } elseif (is_array($data)) {
                // Also treat sparse arrays / list-like structures
                foreach ($data as &$item) {
                    if (is_array($item)) {
                        $this->redactSegments($item, $segments, $index + 1);
                    }
                }
            }
        } elseif (is_array($data) && array_key_exists($seg, $data)) {
            if ($index === count($segments) - 1) {
                // Last segment — delete the key
                unset($data[$seg]);
            } else {
                $this->redactSegments($data[$seg], $segments, $index + 1);
            }
        }
    }
}
