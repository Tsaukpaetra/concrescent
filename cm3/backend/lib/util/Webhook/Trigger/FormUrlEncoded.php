<?php

namespace CM3_Lib\util\Webhook\Trigger;

use CM3_Lib\util\Webhook\AbstractTrigger;
use CM3_Lib\util\Webhook\TriggerResult;

/**
 * :formUrlEncoded trigger — converts JSON body to application/x-www-form-urlencoded.
 *
 * Priority 15 — runs after wrapPayload.
 *
 * Config: true or {"NumericPrefix": "", "EncodingType": "RFC1738"}
 *
 * Decodes a JSON object `$body` into an array, encodes it via http_build_query(),
 * and sets Content-Type: application/x-www-form-urlencoded on `$headers`
 * so the Compiler does not fall back to application/json.
 */
class FormUrlEncoded extends AbstractTrigger
{
    public static function getName(): string
    {
        return 'formUrlEncoded';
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
     * @param string|null $url      Target URL
     * @return TriggerResult        Modified config with form-encoded body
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

        $formConfig = $config['triggerConfig'];

        // Skip when absent, false, or null
        if ($formConfig === false || $formConfig === null) {
            return new TriggerResult(headers: $config['headers'] ?? []);
        }
        if ($formConfig === true) {
            $formConfig = [];
        }
        if (!is_array($formConfig)) {
            return new TriggerResult(headers: $config['headers'] ?? []);
        }

        // Decode JSON body
        $data = json_decode($body, true);
        if (!is_array($data)) {
            // Cannot form-encode non-object JSON (primitives, booleans, etc.)
            return new TriggerResult(headers: $config['headers'] ?? []);
        }

        // Only form-encode associative arrays (JSON objects).
        // Numeric-indexed arrays lose semantic meaning when encoded as
        // key[0]=val, key[1]=val unless a NumericPrefix is provided.
        if (array_is_list($data) && !array_key_exists('NumericPrefix', $formConfig)) {
            return new TriggerResult(headers: $config['headers'] ?? []);
        }

        $numericPrefix = $formConfig['NumericPrefix'] ?? '';
        $encodingType  = $formConfig['EncodingType'] ?? 'PHP';

        $queryString = http_build_query(
            $data,
            $numericPrefix,
            '&',
            $encodingType === 'RFC1738' ? PHP_QUERY_RFC1738 : PHP_QUERY_RFC3986
        );

        $headers = $config['headers'] ?? [];
        $headers['Content-Type'] = 'application/x-www-form-urlencoded';

        return new TriggerResult(
            headers: $headers,
            body: $queryString
        );
    }
}
