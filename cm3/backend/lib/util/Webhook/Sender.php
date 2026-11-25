<?php

namespace CM3_Lib\util\Webhook;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\TransferStats;
use Psr\Log\LoggerInterface;

/**
 * Handles HTTP dispatch for webhook delivery.
 *
 * Pure HTTP: retry loops, exponential backoff, HAR timing capture,
 * and 429 rate-limit handling. Expects fully-compiled headers/body.
 * Throws if the request is incomplete.
 */
class Sender
{
    public function __construct(
        private Client $http,
        private LoggerInterface $logger,
        private LogManager $logManager
    ) {
    }

    /**
     * Dispatch a single HTTP request with retry/backoff.
     *
     * Reads the current log state to compute the starting attempt number,
     * so that cron-retried deliveries resume prior HAR timings instead of
     * losing them. Enforces max-attempts at the entry point.
     *
     * @param int    $logId        Log entry ID (for DB updates)
     * @param array  $instance     Instance data (id, endpoint, method, max_retries, retry_backoff_ms)
     * @param string $url          Fully-resolved target URL (after any trigger modifications)
     * @param string $method       HTTP method
     * @param array  $headers      Fully-resolved headers (after trigger execution and signing)
     * @param string $body         Final request body (after trigger modifications)
     * @param bool   $fireBypass   Whether :fireCondition skipped delivery
     * @param string|null $fireReason  Reason for fire bypass
     * @return array Delivery result
     * @throws \InvalidArgumentException if url, method, or headers are missing
     */
    public function deliverOnce(
        int $logId,
        array $instance,
        string $url,
        string $method,
        array $headers,
        string $body,
        bool $fireBypass = false,
        ?string $fireReason = null
    ): array {
        // Guard: request must be fully compiled
        if ($url === '') {
            throw new \InvalidArgumentException('Webhook URL is empty — compilation step may have been skipped');
        }
        if ($method === '') {
            throw new \InvalidArgumentException('Webhook HTTP method is empty — compilation step may have been skipped');
        }

        $instanceId = $instance['id'] ?? 0;
        $maxAttempts = (int)($instance['max_retries'] ?? 3) + 1;
        $backoffMs = (int)($instance['retry_backoff_ms'] ?? 1000);

        // ── Self-contained attempt tracking from log state ─────────────────
        $existingLog = $this->logManager->getLogEntry($logId, ['attempt', 'meta']);
        $previousAttempts = (int)($existingLog['attempt'] ?? 0);
        $startingAttempt = $previousAttempts + 1;

        // Max-attempt safety guard — don't deliver if already past the limit
        if ($startingAttempt > $maxAttempts) {
            $this->logger->warning('Webhook log entry exceeded max attempts, aborting delivery', [
                'log_id' => $logId,
                'starting_attempt' => $startingAttempt,
                'max_attempts' => $maxAttempts,
            ]);
            $this->logManager->updateLogEntry(
                $logId,
                attemptCount: $previousAttempts,
                maxAttempts: $maxAttempts,
                success: false,
                error: 'Max delivery attempts exceeded'
            );
            return [
                'instance_id' => $instanceId,
                'success' => false,
                'status' => null,
                'attempt' => $previousAttempts,
                'max_attempts' => $maxAttempts,
                'error' => 'Max delivery attempts exceeded',
                'exhausted' => true,
            ];
        }

        // Seed attemptEntries from existing meta so HAR timings survive across cron retries
        $attemptEntries = [];
        $metaRaw = $existingLog['meta'] ?? null;
        if (is_string($metaRaw) && strlen($metaRaw) > 0) {
            $decoded = json_decode($metaRaw, true);
            if (is_array($decoded)) {
                $attemptEntries = $decoded;
            }
        } elseif (is_array($metaRaw)) {
            $attemptEntries = $metaRaw;
        }

        // Handle fire bypass without sending HTTP
        if ($fireBypass) {
            $this->logManager->updateLogEntry(
                $logId,
                requestHeaders: $headers,
                responseStatus: 0,
                responseBody: $fireReason,
                attemptCount: 0,
                maxAttempts: $maxAttempts,
                success: false,
                error: 'Webhook skipped: ' . ($fireReason ?: 'fire condition not met')
            );
            return [
                'instance_id' => $instanceId,
                'success' => null,
                'status' => 0,
                'attempt' => 0,
                'max_attempts' => $maxAttempts,
                'error' => 'Webhook skipped: ' . ($fireReason ?: 'fire condition not met'),
                'bypassed' => true,
            ];
        }

        // Cap total backoff wait in direct mode to avoid blocking PHP-FPM workers.
        $maxDirectBackoffMs = 2000;
        $backoffElapsedMs = 0;

        // HAR timing capture — each attempt is a HAR entry.
        $onStats = function (TransferStats $stats) use (&$attemptEntries) {
            $handlerStats = $stats->getHandlerStats() ?: [];
            $namelookup  = (float)($handlerStats['namelookup_time']      ?? -1);
            $connectTime = (float)($handlerStats['connect_time']         ?? -1);
            $appConnect  = (float)($handlerStats['appconnect_time']      ?? -1);
            $preTransfer = (float)($handlerStats['pretransfer_time']     ?? -1);
            $startTransfer = (float)($handlerStats['starttransfer_time'] ?? -1);
            $totalTime   = (float)($handlerStats['total_time']           ?? -1);

            if (!empty($attemptEntries)) {
                $entryIdx = \count($attemptEntries) - 1;
                // Only set timing once per attempt — don't overwrite if multiple
                // redirect hops fire on_stats during a single attempt.
                if (!isset($attemptEntries[$entryIdx]['timing'])) {
                    $attemptEntries[$entryIdx]['timing'] = [
                        'dns'     => $namelookup >= 0     ? round($namelookup * 1000, 2)     : -1,
                        'connect' => $connectTime >= 0    && $namelookup >= 0
                                ? round(($connectTime - $namelookup) * 1000, 2) : -1,
                        'ssl'     => $appConnect >= 0     && $connectTime >= 0
                                ? round(($appConnect - $connectTime) * 1000, 2) : -1,
                        'send'    => $preTransfer >= 0    && max($connectTime, $appConnect) >= 0
                                ? round(($preTransfer - max($connectTime, $appConnect)) * 1000, 2) : 0,
                        'wait'    => $startTransfer >= 0  && $preTransfer >= 0
                                ? round(($startTransfer - $preTransfer) * 1000, 2) : 0,
                        'receive' => $totalTime >= 0      && $startTransfer >= 0
                                ? round(($totalTime - $startTransfer) * 1000, 2) : 0,
                        'total'   => $totalTime >= 0      ? round($totalTime * 1000, 2) : 0,
                    ];
                }
            }
        };

        for ($attempt = $startingAttempt; $attempt <= $maxAttempts; $attempt++) {
            $attemptCount = $attempt;
            $requestStart = hrtime(true);
            $success = false; // Reset before each attempt; only set true on 2xx success
            try {
                $attemptEntries[] = ['attempt' => $attempt];

                $response = $this->http->request($method, $url, [
                    'headers'         => $headers,
                    'body'            => $body,
                    'timeout'         => 30,
                    'connect_timeout' => 10,
                    'on_stats'        => $onStats,
                ]);

                $requestDuration = (hrtime(true) - $requestStart) / 1e6;
                $responseStatus = $response->getStatusCode();
                $responseBody = (string) $response->getBody();
                $success = ($responseStatus >= 200 && $responseStatus < 300);

                $entryIdx = \count($attemptEntries) - 1;
                $attemptEntries[$entryIdx]['status'] = $responseStatus;
                // Truncate response body to prevent bloating meta column
                $attemptEntries[$entryIdx]['body']   = substr($responseBody, 0, 2048);
                $attemptEntries[$entryIdx]['success'] = $success;
                $attemptEntries[$entryIdx]['content_type'] = $response->getHeaderLine('Content-Type');

                if (empty($attemptEntries[$entryIdx]['timing'])) {
                    $attemptEntries[$entryIdx]['timing'] = ['total' => round($requestDuration, 2)];
                }
                break;

            } catch (RequestException $e) {
                $responseStatus = $e->hasResponse() ? $e->getResponse()->getStatusCode() : null;
                $responseBody = $e->hasResponse() ? (string) $e->getResponse()->getBody() : null;
                $error = $e->getMessage();

                if ($e->hasResponse()) {
                    $entryIdx = \count($attemptEntries) - 1;
                    $attemptEntries[$entryIdx]['status'] = $responseStatus;
                    // Truncate response body to prevent bloating meta column
                    $attemptEntries[$entryIdx]['body']   = substr($responseBody, 0, 2048);
                    $attemptEntries[$entryIdx]['error']  = $error;
                    $attemptEntries[$entryIdx]['content_type'] = $e->getResponse()->getHeaderLine('Content-Type');
                } else {
                    $entryIdx = \count($attemptEntries) - 1;
                    $attemptEntries[$entryIdx]['error'] = $error;
                    if (!isset($attemptEntries[$entryIdx]['timing'])) {
                        $attemptEntries[$entryIdx]['timing'] = ['total' => round((hrtime(true) - $requestStart) / 1e6, 2)];
                    }
                }

                // 429 → schedule backoff retry
                if ($responseStatus === 429) {
                    $this->logger->debug('RequestException branch: 429 — scheduling retry or breaking', [
                        'log_id' => $logId,
                        'attempt' => $attempt,
                        'max_attempts' => $maxAttempts,
                        'has_response' => true,
                    ]);
                    $retryAfter = $this->parseRetryAfter($e->getResponse());
                    if ($attempt >= $maxAttempts) {
                        // Exhausted — fail cleanly instead of retrying forever
                        break;
                    }
                    $this->logManager->scheduleRetry(
                        logId: $logId,
                        responseStatus: $responseStatus,
                        responseBody: $responseBody,
                        attempt: $attempt,
                        maxAttempts: $maxAttempts,
                        retryAfter: $retryAfter,
                        meta: $attemptEntries,
                        requestHeaders: $headers,
                        error: 'Rate limited (429)'
                    );
                    $this->logger->warning('Webhook rate-limited (429), scheduled for retry', [
                        'log_id' => $logId,
                        'retry_after' => date('Y-m-d H:i:s', time() + $retryAfter),
                    ]);
                    return [
                        'instance_id' => $instanceId,
                        'success' => null,
                        'status' => 429,
                        'attempt' => $attempt,
                        'max_attempts' => $maxAttempts,
                        'error' => 'Rate limited (429)',
                        'retry_after' => $retryAfter,
                    ];
                }

                // Retryable: no response or server error
                if (!$e->hasResponse() || $responseStatus >= 500) {
                    $this->logger->debug('RequestException branch: retryable (no response or server error)', [
                        'log_id' => $logId,
                        'attempt' => $attempt,
                        'max_attempts' => $maxAttempts,
                        'has_response' => $e->hasResponse(),
                        'response_status' => $responseStatus,
                        'will_backoff' => $attempt < $maxAttempts,
                    ]);
                    if ($attempt < $maxAttempts) {
                        $backoffMsForAttempt = (int)($backoffMs * pow(2, $attempt - 1));
                        if ($backoffElapsedMs + $backoffMsForAttempt > $maxDirectBackoffMs) {
                            $nextRetrySeconds = max(1, (int) ceil($backoffMsForAttempt / 1000));
                            $this->logManager->scheduleRetry(
                                logId: $logId,
                                responseStatus: $responseStatus,
                                responseBody: $responseBody,
                                attempt: $attempt,
                                maxAttempts: $maxAttempts,
                                retryAfter: $nextRetrySeconds,
                                meta: $attemptEntries,
                                requestHeaders: $headers,
                                error: $error
                            );
                            $this->logger->info('Webhook retry exceeded direct-mode backoff cap, scheduled for cron', [
                                'log_id' => $logId,
                                'next_retry' => date('Y-m-d H:i:s', time() + $nextRetrySeconds),
                            ]);
                            return [
                                'instance_id' => $instanceId,
                                'success' => null,
                                'status' => $responseStatus,
                                'attempt' => $attempt,
                                'max_attempts' => $maxAttempts,
                                'error' => $error,
                                'scheduled_for_retry' => true,
                            ];
                        }
                        $backoffElapsedMs += $backoffMsForAttempt;
                        usleep((int)($backoffMsForAttempt * 1000));
                        continue;
                    }
                }
                // Client error (4xx) — not retryable, fall through to log result
                $this->logger->debug('RequestException branch: client error (4xx), falling through to final update', [
                    'log_id' => $logId,
                    'attempt' => $attempt,
                    'response_status' => $responseStatus,
                    'success' => $success,
                    'error' => $error,
                ]);
                break;

            } catch (\Throwable $e) {
                $error = $e->getMessage();
                $this->logger->debug('RequestException branch: generic Throwable exception', [
                    'log_id' => $logId,
                    'attempt' => $attempt,
                    'error' => $error,
                ]);
                // Check that the current attempt has an entry (prevents duplicate entries)
                $lastAttempt = $attemptEntries[array_key_last($attemptEntries)]['attempt'] ?? null;
                if ($lastAttempt !== $attempt) {
                    $attemptEntries[] = [
                        'attempt' => $attempt,
                        'error' => $error,
                        'timing' => ['total' => round((hrtime(true) - $requestStart) / 1e6, 2)],
                    ];
                }
                if ($attempt < $maxAttempts) {
                    $backoffMsForAttempt = (int)($backoffMs * pow(2, $attempt - 1));
                    if ($backoffElapsedMs + $backoffMsForAttempt > $maxDirectBackoffMs) {
                        $nextRetrySeconds = max(1, (int) ceil($backoffMsForAttempt / 1000));
                        $this->logManager->scheduleRetry(
                            logId: $logId,
                            responseStatus: null,
                            responseBody: null,
                            attempt: $attempt,
                            maxAttempts: $maxAttempts,
                            retryAfter: $nextRetrySeconds,
                            meta: $attemptEntries,
                            requestHeaders: $headers,
                            error: $error
                        );
                        $this->logger->info('Webhook retry exceeded direct-mode backoff cap (exception), scheduled for cron', [
                            'log_id' => $logId,
                            'next_retry' => date('Y-m-d H:i:s', time() + $nextRetrySeconds),
                            'error' => $error,
                        ]);
                        return [
                            'instance_id' => $instanceId,
                            'success' => null,
                            'status' => null,
                            'attempt' => $attempt,
                            'max_attempts' => $maxAttempts,
                            'error' => $error,
                            'scheduled_for_retry' => true,
                        ];
                    }
                    $backoffElapsedMs += $backoffMsForAttempt;
                    usleep((int)($backoffMsForAttempt * 1000));
                    continue;
                }
                break;
            }
        }

        // Persist HAR timing meta, processed headers, and final result in a single update
        $logData = [];
        if (!empty($attemptEntries)) {
            $logData['meta'] = $attemptEntries;
        }
        $logData['requestHeaders'] = $headers;
        $logData['responseStatus'] = $responseStatus;
        $logData['responseBody'] = $responseBody;
        $logData['attemptCount'] = $attemptCount;
        $logData['maxAttempts'] = $maxAttempts;
        $logData['success'] = $success;
        $logData['error'] = $error;

        $this->logger->debug('Final updateLogEntry called', [
            'log_id' => $logId,
            'attempt_count' => $attemptCount,
            'max_attempts' => $maxAttempts,
            'success' => $success,
            'response_status' => $responseStatus,
            'error' => $error,
            'has_meta' => !empty($attemptEntries),
            'fields_written' => array_keys($logData),
        ]);

        $updateResult = $this->logManager->updateLogEntry($logId, ...$logData);

        $this->logger->debug('Final updateLogEntry returned', [
            'log_id' => $logId,
            'success_value_sent' => $success,
            'pending_will_be_0' => $success !== null,
        ]);

        return [
            'instance_id' => $instanceId,
            'success' => $success,
            'status' => $responseStatus,
            'attempt' => $attemptCount,
            'max_attempts' => $maxAttempts,
            'error' => $error,
        ];
    }

    /**
     * Parse Retry-After header from a 429 response.
     *
     * Clamped to [1, 3600] to prevent malformed or extreme values from
     * delaying retries indefinitely.
     *
     * @param \Psr\Http\Message\ResponseInterface $response
     * @return int Seconds to wait before retrying
     */
    private function parseRetryAfter(\Psr\Http\Message\ResponseInterface $response): int
    {
        $header = $response->getHeaderLine('Retry-After');
        if ($header === '') {
            return 30;
        }

        if (ctype_digit($header)) {
            return min(3600, max(1, (int) $header));
        }

        $timestamp = strtotime($header);
        if ($timestamp !== false && $timestamp > time()) {
            return min(3600, max(1, $timestamp - time()));
        }

        return 30;
    }
}
