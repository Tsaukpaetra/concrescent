<?php

namespace CM3_Lib\util\Webhook\Trigger;

use CM3_Lib\util\Webhook\AbstractTrigger;
use CM3_Lib\util\Webhook\TriggerResult;

/**
 * :dynamicUrl trigger — resolves [[variable]] placeholders inside the URL.
 *
 * Priority 15 — runs alongside formUrlEncoded; URL changes propagate to
 * later triggers via the Compiler's url propagation loop.
 *
 * Config: true or {"UrlEncodeValues": true}
 *
 * Resolves [[variable]] placeholders by looking up dot-notation paths
 * against `$rawPayload`. Substituted values are URL-encoded by default
 * so path segments cannot break URL structure.
 */
class DynamicUrl extends AbstractTrigger
{
    public static function getName(): string
    {
        return 'dynamicUrl';
    }

    public static function getPriority(): int
    {
        return 15;
    }

    /**
     * @param array  $config        Webhook config (contains triggerConfig key)
     * @param string $body          Current request body (JSON string)
     * @param array  $rawPayload    Original JSON-decoded notification payload
     * @param int    $instanceId    Webhook instance ID
     * @param string|null $logId    Log entry ID (null during simulation)
     * @param string|null $url      Target URL (may contain [[variable]] placeholders)
     * @return TriggerResult        Modified config with updated URL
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
            return new TriggerResult(headers: $config['headers'] ?? [], url: $url);
        }

        $urlConfig = $config['triggerConfig'];

        // Skip when absent or false/null
        if ($urlConfig === false || $urlConfig === null) {
            return new TriggerResult(headers: $config['headers'] ?? [], url: $url);
        }
        if ($urlConfig === true) {
            $urlConfig = [];
        }
        if (!is_array($urlConfig)) {
            return new TriggerResult(headers: $config['headers'] ?? [], url: $url);
        }

        if ($url === null || $url === '') {
            return new TriggerResult(headers: $config['headers'] ?? [], url: $url);
        }

        $urlEncodeValues = $urlConfig['UrlEncodeValues'] ?? true;

        // Resolve [[variable]] placeholders via dot-path lookup
        $resolvedUrl = preg_replace_callback(
            '/\[\[([^\]]+)\]\]/',
            static function (array $matches) use ($rawPayload, $urlEncodeValues): string {
                $path = $matches[1];
                $value = self::resolvePath($rawPayload, $path);

                if ($value === null) {
                    // Leave unresolved placeholders as-is
                    return $matches[0];
                }

                if (is_bool($value)) {
                    return $urlEncodeValues ? urlencode($value ? 'true' : 'false') : ($value ? 'true' : 'false');
                }

                if (is_scalar($value)) {
                    return $urlEncodeValues ? urlencode((string) $value) : (string) $value;
                }

                // Arrays/objects are JSON-serialised before encoding
                $str = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';
                return $urlEncodeValues ? urlencode($str) : $str;
            },
            $url
        );

        // Only return a new URL when substitution actually changed something
        if ($resolvedUrl === $url) {
            return new TriggerResult(headers: $config['headers'] ?? [], url: $url);
        }

        return new TriggerResult(
            headers: $config['headers'] ?? [],
            url: $resolvedUrl
        );
    }

    /**
     * Resolve a dot-notation path against an array.
     *
     * @param array $input  Source array
     * @param string $path   Dot-separated path (e.g. "user.name.first")
     * @return mixed         Value or null if path not found
     */
    private static function resolvePath(array $input, string $path): mixed
    {
        $current = $input;
        $parts = explode('.', $path);

        foreach ($parts as $key) {
            if (is_array($current) && array_key_exists($key, $current)) {
                $current = $current[$key];
            } else {
                return null;
            }
        }

        return $current;
    }
}
