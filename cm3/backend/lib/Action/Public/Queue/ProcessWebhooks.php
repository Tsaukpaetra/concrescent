<?php

namespace CM3_Lib\Action\Public\Queue;

use CM3_Lib\AppConfig;
use CM3_Lib\database\SearchTerm;
use CM3_Lib\models\webhook\log as WebhookLog;
use CM3_Lib\models\webhook\instance as WebhookInstance;
use CM3_Lib\util\WebhookDelivery;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use CM3_Lib\Responder\Responder;
use Psr\Log\LoggerInterface;

/**
 * Process pending webhook deliveries.
 *
 * Called by cron on a scheduled interval (e.g. every 30 seconds).
 * Protected via a token hash — the caller passes the SHA-256 hash of
 * `token_secret` in `?token=`; this endpoint compares it with the
 * expected hash using hash_equals() so a log leak doesn't expose the
 * actual secret.
 *
 * The caller must pass the full SHA-256 hash string (64 hex characters)
 * as the token value. This endpoint never stores or logs the raw secret.
 */
final class ProcessWebhooks
{
    private string $expectedHash;

    public function __construct(
        private AppConfig $appConfig,
        private \CM3_Lib\database\DbConnection $db,
        private Responder $responder,
        private WebhookLog $log,
        private WebhookInstance $instance,
        private WebhookDelivery $delivery,
        private LoggerInterface $logger
    ) {
        $secret = $this->appConfig->get('environment')['token_secret'] ?? '';
        if ($secret === '') {
            throw new \RuntimeException('token_secret is empty in AppConfig — queue endpoint cannot be secured');
        }
        $this->expectedHash = hash('sha256', $secret);
    }

    /**
     * @return ResponseInterface
     */
    public function __invoke(ServerRequestInterface $request, ResponseInterface $response, array $params): ResponseInterface
    {
        // ── Input guards: clamp and validate ──────────────────────────────
        $batchSize = max(1, min(200, (int) ($request->getQueryParams()['batch'] ?? 50)));
        $delayMs = (int) ($request->getQueryParams()['delay_ms'] ?? 0);
        $timeoutSeconds = max(1.0, min(120.0, (float) ($request->getQueryParams()['timeout'] ?? 25)));

        // ── Token authentication ──────────────────────────────────────────
        $qp = $request->getQueryParams();
        $token = $qp['token'] ?? '';
        if (!is_string($token) || !hash_equals($this->expectedHash, substr($token, 0, 64))) {
            return $this->responder
                ->withJson($response, ['error' => 'Unauthorized'])
                ->withStatus(401);
        }

        // ── Non-blocking overlap guard ────────────────────────────────────
        $lockPath = sys_get_temp_dir() . '/cm3_webhook_queue.lock';
        $fp = fopen($lockPath, 'c');
        if ($fp === false) {
            $this->logger->warning('Failed to open webhook queue lock file');
            return $this->responder
                ->withJson($response, ['error' => 'Internal error'])
                ->withStatus(500);
        }

        ignore_user_abort(true);
        @set_time_limit((int) ceil($timeoutSeconds + 15));

        if (!flock($fp, LOCK_EX | LOCK_NB)) {
            $this->logger->warning('Webhook queue already running, skipping overlapping invocation');
            try {
                fclose($fp);
            } catch (\Throwable) {
                // ignore
            }
            return $this->responder
                ->withJson($response, ['processed' => 0, 'skipped' => true])
                ->withHeader('Content-Type', 'application/json');
        }

        try {
            return $this->processBatch($request, $response, $batchSize, $delayMs, $timeoutSeconds);
        } finally {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }

    /**
     * Process the webhook batch (non-transactional — each delivery commits immediately).
     *
     * @return ResponseInterface
     */
    private function processBatch(ServerRequestInterface $request, ResponseInterface $response, int $batchSize, int $delayMs, float $timeoutSeconds): ResponseInterface
    {
        $startTime = microtime(true);

        // ── Cleanup stale entries (orphaned/direct-mode stuck) ─────────────
        $cleaned = $this->cleanupStaleEntries();

        // Timeout guard — abort batch before PHP-FPM kills us
        $elapsed = microtime(true) - $startTime;
        if ($elapsed > $timeoutSeconds) {
            $this->logger->warning('Queue processing timed out — aborting batch', [
                'elapsed_ms' => round($elapsed * 1000),
                'timeout_ms' => round($timeoutSeconds * 1000),
                'processed_so_far' => $cleaned,
            ]);
            return $this->responder
                ->withJson($response, ['processed' => $cleaned])
                ->withHeader('Content-Type', 'application/json');
        }

        // Fetch pending entries without a DB transaction — each delivery commits independently.
        $pending = $this->log->Search(
            ['id', 'instance_id', 'context_code', 'template_name', 'request_url', 'request_method', 'request_headers', 'request_data', 'attempt', 'max_attempts', 'pending', 'queued_time', 'retry_after'],
            [
                new SearchTerm('pending', 1),
                new SearchTerm('queued_time', null, 'IS NOT'),
            ],
            ['retry_after', 'queued_time'],
            limit: $batchSize,
        );

        if (empty($pending)) {
            return $this->responder
                ->withJson($response, ['processed' => $cleaned])
                ->withHeader('Content-Type', 'application/json');
        }

        $processed = $cleaned;

        // Cache instance lookups by instance_id within the batch
        $instanceCache = [];

        foreach ($pending as $entry) {
            // Timeout guard — abort batch before PHP-FPM kills us
            $elapsed = microtime(true) - $startTime;
            if ($elapsed > $timeoutSeconds) {
                $this->logger->warning('Queue processing timed out — aborting batch', [
                    'elapsed_ms' => round($elapsed * 1000),
                    'timeout_ms' => round($timeoutSeconds * 1000),
                    'processed_so_far' => $processed,
                ]);
                break;
            }

            // Skip entries whose retry_after has not arrived yet.
            if (!empty($entry['retry_after']) && strtotime($entry['retry_after']) > time()) {
                continue;
            }

            // Resolve instance (cached within batch)
            $instanceId = $entry['instance_id'];
            if (!array_key_exists($instanceId, $instanceCache)) {
                $instanceCache[$instanceId] = $this->instance->GetByID($instanceId, [
                    'id', 'event_id', 'name', 'provider_key', 'endpoint', 'method',
                    'headers', 'max_retries', 'retry_backoff_ms', 'active',
                ]);
            }
            $instance = $instanceCache[$instanceId];

            if (!$instance || !($instance['active'] ?? false)) {
                $this->log->Update([
                    'id' => $entry['id'],
                    'pending' => 0,
                    'success' => 0,
                    'error' => 'Instance inactive or not found',
                ]);
                continue;
            }

            // Decode notification payload — guard against malformed JSON
            $payload = json_decode($entry['request_data'] ?: '[]', true);
            if (!is_array($payload)) {
                $this->log->Update([
                    'id' => $entry['id'],
                    'pending' => 0,
                    'success' => 0,
                    'error' => 'Malformed request_data JSON',
                ]);
                continue;
            }

            $result = $this->delivery->deliverOnce(
                $entry['id'],
                $instance,
                $payload
            );

            $this->logger->info('Webhook delivery attempt', [
                'log_id' => $entry['id'],
                'success' => $result['success'],
                'status' => $result['status'] ?? null,
                'attempt' => $result['attempt'] ?? 0,
                'error' => $result['error'] ?? null,
            ]);

            if ($delayMs > 0) {
                usleep($delayMs * 1000);
            }

            $processed++;
        }

        return $this->responder
            ->withJson($response, ['processed' => $processed])
            ->withHeader('Content-Type', 'application/json');
    }

    /**
     * Find and fail stale pending entries that will never be processed.
     *
     * Conditions for staleness (all must be true):
     * - pending = 1
     * - date_created > 5 minutes ago
     * - queued_time IS NULL (never queued — likely orphaned direct-mode)
     *     OR queued_time is > 5 minutes old (queued but never processed)
     * - retry_after IS NULL (no future retry scheduled)
     *
     * @return int Number of entries cleaned up
     */
    private function cleanupStaleEntries(): int
    {
        $stale = $this->log->Search(
            ['id'],
            [
                new SearchTerm('pending', 1),
                new SearchTerm('date_created', 5, '<', EncapsulationFunction: 'DATE_SUB(NOW(), INTERVAL ? MINUTE)', EncapsulationColumnOnly: false),
                new SearchTerm('queued_time', null, 'IS'),
                new SearchTerm('retry_after', null, 'IS'),
            ],
            limit: 500,
        );

        if (empty($stale)) {
            return 0;
        }

        foreach ($stale as $entry) {
            try {
                $this->log->Update([
                    'id' => $entry['id'],
                    'pending' => 0,
                    'success' => 0,
                    'error' => 'Stale delivery — orphaned or direct-mode stuck > 5 min, never queued',
                ]);
            } catch (\Throwable $e) {
                $this->logger->warning('Failed to clean up stale webhook log entry', [
                    'log_id' => $entry['id'],
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $this->logger->info('Cleaned up stale webhook log entries', [
            'cleaned' => count($stale),
        ]);

        return count($stale);
    }
}
