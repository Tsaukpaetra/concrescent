<?php

namespace CM3_Lib\util;

use CM3_Lib\AppConfig;
use CM3_Lib\database\SearchTerm;
use CM3_Lib\models\eventinfo;
use CM3_Lib\models\webhook\template as WebhookTemplate;
use CM3_Lib\models\webhook\instance as WebhookInstance;
use CM3_Lib\util\Webhook\Compiler;
use CM3_Lib\util\Webhook\LogManager;
use CM3_Lib\util\Webhook\Sender;
use Psr\Log\LoggerInterface;

class WebhookDelivery
{
    private string $templateDir;
    private string $webhookContextDir;
    /** @var array<string, array> Cached event info keyed by event_id */
    private array $eventCache = [];

    public function __construct(
        private AppConfig $appConfig,
        private WebhookTemplate $template,
        private WebhookInstance $instance,
        private LoggerInterface $logger,
        private CurrentUserInfo $currentUser,
        private eventinfo $eventinfo,
        private Compiler $compiler,
        private Sender $sender,
        private LogManager $logManager
    ) {
        $configBase = dirname(__DIR__, 2) . '/config/templates/';
        $this->templateDir = $configBase . 'Webhook/';
        $this->webhookContextDir = $configBase . 'WebhookContext/';
    }

    /**
     * Deliver a webhook notification to all matching instances.
     *
     * @param string      $context      Badge context code (A, S, B, E, G, M)
     * @param string      $template     Template name (type-status, e.g. 'payment-completed')
     * @param array       $payload      Notification payload data
     * @param int|null    $instanceId   Specific instance to deliver to (null = dispatch to all matching)
     * @return array Results keyed by instance_id
     */
    public function deliver(string $context, string $template, array $payload, ?int $instanceId = null): array
    {
        try {
            return $this->doDeliver($context, $template, $payload, $instanceId);
        } catch (\Throwable $e) {
            $logData = [
                'context' => $context,
                'template' => $template,
                'instanceId' => $instanceId,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ];

            // Include DB error details if it's a DbException
            if ($e instanceof \CM3_Lib\database\DbException) {
                $dbData = $e->getData();
                if (is_array($dbData)) {
                    $logData['db_errors'] = $dbData;
                }
                $sql = $e->getSQL();
                if (!empty($sql)) {
                    $logData['sql'] = $sql;
                }
            }

            $this->logger->error('Webhook deliver failed with exception', $logData);
            return [];
        }
    }

    /**
     * Deliver to a single specific instance (for resend), creating a fresh log entry.
     *
     * @param int    $instanceId     The instance to deliver to
     * @param string $context        Context code for template lookup
     * @param string $template       Template name
     * @param array  $payload        Notification payload
     * @return array Delivery result with instance_id, success, status, attempt, max_attempts, error, queued
     */
    public function deliverToSingleInstance(int $instanceId, string $context, string $template, array $payload): array
    {
        // Fetch the specific instance config
        $instanceData = $this->instance->GetByID($instanceId, [
            'id', 'event_id', 'name', 'provider_key', 'endpoint', 'method',
            'headers', 'event_filter', 'max_retries', 'retry_backoff_ms', 'queue', 'active',
        ]);

        if (!$instanceData) {
            $this->logger->warning('Re-send: instance not found', ['instance_id' => $instanceId]);
            return [
                'instance_id' => $instanceId,
                'success' => false,
                'status' => null,
                'attempt' => 0,
                'max_attempts' => 1,
                'error' => 'Instance not found',
            ];
        }

        if (!($instanceData['active'] ?? false)) {
            $this->logger->warning('Re-send: instance is inactive', ['instance_id' => $instanceId]);
            return [
                'instance_id' => $instanceId,
                'success' => false,
                'status' => null,
                'attempt' => 0,
                'max_attempts' => 1,
                'error' => 'Instance is inactive',
            ];
        }

        // Instance data is authoritative — no disk template fallback.
        $resolvedTemplate = $this->resolveTemplateForDelivery($context, $template, $instanceData['id']);
        $isQueued = !empty($instanceData['queue']) || ($resolvedTemplate['queue'] ?? false);

        // Compile body at staging — idempotent, deterministic.
        $rawPayload = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        $mergedConfig = $this->compiler->mergeConfig($instanceData, $resolvedTemplate ?: []);
        $compiledBody = $this->compiler->resolveBody($mergedConfig['payload_template'] ?? null, $payload, $rawPayload);

        $maxAttempts = (int)($instanceData['max_retries'] ?? 3) + 1;

        // Create a fresh log entry for this re-send — body is pre-compiled here
        $logId = $this->logManager->createLogEntry(
            $instanceData, $context, $template, $rawPayload, $compiledBody, $isQueued
        );

        $this->logger->info('Webhook re-send dispatched', [
            'old_log_id' => $instanceId,
            'new_log_id' => $logId,
            'instance_id' => $instanceData['id'],
            'context' => $context,
            'template' => $template,
            'queued' => $isQueued,
        ]);

        // Queue mode: skip HTTP delivery, let the worker dispatch
        if ($isQueued) {
            return [
                'instance_id' => $instanceData['id'],
                'new_log_id' => $logId,
                'success' => null,
                'status' => null,
                'attempt' => 0,
                'max_attempts' => $maxAttempts,
                'error' => null,
                'queued' => true,
            ];
        }

        // Direct mode: compile headers, resolve triggers, dispatch via sender
        return $this->deliverOnce(
            $logId,
            $instanceData,
            $payload
        );
    }

    /**
     * Deliver a single webhook request using stored data (for queue worker).
     *
     * The payload body is pre-compiled at staging. This method compiles
     * headers (regenerating signatures with fresh timestamps), resolves
     * triggers, and delegates HTTP dispatch to the Sender.
     *
     * @param int    $logId     Log entry ID to update
     * @param array  $instance  Instance data (provider_key, endpoint, method, max_retries, retry_backoff_ms)
     * @param array  $payload   Notification payload (for header @-substitution and control directives)
     * @return array Delivery result
     */
    public function deliverOnce(
        int $logId,
        array $instance,
        array $payload
    ): array {
        // Pre-compiled body was set at staging. If the log has it, reuse it;
        // otherwise fall back to raw request_data (should never happen in normal flow).
        $existingLog = $this->logManager->getLogEntry($logId, ['request_body', 'request_body_md5', 'request_data', 'attempt', 'meta']);
        $compiledBody = $existingLog['request_body'] ?? null;

        if ($compiledBody === null || strlen($compiledBody) === 0) {
            // Safety net: use raw request_data as-is.
            $compiledBody = $existingLog['request_data'] ?? '';
        }

        // Instance headers are authoritative — no disk template fallback.
        $instanceHeaders = json_decode($instance['headers'] ?? '{}', true) ?: [];

        // Resolve URL from instance config
        $url = $instance['endpoint'] ?? '';
        $method = strtoupper($instance['method'] ?? 'POST');

        // Compile headers and execute triggers (signatures, body modification, fire conditions)
        try {
            $triggerResult = $this->compiler->executeTriggers(
                $instanceHeaders,
                $compiledBody,
                $payload,
                $instance['id'],
                (string) $logId,
                $url
            );
        } catch (\Throwable $e) {
            return $this->handleTriggerFailure($logId, $instance, $existingLog, 'Webhook compilation failed executing triggers: ' . $e->getMessage());
        }

        // ── Trigger exception (soft failure, apply threw) → mark attempt as failed ──
        if ($triggerResult->error !== null) {
            return $this->handleTriggerFailure($logId, $instance, $existingLog, $triggerResult->error);
        }

        $resolvedHeaders = $triggerResult->headers;
        $finalBody = $triggerResult->body ?? $compiledBody;
        $fireBypass = $triggerResult->bypass;
        $fireReason = $triggerResult->fireReason;
        $finalUrl = $triggerResult->url ?? $url;

        // Update the log entry URL and/or body if triggers modified them (e.g., :dynamicUrl, :payloadAsQuery).
        // Both are batched into a single DB call so there's no wasted round-trip.
        if ($finalUrl !== $url || ($finalBody !== null && $finalBody !== $compiledBody)) {
            $this->logManager->updateLogEntry(
                $logId,
                requestUrl: $finalUrl !== $url ? $finalUrl : null,
                requestBody: $finalBody !== null && $finalBody !== $compiledBody ? $finalBody : null,
            );
        }

        // Delegate HTTP dispatch — Sender expects fully-compiled request.
        return $this->sender->deliverOnce(
            $logId,
            $instance,
            $finalUrl,
            $method,
            $resolvedHeaders,
            $finalBody,
            $fireBypass,
            $fireReason
        );
    }

    /**
     * Handle trigger compilation/execution failure.
     *
     * If current attempt is below max, schedules a retry instead of
     * marking the delivery permanently failed.
     *
     * @param int    $logId         Log entry ID
     * @param array  $instance      Instance data
     * @param array  $existingLog   Existing log entry (attempt, meta)
     * @param string $error         Error message
     * @return array Delivery result
     */
    private function handleTriggerFailure(int $logId, array $instance, array $existingLog, string $error): array
    {
        $maxAttempts = (int)($instance['max_retries'] ?? 3) + 1;
        $currentAttempt = (int)($existingLog['attempt'] ?? 0) + 1;
        $meta = $existingLog['meta'] ?? [];

        // Append trigger error to attempt meta
        $attemptMeta = [
            'attempt' => $currentAttempt,
            'error' => $error,
            'timestamp' => date('Y-m-d H:i:s'),
        ];
        if (is_string($meta) && strlen($meta) > 0) {
            $decoded = json_decode($meta, true);
            if (is_array($decoded)) {
                $attemptMeta['previous_attempts'] = $decoded;
            }
        } elseif (is_array($meta)) {
            $attemptMeta['previous_attempts'] = $meta;
        }

        if ($currentAttempt < $maxAttempts) {
            // Schedule retry — don't permanently fail yet
            $this->logManager->scheduleRetry(
                logId: $logId,
                responseStatus: null,
                responseBody: null,
                attempt: $currentAttempt,
                maxAttempts: $maxAttempts,
                retryAfter: 30,
                meta: [$attemptMeta],
                error: $error
            );
            $this->logger->warning('Webhook trigger failure — scheduled for retry', [
                'log_id' => $logId,
                'instance_id' => $instance['id'],
                'trigger_error' => $error,
                'attempt' => $currentAttempt,
                'max_attempts' => $maxAttempts,
            ]);
        } else {
            // All retries exhausted — mark permanently failed
            $this->logManager->updateLogEntry(
                $logId,
                responseStatus: null,
                responseBody: null,
                attemptCount: $currentAttempt,
                maxAttempts: $maxAttempts,
                success: false,
                error: $error,
                meta: [$attemptMeta]
            );

            $this->logger->error('Webhook trigger failure — all retries exhausted', [
                'log_id' => $logId,
                'instance_id' => $instance['id'],
                'trigger_error' => $error,
                'attempt' => $currentAttempt,
                'max_attempts' => $maxAttempts,
            ]);
        }

        return [
            'instance_id' => $instance['id'],
            'success' => false,
            'status' => null,
            'attempt' => $currentAttempt,
            'max_attempts' => $maxAttempts,
            'error' => $error,
            'trigger_error' => true,
        ];
    }

    /**
     * Simulate a full webhook delivery without touching the database.
     *
     * Returns a pseudo log-entry matching the real log-viewer contract so
     * the frontend can display it verbatim. Useful for template preview.
     *
     * @param array  $instance     Instance row (id, provider_key, endpoint, method, headers, max_retries, retry_backoff_ms, active, name, event_id)
     * @param array  $templateRow  Template row (payload_template), or [] when not found
     * @param array  $payload      Notification payload (control objects, arrays, scalars)
     * @return array               Pseudo log entry
     */
    public function simulateDelivery(array $instance, array $templateRow, array $payload): array
    {
        // Instance data is authoritative — same pipeline as production, no disk template.
        $mergedConfig = $this->compiler->mergeConfig($instance, $templateRow);

        // Compile body (staging, idempotent)
        $rawPayload = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        $compiledBody = $this->compiler->resolveBody($mergedConfig['payload_template'] ?? null, $payload, $rawPayload);

        // Compile headers and execute triggers (signatures, body modification, fire conditions)
        $instanceHeaders = json_decode($instance['headers'] ?? '{}', true) ?: [];
        $url = $instance['endpoint'] ?? '';

        $triggerResult = $this->compiler->executeTriggers(
            $instanceHeaders,
            $compiledBody,
            $payload,
            $instance['id'],
            null, // no real log ID
            $url
        );

        $resolvedHeaders = $triggerResult->headers;
        $finalBody = $triggerResult->body ?? $compiledBody;
        $fireBypass = $triggerResult->bypass;
        $fireReason = $triggerResult->fireReason;
        $finalUrl = $triggerResult->url ?? $url;

        // 6. Build pseudo log entry matching the real DB schema
        $maxAttempts = (int) ($instance['max_retries'] ?? 3) + 1;
        $now = date('Y-m-d H:i:s');

        return [
            'id'              => null,
            'event_id'        => $instance['event_id'] ?? 0,
            'instance_id'     => $instance['id'] ?? 0,
            'instance_name'   => $instance['name'] ?? '',
            'context_code'    => $instance['_context'] ?? '',
            'template_name'   => $instance['_template'] ?? '',
            'event_type'      => $instance['_template'] ?? '',
            'request_url'     => $finalUrl,
            'request_method'  => strtoupper($instance['method'] ?? 'POST'),
            'request_headers' => json_encode($this->logManager->maskSecretHeadersArray($resolvedHeaders)),
            'request_body'    => $finalBody,
            'request_body_md5' => md5($finalBody),
            'request_data'    => $rawPayload,
            'request_data_md5' => md5($rawPayload),
            'response_status' => $fireBypass ? 299 : 200,
            'response_body'   => $fireBypass
                ? json_encode(['bypassed' => true, 'reason' => $fireReason], JSON_UNESCAPED_UNICODE)
                : json_encode(['simulated' => true], JSON_UNESCAPED_UNICODE),
            'attempt'         => 1,
            'max_attempts'    => $maxAttempts,
            'pending'         => 0,
            'success'         => $fireBypass ? null : 1,
            'error'           => null,
            'queued_time'     => null,
            'date_created'    => $now,
            'meta'            => json_encode([
                'delivery_mode' => 'simulated',
                'fire_bypassed' => $fireBypass,
                'fire_reason'   => $fireReason,
                'provider_key'  => $instance['provider_key'] ?? 'Generic',
            ], JSON_UNESCAPED_UNICODE),
        ];
    }

    /**
     * Compile a template string with [[tags]] substitution.
     *
     * @param string $template            Template string
     * @param array  $templateData        Data array for substitution
     * @param bool   $safeJson            JSON-escape string values inside JSON literals
     * @param bool   $renderMissingVariables  Render missing vars as [[?path]]
     * @return string Rendered template
     */
    public function compileTemplate(string $template, array $templateData, bool $safeJson = false, bool $renderMissingVariables = false): string
    {
        return $this->compiler->compileTemplate($template, $templateData, $safeJson, $renderMissingVariables);
    }

    /**
     * Resolve a template for delivery: database template, falling back to disk.
     * Public for use by the queue worker.
     */
    public function resolveTemplateForDelivery(string $context, string $name, int $instanceId): ?array
    {
        // Composite primary key lookup — keys must match model PrimaryDefs
        $templateData = $this->template->GetByID(
            [
                'instance_id' => $instanceId,
                'context_code' => $context,
                'name' => $name,
            ],
            ['instance_id', 'name', 'active', 'payload_template', 'description']
        );

        if ($templateData && ($templateData['active'] ?? false)) {
            $this->logger->debug('Template found in database', [
                'instance_id' => $instanceId,
                'context' => $context,
                'name' => $name,
                'payload_template_exists' => !empty($templateData['payload_template']),
            ]);
            return $templateData;
        }

        return null;
    }

    /**
     * Resolve webhook instances to deliver to.
     *
     * Filters by event_id (SQL), active status, and context_code matching.
     */
    private function resolveInstances(?int $instanceId, string $contextCode, int $eventId): array
    {
        if ($instanceId !== null) {
            $instance = $this->instance->GetByID($instanceId, ['id', 'event_id', 'name', 'provider_key', 'endpoint', 'method', 'headers', 'event_filter', 'max_retries', 'retry_backoff_ms', 'queue', 'active']);
            return $instance ? [$instance] : [];
        }

        // Search active instances for this event, filtered by context_code
        $instances = $this->instance->Search(
            ['id', 'event_id', 'name', 'provider_key', 'endpoint', 'method', 'headers', 'event_filter', 'max_retries', 'retry_backoff_ms', 'queue', 'active'],
            [
                new SearchTerm('event_id', $eventId),
                new SearchTerm('active', 1),
            ],
            limit: -1
        );

        if (!$instances) {
            return [];
        }

        // Filter by context_code match: empty event_filter means all contexts
        $logger = $this->logger;
        return array_filter($instances, function ($inst) use ($contextCode, $logger) {
            $filter = $inst['event_filter'] ?? null;
            if (empty($filter) || $filter === '[]' || $filter === '') {
                return true; // No filter = all contexts
            }
            $filterArray = json_decode($filter, true);
            if (!is_array($filterArray)) {
                $logger->warning('Invalid event_filter JSON — delivering to all contexts', [
                    'instance_id' => $inst['id'] ?? null,
                    'filter' => substr($filter, 0, 200),
                ]);
                return true; // Invalid filter = deliver to all
            }
            return in_array($contextCode, $filterArray, true);
        });
    }

    /**
     * Deliver to a single instance with retry logic.
     * For queued providers, logs the raw payload and returns.
     * For direct providers, delegates to deliverOnce().
     */
    private function deliverToInstance(
        array $instance,
        string $context,
        string $templateName,
        array $payload,
        array $resolvedTemplate,
        bool $forceQueued = false
    ): array {
        // Instance data is authoritative — no disk template fallback.
        $providerKey = $instance['provider_key'];
        $mergedConfig = $this->compiler->mergeConfig($instance, $resolvedTemplate);

        $isQueued = $mergedConfig['queue'] ?? false;
        $this->logger->debug('Deliver to instance', [
            'instance_id' => $instance['id'],
            'provider_key' => $providerKey,
            'context' => $context,
            'template' => $templateName,
            'endpoint' => $instance['endpoint'],
            'method' => strtoupper($instance['method'] ?? 'POST'),
            'is_queued' => $isQueued,
            'force_queued' => $forceQueued,
            'merged_config' => [
                'payload_template_exists' => !empty($mergedConfig['payload_template']),
                'headers_count' => count($mergedConfig['headers'] ?? []),
                'method' => $mergedConfig['method'] ?? null,
                'queue' => $isQueued,
            ],
        ]);

        // Compile body at staging — idempotent, deterministic.
        // Stored in request_body so all paths (direct, queue, retry) share the same body.
        $rawPayload = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        $compiledBody = $this->compiler->resolveBody($mergedConfig['payload_template'] ?? null, $payload, $rawPayload);

        $maxAttempts = (int)($instance['max_retries'] ?? 3) + 1;

        // Effective queue decision: provider's queue flag OR forced by dispatch timing guard
        $effectiveQueue = $isQueued || $forceQueued;

        // Create log entry — body is pre-compiled here so deliverOnce only handles
        // non-idempotent work (timestamps, signatures, retries).
        $logId = $this->logManager->createLogEntry(
            $instance, $context, $templateName, $rawPayload, $compiledBody, $effectiveQueue
        );

        $this->logger->debug('Log entry created', [
            'log_id' => $logId,
            'instance_id' => $instance['id'],
            'is_queued' => $isQueued,
        ]);

        // Queue mode: skip HTTP delivery, let the worker compile and dispatch
        if ($effectiveQueue) {
            $reason = $forceQueued ? 'dispatch timing guard exceeded' : 'provider is queued';
            $this->logger->info('Webhook queued', [
                'instance_id' => $instance['id'],
                'context' => $context,
                'template' => $templateName,
                'log_id' => $logId,
                'reason' => $reason,
            ]);
            return [
                'instance_id' => $instance['id'],
                'success' => null,
                'status' => null,
                'attempt' => 0,
                'max_attempts' => $maxAttempts,
                'error' => null,
                'queued' => true,
            ];
        }

        // Direct mode: delegate to self-contained deliverOnce which builds headers,
        // resolves triggers, and dispatches via Sender.
        return $this->deliverOnce(
            $logId,
            $instance,
            $payload
        );
    }

    /**
     * Core delivery: resolve instances, dispatch to each.
     */
    private function doDeliver(string $context, string $template, array $payload, ?int $instanceId): array
    {
        // Resolve instances first (concrete targets)
        $eventId = $payload['event_id'] ?? $this->currentUser->GetEventId();

        // Ensure there is event info in the payload at a minimum
        // (class-level cache avoids re-fetching within a single delivery batch)
        if (!array_key_exists($eventId, $this->eventCache)) {
            $this->eventCache[$eventId] = $this->eventinfo->GetByID($eventId, []);
        }
        $payload = array_merge($payload, ['event' => $this->eventCache[$eventId]]);
        $this->logger->debug('Webhook deliver start', [
            'context' => $context,
            'template' => $template,
            'instanceId' => $instanceId,
            'event_id' => $eventId,
            'payload_keys' => array_keys($payload),
        ]);

        $instances = $this->resolveInstances($instanceId, $context, $eventId);

        $this->logger->debug('Webhook resolveInstances', [
            'context' => $context,
            'template' => $template,
            'event_id' => $eventId,
            'found_instances' => count($instances),
            'instance_ids' => array_map(fn($i) => $i['id'], $instances),
            'instance_provider_keys' => array_map(fn($i) => $i['provider_key'], $instances),
        ]);

        if (empty($instances)) {
            $this->logger->info("No webhook instances to deliver to", [
                'context' => $context,
                'template' => $template,
                'instanceId' => $instanceId,
                'event_id' => $eventId,
            ]);
            return [];
        }

        // Timing guard: push remaining instances to async queue if direct
        // dispatch exceeds a reasonable wall-clock threshold.
        $dispatchStart = microtime(true);
        $dispatchThresholdMs = 3000; // 3s soft limit
        $forceQueued = false;
        $requestDurations = []; // [instance_id => duration_ms]

        $results = [];
        foreach ($instances as $inst) {
            $instId = $inst['id'];

            // Each instance has its own template (provider-specific format)
            $resolvedTemplate = $this->resolveTemplateForDelivery($context, $template, $instId);
            if (!$resolvedTemplate) {
                $this->logger->debug('Template not found for instance, skipping', [
                    'instance_id' => $instId,
                    'provider_key' => $inst['provider_key'],
                    'context' => $context,
                    'template' => $template,
                ]);
                continue;
            }

            $this->logger->debug('Template resolved for instance', [
                'instance_id' => $instId,
                'provider_key' => $inst['provider_key'],
                'context' => $context,
                'template' => $template,
                'db_payload_template' => $resolvedTemplate['payload_template'] ?? null,
            ]);

            $instStart = microtime(true);
            $results[$instId] = $this->deliverToInstance($inst, $context, $template, $payload, $resolvedTemplate, $forceQueued);
            $requestDuration = round((microtime(true) - $instStart) * 1000, 2);
            $requestDurations[$instId] = $requestDuration;

            // Check if we've exceeded the dispatch threshold
            $elapsed = round((microtime(true) - $dispatchStart) * 1000, 2);
            if (!$forceQueued && $elapsed > $dispatchThresholdMs) {
                $forceQueued = true;
                $this->logger->warning('Webhook dispatch time exceeded threshold — pushing remaining to queue', [
                    'elapsed_ms' => $elapsed,
                    'threshold_ms' => $dispatchThresholdMs,
                    'processed_so_far' => count($results),
                    'slowest_requests' => array_slice(
                        array_filter($requestDurations, fn($d) => $d > 100),
                        -2,
                        2,
                        true
                    ),
                ]);
            }
        }

        $this->logger->debug('Webhook deliver complete', [
            'context' => $context,
            'template' => $template,
            'results' => $results,
        ]);

        return $results;
    }

    /**
     * List available provider templates from disk.
     *
     * @return array Array of ['key' => string, 'queue' => bool, 'default_payload_template' => mixed]
     */
    public function listProviders(): array
    {
        $providers = [];
        if (!is_dir($this->templateDir)) {
            return $providers;
        }

        foreach (glob($this->templateDir . '*.json') as $file) {
            $content = file_get_contents($file);
            $data = json_decode($content, true);
            if ($data && isset($data['key'])) {
                $providerKey = $data['key'];
                // Scan for provider-specific disk templates: Webhook/{provider}/{context}-{name}.json
                $providerDir = $this->templateDir . "{$providerKey}/";
                $templates = [];
                if (is_dir($providerDir)) {
                    foreach (glob($providerDir . '*.json') as $templateFile) {
                        $basename = basename($templateFile, '.json');
                        // Filename format: {context}-{name}.json
                        $dashPos = strpos($basename, '-');
                        if ($dashPos !== false) {
                            $ctx = substr($basename, 0, $dashPos);
                            $tplName = substr($basename, $dashPos + 1);
                            $templates[] = ['context_code' => $ctx, 'name' => $tplName];
                        }
                    }
                }
                $headers = $data['headers'] ?? new \stdClass();
                if (is_array($headers)) {
                    $headers = (object) $headers;
                }
                $providers[] = [
                    'key' => $providerKey,
                    'description' => $data['description'] ?? '',
                    'endpoint' => $data['endpoint'] ?? '',
                    'method' => $data['method'] ?? 'POST',
                    'headers' => $headers,
                    'queue' => $data['queue'] ?? false,
                    'default_payload_template' => $data['default_payload_template'] ?? null,
                    'payload_documentation' => $data['payload_documentation'] ?? null,
                    'payload_webtool' => $data['payload_webtool'] ?? null,
                    'templates' => $templates,
                ];
            }
        }

        return $providers;
    }

    /**
     * Load a provider-specific disk template (Webhook/{provider}/{context}-{name}.json).
     *
     * Used for auto-fill when creating a new template — returns the provider-formatted
     * payload template (Slack blocks, Discord embeds, etc.).
     *
     * @param string $providerKey The provider key (Slack, Discord, Generic)
     * @param string $context The context code (A, S, B, etc.)
     * @param string $name The template name
     * @return array|null The template data or null if not found
     */
    public function loadProviderDiskTemplate(string $providerKey, string $context, string $name): ?array
    {
        // Defense-in-depth: prevent path traversal
        if (preg_match('/[\\\\\/]/', $providerKey) || preg_match('/[\\\\\/]/', $context) || preg_match('/[\\\\\/]/', $name)) {
            return null;
        }
        $file = $this->templateDir . "{$providerKey}/{$context}-{$name}.json";
        $raw = @file_get_contents($file);
        if ($raw === false) {
            return null;
        }
        $data = json_decode($raw, true);
        return $data ?: null;
    }

    /**
     * Load a disk-based template (WebhookContext/ directory).
     *
     * @param string $context The context code (A, S, B, etc.)
     * @param string $name The template name
     * @return array|null The template data or null if not found
     */
    public function loadDiskTemplate(string $context, string $name): ?array
    {
        // Defense-in-depth: prevent path traversal
        if (preg_match('/[\\\\\/]/', $context) || preg_match('/[\\\\\/]/', $name)) {
            return null;
        }
        $file = $this->webhookContextDir . "{$context}-{$name}.json";
        $raw = @file_get_contents($file);
        if ($raw === false) {
            return null;
        }
        $data = json_decode($raw, true);
        return $data ?: null;
    }
}
