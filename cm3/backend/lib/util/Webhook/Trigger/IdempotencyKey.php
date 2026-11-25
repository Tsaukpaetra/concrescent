<?php

namespace CM3_Lib\util\Webhook\Trigger;

use CM3_Lib\util\Webhook\AbstractTrigger;
use CM3_Lib\util\Webhook\TriggerResult;

/**
 * :idempotencyKey trigger — attaches a deterministic idempotency header.
 *
 * Priority 22 — runs before :sign (30) so the key is included
 * in the signed components list.
 *
 * Config: true or {"HeaderName": "Idempotency-Key", "Prefix": "cm3_wh_"}
 *
 * Produces a deterministic value from `$instanceId` and `$logId` so
 * retries send the exact same key while distinct events get unique keys.
 * During simulation ($logId === null) falls back to a random UUIDv4.
 */
class IdempotencyKey extends AbstractTrigger
{
    public static function getName(): string
    {
        return 'idempotencyKey';
    }

    public static function getPriority(): int
    {
        return 22;
    }

    /**
     * @param array  $config        Webhook config (contains triggerConfig key)
     * @param string $body          Current request body (JSON string)
     * @param array  $rawPayload    Original JSON-decoded notification payload
     * @param int    $instanceId    Webhook instance ID
     * @param string|null $logId    Log entry ID (null during simulation)
     * @param string|null $url      Target URL
     * @return TriggerResult        Modified config with idempotency header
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

        $idConfig = $config['triggerConfig'];

        // Skip when absent, false, or null
        if ($idConfig === false || $idConfig === null) {
            return new TriggerResult(headers: $config['headers'] ?? []);
        }
        if ($idConfig === true) {
            $idConfig = [];
        }
        if (!is_array($idConfig)) {
            return new TriggerResult(headers: $config['headers'] ?? []);
        }

        $headerName = $idConfig['HeaderName'] ?? 'Idempotency-Key';
        $prefix     = $idConfig['Prefix']     ?? 'cm3_wh_';

        // Deterministic key from instanceId + logId
        // For retries (same instanceId + logId), same SHA-256 digest
        // During simulation (logId === null), random UUIDv4 per attempt
        if ($logId !== null) {
            $digest  = hash('sha256', "{$instanceId}:{$logId}");
            $keyValue = $prefix . $digest;
        } else {
            $keyValue = $prefix . $this->generateUuidV4();
        }

        $headers = $config['headers'] ?? [];
        $headers[$headerName] = $keyValue;

        return new TriggerResult(headers: $headers);
    }

    /**
     * Generate a random UUID v4.
     *
     * @return string UUID v4 string (xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx)
     */
    private function generateUuidV4(): string
    {
        $hex = bin2hex(random_bytes(16)); // 32 hex chars, big-endian

        // Set version to 4 (position 12 in hex = high nibble of byte 6)
        $hex = substr($hex, 0, 12) . '4' . substr($hex, 13);

        // Set variant to RFC 4122 (position 16-17 in hex = high 2 bits of byte 8)
        $highNibble = hexdec($hex[16]) & 0x3 | 0x2; // keep low 2 bits, set high 2 to '10'
        $hex        = substr($hex, 0, 16) . dechex($highNibble) . substr($hex, 17);

        // Insert hyphens at standard UUID positions (8-4-4-4-12)
        return substr($hex, 0, 8)
             . '-' . substr($hex, 8, 4)
             . '-' . substr($hex, 12, 4)
             . '-' . substr($hex, 16, 4)
             . '-' . substr($hex, 20, 12);
    }
}
