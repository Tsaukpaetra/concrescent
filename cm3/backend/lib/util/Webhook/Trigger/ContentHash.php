<?php

namespace CM3_Lib\util\Webhook\Trigger;

use CM3_Lib\util\Webhook\AbstractTrigger;
use CM3_Lib\util\Webhook\TriggerResult;

/**
 * :contentHash trigger — adds a content digest / SHA header to the request.
 *
 * Priority 28 — runs just before :sign (30) so :sign can include the
 * Content-Digest / X-Content-SHA256 header in its signed components list.
 *
 * Config: {"Algorithm": "sha256", "HeaderName": "Content-Digest", "Format": "rfc9530"}
 *
 * Supported formats:
 *   - rfc9530 → `<algorithm>=<base64>:`   (e.g. `sha-256=XyZ...:`)
 *   - hex     → `<hex_digest>`
 *   - base64  → `<base64_digest>`
 */
class ContentHash extends AbstractTrigger
{
    public static function getName(): string
    {
        return 'contentHash';
    }

    public static function getPriority(): int
    {
        return 28;
    }

    /**
     * @param array  $config        Webhook config (contains triggerConfig key)
     * @param string $body          Current request body (JSON string)
     * @param array  $rawPayload    Original JSON-decoded notification payload
     * @param int    $instanceId    Webhook instance ID
     * @param string|null $logId    Log entry ID (null during simulation)
     * @param string|null $url      Target URL
     * @return TriggerResult        Modified config with content digest header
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

        $hashConfig = $config['triggerConfig'];
        if ($hashConfig === false || $hashConfig === null) {
            return new TriggerResult(headers: $config['headers'] ?? []);
        }
        if (!is_array($hashConfig)) {
            return new TriggerResult(headers: $config['headers'] ?? []);
        }

        $algorithm = $hashConfig['Algorithm'] ?? 'sha256';
        $headerName = $hashConfig['HeaderName'] ?? 'Content-Digest';
        $format    = $hashConfig['Format'] ?? 'rfc9530';

        // Compute raw hash of body
        $rawHash = hash($algorithm, $body, true);
        if ($rawHash === false) {
            return new TriggerResult(headers: $config['headers'] ?? []);
        }

        $digestValue = match ($format) {
            'rfc9530' => $this->formatRfc9530($algorithm, $rawHash),
            'hex'     => bin2hex($rawHash),
            'base64'  => base64_encode($rawHash),
            default   => $this->formatRfc9530($algorithm, $rawHash),
        };

        $headers = $config['headers'] ?? [];
        $headers[$headerName] = $digestValue;

        return new TriggerResult(headers: $headers);
    }

    /**
     * Format a digest value as RFC 9530: `<algorithm>=<base64>:`.
     *
     * Normalises the algorithm name (e.g. "sha256" → "sha-256") so
     * callers can pass either form.
     *
     * @param string $algorithm  Hash algorithm name (e.g. "sha256", "sha-256")
     * @param string $rawHash    Raw hash bytes
     * @return string             RFC 9530 digest string
     */
    private function formatRfc9530(string $algorithm, string $rawHash): string
    {
        // Ensure algorithm name follows RFC 9530 convention (e.g. "sha256" → "sha-256")
        $norm = preg_replace('/([a-z]+)(\d+)/', '$1-$2', strtolower($algorithm));
        if ($norm === false) {
            $norm = strtolower($algorithm);
        }
        return $norm . '=' . base64_encode($rawHash) . ':';
    }
}
