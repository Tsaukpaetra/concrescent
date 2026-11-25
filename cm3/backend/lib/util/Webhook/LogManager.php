<?php

namespace CM3_Lib\util\Webhook;

use CM3_Lib\database\DbConnection;
use CM3_Lib\models\webhook\log as WebhookLog;
use Psr\Log\LoggerInterface;

/**
 * Centralises all database log operations for webhook delivery.
 *
 * Where multiple updates target the same log entry in quick succession,
 * updateLogEntry() coalesces them into a single DB call with conditional
 * handling (e.g. json-encoding array meta, auto-computing MD5 hashes).
 */
class LogManager
{
    public function __construct(
        private WebhookLog $log,
        private LoggerInterface $logger
    ) {
    }

    /**
     * Create a new log entry for a webhook delivery attempt.
     *
     * @param array  $instance      Instance row (id, event_id, endpoint, method, headers, max_retries, name)
     * @param string $context       Context code
     * @param string $templateName  Template name
     * @param string $payloadJson   Raw JSON payload
     * @param string|null $compiledBody  Pre-compiled body (may be null)
     * @param bool   $queued        Whether this delivery is queued
     * @return int                  Created log entry ID
     */
    public function createLogEntry(array $instance, string $context, string $templateName, string $payloadJson, ?string $compiledBody = null, bool $queued = false): int
    {
        $url = $instance['endpoint'] ?? '';
        $method = strtoupper($instance['method'] ?? 'POST');

        $logEntry = [
            'event_id' => $instance['event_id'],
            'instance_id' => $instance['id'],
            'context_code' => $context,
            'template_name' => $templateName,
            'event_type' => $templateName,
            'request_url' => $url,
            'request_method' => $method,
            'request_headers' => json_encode($this->maskSecretHeadersArray(json_decode($instance['headers'] ?? '{}', true) ?: [])),
            'request_data' => $payloadJson,
            'request_data_md5' => md5($payloadJson),
            'request_body' => $compiledBody,
            'request_body_md5' => $compiledBody !== null ? md5($compiledBody) : null,
            'max_attempts' => (int)($instance['max_retries'] ?? 3) + 1,
            'pending' => 1,
            'queued_time' => $queued ? date('Y-m-d H:i:s') : null,
        ];

        $this->logger->debug('Creating log entry', [
            'log_entry' => [
                'event_id' => $logEntry['event_id'],
                'instance_id' => $logEntry['instance_id'],
                'context_code' => $logEntry['context_code'],
                'template_name' => $logEntry['template_name'],
                'event_type' => $logEntry['event_type'],
                'request_url' => substr($logEntry['request_url'], 0, 200),
                'request_method' => $logEntry['request_method'],
                'request_headers' => $logEntry['request_headers'],
                'request_data_length' => strlen($logEntry['request_data']),
                'request_data_md5' => $logEntry['request_data_md5'],
                'max_attempts' => $logEntry['max_attempts'],
                'pending' => $logEntry['pending'],
                'queued_time' => $logEntry['queued_time'],
            ],
        ]);

        $id = $this->log->Create($logEntry);
        return $id['id'] ?? 0;
    }

    /**
     * Update the log entry with final delivery results.
     *
     * Coalesces fields: if meta is an array it is json_encoded; if request_body is
     * provided request_body_md5 is auto-computed, etc. A single DB update is used.
     *
     * @param int    $logId         Log entry ID
     * @param int|null $responseStatus  HTTP response status
     * @param string|null $responseBody  HTTP response body
     * @param int    $attemptCount  Number of attempts made
     * @param int    $maxAttempts   Maximum attempts allowed
     * @param bool   $success       Whether delivery succeeded
     * @param string|null $error       Error message
     */
    public function updateLogEntry(
        int $logId,
        ?int $responseStatus = null,
        ?string $responseBody = null,
        ?int $attemptCount = null,
        ?int $maxAttempts = null,
        ?bool $success = null,
        ?string $error = null,
        ?array $meta = null,
        ?array $requestHeaders = null,
        ?string $requestUrl = null,
        ?string $requestBody = null
    ): void {
        $maxLen = 65535; // MySQL TEXT column size

        $this->logger->debug('updateLogEntry called', [
            'log_id' => $logId,
            'success_param' => $success,
            'response_status' => $responseStatus,
            'attempt_count' => $attemptCount,
            'max_attempts' => $maxAttempts,
            'error' => $error,
            'has_meta' => $meta !== null,
            'has_request_headers' => $requestHeaders !== null,
        ]);

        if ($responseBody !== null && strlen($responseBody) > $maxLen) {
            $this->logger->warning('Webhook response body truncated to max TEXT length', [
                'log_id' => $logId,
                'original_length' => strlen($responseBody),
            ]);
        }

        $logData = [];

        if ($responseStatus !== null) {
            $logData['response_status'] = $responseStatus;
        }
        if ($responseBody !== null) {
            $logData['response_body'] = substr($responseBody, 0, $maxLen);
        }
        if ($attemptCount !== null) {
            $logData['attempt'] = $attemptCount;
        }
        if ($maxAttempts !== null) {
            $logData['max_attempts'] = $maxAttempts;
        }
        if ($success !== null) {
            $logData['success'] = $success ? 1 : 0;
        }
        if ($error !== null) {
            $logData['error'] = $error;
        }
        // Always mark non-pending on final update
        if ($success !== null) {
            $logData['pending'] = 0;
        }

        // Conditional: meta array → json_encoded
        if ($meta !== null) {
            $logData['meta'] = is_string($meta) ? $meta : json_encode($meta, JSON_UNESCAPED_UNICODE);
        }

        // Conditional: headers provided → mask sensitive values and encode
        if ($requestHeaders !== null) {
            $logData['request_headers'] = json_encode($this->maskSecretHeadersArray($requestHeaders));
        }

        // Optional: update request URL
        if ($requestUrl !== null) {
            $logData['request_url'] = $requestUrl;
        }

        // Optional: update request body and its MD5
        if ($requestBody !== null) {
            $logData['request_body'] = $requestBody;
            $logData['request_body_md5'] = md5($requestBody);
        }

        if (empty($logData)) {
            return;
        }

        $this->logger->debug('updateLogEntry DB call', [
            'log_id' => $logId,
            'fields' => array_keys($logData),
            'success_value' => $logData['success'] ?? null,
            'pending_value' => $logData['pending'] ?? null,
        ]);

        $this->log->Update(['id' => $logId] + $logData);
    }

    /**
     * Schedule a retry by setting retry_after and queued_time.
     *
     * Persists attemptEntries (meta), masked request headers, and the
     * current error alongside the retry schedule.
     *
     * @param int    $logId         Log entry ID
     * @param int|null $responseStatus  HTTP response status (may be null for exceptions)
     * @param string|null $responseBody  HTTP response body
     * @param int    $attempt       Current attempt number
     * @param int    $maxAttempts   Maximum attempts allowed
     * @param int    $retryAfter    Seconds until next retry
     * @param array|null $meta      Attempt tracking entries (JSON-encoded)
     * @param array|null $requestHeaders  Request headers (masked and JSON-encoded)
     * @param string|null $error    Error message from the failed attempt
     */
    public function scheduleRetry(
        int $logId,
        ?int $responseStatus,
        ?string $responseBody,
        int $attempt,
        int $maxAttempts,
        int $retryAfter,
        ?array $meta = null,
        ?array $requestHeaders = null,
        ?string $error = null
    ): void {
        $maxLen = 65535;

        $this->logger->debug('scheduleRetry called', [
            'log_id' => $logId,
            'attempt' => $attempt,
            'max_attempts' => $maxAttempts,
            'retry_after' => $retryAfter,
            'error' => $error,
        ]);

        if ($responseBody !== null && strlen($responseBody) > $maxLen) {
            $this->logger->warning('Webhook response body truncated to max TEXT length', [
                'log_id' => $logId,
                'original_length' => strlen($responseBody),
            ]);
        }

        $logData = [
            'id' => $logId,
            'response_status' => $responseStatus,
            'response_body' => $responseBody ? substr($responseBody, 0, $maxLen) : null,
            'attempt' => $attempt,
            'max_attempts' => $maxAttempts,
            'pending' => 1,
            'success' => null,
            'queued_time' => date('Y-m-d H:i:s'),
            'retry_after' => date('Y-m-d H:i:s', time() + $retryAfter),
            'date_modified' => date('Y-m-d H:i:s'),
        ];

        if ($error !== null) {
            $logData['error'] = $error;
        }

        if ($meta !== null) {
            $logData['meta'] = json_encode($meta, JSON_UNESCAPED_UNICODE);
        }

        if ($requestHeaders !== null) {
            $logData['request_headers'] = json_encode($this->maskSecretHeadersArray($requestHeaders));
        }

        $this->log->Update($logData);
    }

    /**
     * Fetch a single log entry by ID with selected columns.
     *
     * @param int   $logId       Log entry ID
     * @param array $columns     Columns to return
     * @return array|null        Log entry row or null
     */
    public function getLogEntry(int $logId, array $columns = []): ?array
    {
        return $this->log->GetByID($logId, $columns) ?: null;
    }

    /**
     * Mask sensitive headers before logging (array input/output).
     *
     * Masks headers matching common secret/signature patterns. Keeps first
     * and last 3 characters for traceability unless value is under 10 chars.
     *
     * @param array $headers Header name => value map
     * @return array Masked header map
     */
    public function maskSecretHeadersArray(array $headers): array
    {
        $sensitiveKeys = ['authorization', 'x-api-key', 'api-key', 'token', 'cookie'];
        $sensitivePatterns = [
            '/^secret$/i',
            '/^api[-_]?key$/i',
            '/^sig($|[-_])/i',
            '/^password$/i',
        ];
        foreach ($headers as $key => $value) {
            $lowerKey = strtolower($key);
            $isSensitive = in_array($lowerKey, $sensitiveKeys, true);
            if (!$isSensitive) {
                foreach ($sensitivePatterns as $pattern) {
                    if (preg_match($pattern, $lowerKey)) {
                        $isSensitive = true;
                        break;
                    }
                }
            }
            if ($isSensitive && $value !== null && $value !== '') {
                $len = strlen((string) $value);
                if ($len < 10) {
                    $headers[$key] = '*** masked ***';
                } else {
                    $headers[$key] = substr((string) $value, 0, 1) . '*** masked ***' . substr((string) $value, -3);
                }
            }
        }
        return $headers;
    }
}
