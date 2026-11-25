<?php

namespace CM3_Lib\util\Webhook\Trigger;

use CM3_Lib\util\Webhook\AbstractTrigger;
use CM3_Lib\util\Webhook\TriggerResult;

/**
 * :basicAuth trigger — sets Basic Authentication header.
 *
 * Priority 25 — runs before :sign so credentials are included
 * in the signed components list.
 *
 * Config: {"Username": "...", "Password": "..."}
 *
 * Sets `Authorization: Basic <base64>` where the value is
 * `base64_encode("{$username}:{$password}")`.
 */
class BasicAuth extends AbstractTrigger
{
    public static function getName(): string
    {
        return 'basicAuth';
    }

    public static function getPriority(): int
    {
        return 25;
    }

    /**
     * @param array  $config        Webhook config (contains triggerConfig key)
     * @param string $body          Current request body (JSON string)
     * @param array  $rawPayload    Original JSON-decoded notification payload
     * @param int    $instanceId    Webhook instance ID
     * @param string|null $logId    Log entry ID (null during simulation)
     * @param string|null $url      Target URL
     * @return TriggerResult        Modified config with Authorization header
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

        $authConfig = $config['triggerConfig'];
        if (!is_array($authConfig)) {
            return new TriggerResult(headers: $config['headers'] ?? []);
        }

        $username = $authConfig['Username'] ?? '';
        $password = $authConfig['Password'] ?? '';

        $credentials = base64_encode("{$username}:{$password}");

        $headers = $config['headers'] ?? [];
        $headers['Authorization'] = 'Basic ' . $credentials;

        return new TriggerResult(headers: $headers);
    }
}
