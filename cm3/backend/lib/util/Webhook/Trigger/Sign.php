<?php

namespace CM3_Lib\util\Webhook\Trigger;

use CM3_Lib\util\Webhook\AbstractTrigger;
use CM3_Lib\util\Webhook\TriggerResult;
use Psr\Log\LoggerInterface;

/**
 * :sign trigger — computes cryptographic signature and attaches headers.
 *
 * Priority 30 — runs last so it can reference all resolved headers and body.
 *
 * Supports HMAC-SHA256, HMAC-SHA512, Ed25519, RSA-PSS-SHA256, RSA-SHA256.
 * Also adds timestamp and request ID headers if configured.
 */
class Sign extends AbstractTrigger
{
    public function __construct(
        private LoggerInterface $logger
    ) {
    }

    public static function getName(): string
    {
        return 'sign';
    }

    public static function getPriority(): int
    {
        return 30;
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
            $this->logger->warning('Weird issue in :sign configuration, seems missing?', ['config' => $config]);
            return new TriggerResult(headers: $config['headers'] ?? []);
        }

        $sign = $config['triggerConfig'];
        if (!is_array($sign)) {
            $this->logger->warning('Invalid :sign configuration', ['instance_id' => $instanceId]);
            return new TriggerResult(headers: $config['headers'] ?? []);
        }

        $algorithm = $sign['HashAlgorithm'] ?? null;
        $secret = $sign['Secret'] ?? null;
        if (!$algorithm || !$secret) {
            $this->logger->warning(':sign requires HashAlgorithm and Secret', ['instance_id' => $instanceId]);
            return new TriggerResult(headers: $config['headers'] ?? []);
        }

        // Decode secret to raw bytes
        $secretDecodeAs = $sign['SecretDecodeAs'] ?? 'utf8';
        if ($secretDecodeAs === 'base64' && str_starts_with($secret, 'whsec_')) {
            $secret = substr($secret, 6);
        }
        $secretBytes = $this->decodeSecret($secret, $secretDecodeAs);
        if ($secretBytes === null) {
            $this->logger->warning('Failed to decode :sign Secret', [
                'instance_id' => $instanceId,
                'encoding' => $secretDecodeAs,
            ]);
            return new TriggerResult(headers: $config['headers'] ?? []);
        }

        $this->logger->debug(':sign processing', [
            'instance_id' => $instanceId,
            'algorithm' => $algorithm,
            'secret_decode_as' => $secretDecodeAs,
            'secret_hex' => bin2hex($secretBytes),
            'secret_length' => strlen($secretBytes),
            'body_hex' => bin2hex($body),
            'body_length' => strlen($body),
        ]);

        // Build signed components
        $components = $sign['Components'] ?? ['body'];
        $separator = $sign['ComponentSeparator'] ?? '';

        // Compute timestamp and request ID once so the signed values
        // always match the values transmitted in headers.
        $timestampFormat = $sign['TimestampFormat'] ?? 'unix';
        $idFormat        = $sign['IDFormat']        ?? 'uuid';
        $timestamp       = $this->formatTimestamp($timestampFormat);
        $requestId       = $this->formatRequestId($instanceId, $logId, $idFormat);

        $signedParts = [];

        foreach ($components as $component) {
            // Strip surrounding quotes for literal strings
            if (strlen($component) >= 2 && $component[0] === '"' && $component[strlen($component) - 1] === '"') {
                $signedParts[] = substr($component, 1, -1);
                continue;
            }

            switch ($component) {
                case 'body':
                    $signedParts[] = $body;
                    break;
                case 'timestamp':
                    $signedParts[] = $timestamp;
                    break;
                case 'id':
                    $signedParts[] = $requestId;
                    break;
                default:
                    // Header name — look up from resolved headers (case-insensitive)
                    $resolvedHeaders = $config['headers'] ?? [];
                    $signedParts[] = $this->lookupHeader($resolvedHeaders, $component);
                    break;
            }
        }

        $signedPayload = implode($separator, $signedParts);
        if ($this->logger) {
            $this->logger->debug(':sign component values', [
                'instance_id' => $instanceId,
                'components' => $components,
                'separator' => $separator,
                'part_values' => $signedParts,
                'signed_payload_hex' => bin2hex($signedPayload),
                'signed_payload_length' => strlen($signedPayload),
            ]);
        }

        // Compute signature
        $signature = $this->computeSignature($signedPayload, $algorithm, $secretBytes, $instanceId);
        if ($signature === null) {
            $this->logger->warning('Failed to compute signature', [
                'instance_id' => $instanceId,
                'algorithm' => $algorithm,
            ]);
            return new TriggerResult(headers: $config['headers'] ?? []);
        }

        if ($this->logger) {
            $this->logger->debug(':sign computed signature', [
                'instance_id' => $instanceId,
                'algorithm' => $algorithm,
                'signature_hex' => bin2hex($signature),
                'signature_length' => strlen($signature),
            ]);
        }

        // Encode signature output
        $encoding = $sign['Encoding'] ?? 'base64';
        $signatureEncoded = $this->encodeSignature($signature, $encoding);

        if ($this->logger) {
            $this->logger->debug(':sign encoded signature', [
                'instance_id' => $instanceId,
                'encoding' => $encoding,
                'signature_value' => $signatureEncoded,
            ]);
        }

        // Build signature headers
        $headerName = $sign['HeaderName'] ?? 'X-Webhook-Signature';
        $headerPrefix = $sign['HeaderPrefix'] ?? '';
        $signatureHeader = $headerPrefix . $signatureEncoded;
        $headers = $config['headers'] ?? [];
        $headers[$headerName] = $signatureHeader;

        // Add timestamp header if 'timestamp' is in components
        if (in_array('timestamp', $components, true)) {
            $timestampHeaderName = $sign['TimestampHeaderName'] ?? 'X-Webhook-Timestamp';
            if ($timestampHeaderName !== '') {
                $headers[$timestampHeaderName] = $timestamp;
            }
        }

        // Add ID header if 'id' is in components
        if (in_array('id', $components, true)) {
            $idHeaderName = $sign['IDHeaderName'] ?? 'X-Webhook-Id';
            if ($idHeaderName !== '') {
                $headers[$idHeaderName] = $requestId;
            }
        }

        return new TriggerResult(headers: $headers);
    }

    /**
     * Decode a secret string to bytes based on encoding.
     */
    private function decodeSecret(string $secret, string $encoding): ?string
    {
        switch ($encoding) {
            case 'utf8':
                return $secret;
            case 'base64':
                $decoded = base64_decode($secret, true);
                return $decoded !== false ? $decoded : null;
            case 'hex':
                // Validate hex before converting to avoid PHP E_WARNING
                if (strlen($secret) % 2 !== 0 || !ctype_xdigit($secret)) {
                    return null;
                }
                $decoded = hex2bin($secret);
                return $decoded !== false ? $decoded : null;
            case 'pem':
                // openssl_pkey_get_details() returns the *public* key —
                // we need the private key PEM string so that computeSignature
                // can re-parse it.  Validate that $secret is a real private key,
                // then return the original PEM string unchanged.
                $keyObj = openssl_pkey_get_private($secret);
                if ($keyObj === false) {
                    return null;
                }
                // Return the original PEM private key string
                return $secret;
            default:
                return $secret;
        }
    }

    /**
     * Compute a cryptographic signature.
     */
    private function computeSignature(string $payload, string $algorithm, string $key, int $instanceId): ?string
    {
        switch ($algorithm) {
            case 'HMAC-SHA256':
                $hmac = hash_hmac('sha256', $payload, $key, true);
                return $hmac !== false ? $hmac : null;
            case 'HMAC-SHA512':
                $hmac = hash_hmac('sha512', $payload, $key, true);
                return $hmac !== false ? $hmac : null;
            case 'Ed25519':
                // If the key is exactly 64 bytes, treat it as a raw
                // Ed25519 secret key (secret || public, per libsodium).
                if (strlen($key) === SODIUM_CRYPTO_SIGN_SECRETKEYBYTES
                    && function_exists('sodium_crypto_sign_detached')
                ) {
                    return sodium_crypto_sign_detached($payload, $key);
                }
                // PEM key path — Ed25519 keys must be signed with no digest (pass 0).
                // OPENSSL_ALGO_SHA256 is for RSA, not EdDSA.
                $keyObj = openssl_pkey_get_private($key);
                if ($keyObj === false) {
                    return null;
                }
                $signature = '';
                $success = openssl_sign($payload, $signature, $keyObj, 0);
                return $success ? $signature : null;
            case 'RSA-PSS-SHA256':
                // PHP's openssl_sign() only supports PKCS#1 v1.5 padding.
                // We cannot produce a true RSA-PSS signature — warn and bail.
                $this->logger->warning('RSA-PSS-SHA256 is not supported by PHP openssl', [
                    'instance_id' => $instanceId,
                    'note' => 'openssl_sign supports PKCS#1 v1.5 only',
                ]);
                return null;
            case 'RSA-SHA256':
                $keyObj = openssl_pkey_get_private($key);
                if ($keyObj === false) {
                    return null;
                }
                $signature = '';
                $success = openssl_sign($payload, $signature, $keyObj, OPENSSL_ALGO_SHA256);
                return $success ? $signature : null;
            default:
                $this->logger->warning('Unknown signing algorithm', ['algorithm' => $algorithm]);
                return null;
        }
    }

    /**
     * Encode signature bytes to the specified output format.
     */
    private function encodeSignature(string $signature, string $encoding): string
    {
        switch ($encoding) {
            case 'base64':
                return base64_encode($signature);
            case 'base64url':
                return rtrim(strtr(base64_encode($signature), '+/', '-_'), '=');
            case 'hex':
                return bin2hex($signature);
            case 'hexcap':
                return strtoupper(bin2hex($signature));
            default:
                return base64_encode($signature);
        }
    }

    /**
     * Format a timestamp according to the specified format.
     */
    private function formatTimestamp(string $format): string
    {
        switch ($format) {
            case 'unix':
                return (string) time();
            case 'unix_milliseconds':
                // hrtime(true) gives nanosecond precision; convert to ms.
                return (string) (int) (hrtime(true) / 1_000_000);
            case 'iso8601':
                return gmdate('c');
            default:
                $result = date($format);
                return $result !== false ? $result : (string) time();
        }
    }

    /**
     * Format a request ID.
     *
     * Combines $instanceId (traceability), $logId (delivery log), and
     * cryptographically random bytes so every delivery attempt gets a
     * unique ID.
     */
    private function formatRequestId(int $instanceId, ?string $logId, string $format): string
    {
        switch ($format) {
            case 'uuid':
                $namespace = 'a1b2c3d4-e5f6-7890-abcd-ef1234567890';
                // Mix instance ID, optional log ID, and random bytes
                // so every attempt gets a unique identifier.
                $seed = $namespace . '-' . $instanceId;
                if ($logId !== null) {
                    $seed .= '-' . $logId;
                }
                $seed .= random_bytes(16);
                $uuidHex = hash('sha1', $seed, true);
                $uuidHex = bin2hex($uuidHex);
                $parts = [
                    substr($uuidHex, 0, 8),
                    substr($uuidHex, 8, 4),
                    '5' . substr($uuidHex, 13, 3),
                    'b' . substr($uuidHex, 17, 3),
                    substr($uuidHex, 20, 12),
                ];
                return implode('-', $parts);
            default:
                return (string) $instanceId;
        }
    }

    /**
     * Look up a header value by name (case-insensitive).
     */
    private function lookupHeader(array $headers, string $name): string
    {
        $lower = strtolower($name);
        foreach ($headers as $key => $value) {
            if (strtolower($key) === $lower) {
                return (string) $value;
            }
        }
        return '';
    }
}
