<?php

namespace CM3_Lib\util\Webhook;

use Psr\Log\LoggerInterface;

/**
 * Consolidates all webhook request compilation logic.
 *
 * Handles template rendering, body resolution, config merging, header
 * building with trigger execution, and cryptographic signing.
 */
class Compiler
{
    public function __construct(
        private Triggers $triggers,
        private LoggerInterface $logger
    ) {
    }

    /**
     * Compile a template string with [[tags]] substitution.
     *
     * Tokenizes on [[ tags ]] only. Supports:
     * - [[variable]] — field substitution via dot-notation
     * - [[if path]] ... [[else]] ... [[end]] — conditional
     * - [[for path]] ... [[else]] ... [[end]] — iteration
     *
     * @param string $template        Template string
     * @param array  $templateData    Data array for substitution
     * @param bool   $safeJson        JSON-escape string values inside JSON literals
     * @param bool   $renderMissingVariables   Render missing vars as [[?path]]
     * @return string                 Rendered template
     */
    public function compileTemplate(string $template, array $templateData, bool $safeJson = false, bool $renderMissingVariables = false): string
    {
        $tagRegex = '/(\[\[[\s\S]*?\]\])/';
        $parts = preg_split($tagRegex, $template, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$template];

        $state = new \stdClass();
        $state->index = 0;
        $state->parts = $parts;

        $swallowBlock = function () use ($state) {
            $depth = 1;
            while ($state->index < \count($state->parts) && $depth > 0) {
                $p = $state->parts[$state->index++];
                if (strpos($p, '[[') === 0) {
                    $tag = trim(substr($p, 2, -2));
                    if (strpos($tag, 'for ') === 0 || strpos($tag, 'if ') === 0) {
                        $depth++;
                    }
                    if ($tag === 'end') {
                        $depth--;
                    }
                }
            }
        };

        $parseBlock = function ($context) use (&$parseBlock, $state, $swallowBlock, $safeJson, $renderMissingVariables) {
            $result = '';

            while ($state->index < \count($state->parts)) {
                $part = $state->parts[$state->index++];

                // Normal text fragments
                if (strpos($part, '[[') !== 0) {
                    $result .= $part;
                    continue;
                }

                $innerContent = trim(substr($part, 2, -2));

                // Structural closing
                if ($innerContent === 'end') {
                    return $result;
                }

                // Else branch
                if ($innerContent === 'else') {
                    $swallowBlock();
                    return $result;
                }

                // Conditional: [[if path]]
                if (strpos($innerContent, 'if ') === 0) {
                    $path = trim(substr($innerContent, 3));
                    $value = $this->resolvePath($context, $path);

                    if ($value === null) {
                        if ($renderMissingVariables) {
                            $result .= "[[?{$path}]]";
                        }
                        $swallowBlock();
                        continue;
                    }

                    if ($value) {
                        $result .= $parseBlock($context);
                    } else {
                        $depth = 1;
                        $foundElse = false;
                        while ($state->index < \count($state->parts) && $depth > 0) {
                            $p = $state->parts[$state->index++];
                            if (strpos($p, '[[') === 0) {
                                $tag = trim(substr($p, 2, -2));
                                if (strpos($tag, 'for ') === 0 || strpos($tag, 'if ') === 0) {
                                    $depth++;
                                }
                                if ($tag === 'end') {
                                    $depth--;
                                }
                                if ($tag === 'else' && $depth === 1) {
                                    $foundElse = true;
                                    break;
                                }
                            }
                        }
                        if ($foundElse) {
                            $result .= $parseBlock($context);
                        }
                    }
                    continue;
                }

                // Iteration: [[for path]]
                if (strpos($innerContent, 'for ') === 0) {
                    $path = trim(substr($innerContent, 4));
                    $list = $this->resolvePath($context, $path);

                    if ($list === null) {
                        if ($renderMissingVariables) {
                            $result .= "[[?{$path}]]";
                        }
                        $swallowBlock();
                        continue;
                    }

                    $loopBodyStartIndex = $state->index;

                    if (is_array($list) && count($list) > 0) {
                        foreach ($list as $item) {
                            $state->index = $loopBodyStartIndex;
                            $scopedContext = (is_array($item) || is_object($item)) ? (array) $item : ['value' => $item];
                            $result .= $parseBlock($scopedContext);
                        }

                        $state->index = $loopBodyStartIndex;
                        $swallowBlock();
                    } else {
                        $depth = 1;
                        $foundElse = false;
                        while ($state->index < count($state->parts) && $depth > 0) {
                            $p = $state->parts[$state->index++];
                            if (strpos($p, '[[') === 0) {
                                $tag = trim(substr($p, 2, -2));
                                if (strpos($tag, 'for ') === 0 || strpos($tag, 'if ') === 0) {
                                    $depth++;
                                }
                                if ($tag === 'end') {
                                    $depth--;
                                }
                                if ($tag === 'else' && $depth === 1) {
                                    $foundElse = true;
                                    break;
                                }
                            }
                        }
                        if ($foundElse) {
                            $result .= $parseBlock($context);
                        }
                    }
                    continue;
                }

                // Standalone variable: [[variable]]
                $value = $this->resolvePath($context, $innerContent);
                if ($value === null) {
                    if ($renderMissingVariables) {
                        $result .= "[[?{$innerContent}]]";
                    }
                } else {
                    $result .= $this->formatValue($value, $safeJson, $result);
                }
            }

            return $result;
        };

        return $parseBlock($templateData);
    }

    /**
     * Resolve the body to store in the log entry.
     *
     * Compiles the payload against the template if provided; falls back
     * to the raw JSON payload. Always returns a string.
     *
     * @param string|null $payloadTemplate  Template string
     * @param array $payload                Notification payload
     * @param string $rawPayload            Raw JSON-encoded payload
     * @return string                       Compiled body
     */
    public function resolveBody(?string $payloadTemplate, array $payload, string $rawPayload): string
    {
        if ($payloadTemplate !== null && $payloadTemplate !== '') {
            $compiled = $this->compileTemplate($payloadTemplate, $payload, safeJson: true);
            if ($compiled !== null && $compiled !== '') {
                return $compiled;
            }
        }
        return $rawPayload;
    }

    /**
     * Merge instance and template configuration.
     *
     * Instance data is authoritative — no disk provider template fallback.
     * Template-level overrides (per-context per-template) take priority.
     *
     * @param array $instance  Instance row
     * @param array $template  Template row (may be empty)
     * @return array Merged config with payload_template, headers, method, queue
     */
    public function mergeConfig(array $instance, array $template): array
    {
        $config = [
            'payload_template' => $instance['payload_template'] ?? null,
            'headers' => json_decode($instance['headers'] ?? '{}', true) ?: [],
            'method' => strtoupper($instance['method'] ?? 'POST'),
            'queue' => !empty($instance['queue']),
        ];

        // Template-level overrides
        if (!empty($template['payload_template'])) {
            $config['payload_template'] = $template['payload_template'];
        }

        return $config;
    }

    /**
     * Build HTTP headers, apply triggers, and resolve the request.
     *
     * Processing order:
     *  1. Resolve @-prefixed headers (template substitution, @ stripped from key)
     *  2. Execute :control directives in priority order via trigger system
     *     (e.g. :payloadAsQuery → :fireCondition → :sign)
     *  3. Attach Content-Type / User-Agent defaults
     *
     * @param array $instanceHeaders  Instance headers (JSON-decoded array)
     * @param string $body            Pre-compiled request body
     * @param array $rawPayload       Raw notification payload
     * @param int $instanceId         Webhook instance ID
     * @param string|null $logId      Log entry ID (null during simulation)
     * @param string|null $url        Target URL
     * @return TriggerResult          Final headers, body, bypass info, URL
     */
    public function executeTriggers(
        array $instanceHeaders,
        string $body,
        array $rawPayload,
        int $instanceId,
        ?string $logId,
        ?string $url
    ): TriggerResult {
        // ── 1. Resolve @-prefixed headers (template substitution) ──────────
        $resolvedHeaders = [];
        foreach ($instanceHeaders as $key => $value) {
            // Skip control directives entirely (never sent as raw headers)
            if (str_starts_with($key, ':')) {
                continue;
            }

            if (str_starts_with($key, '@')) {
                $headerName = substr($key, 1);
                if (is_string($value)) {
                    $headerValue = $this->compileTemplate($value, $rawPayload, safeJson: true);
                } else {
                    $headerValue = $value;
                }
                if ($headerValue === '') {
                    continue;
                }
                $resolvedHeaders[$headerName] = $headerValue;
            } else {
                // Static header — sent as-is
                $resolvedHeaders[$key] = $value;
            }
        }

        // Build config array for trigger processing
        $triggerConfig = ['headers' => $resolvedHeaders];

        // ── 2. Execute :control directives via trigger system ──────────────
        // Each trigger is invoked in priority order; its result is merged
        // back into the shared state.
        // Start with all requested :directives so any that remain are flagged.
        $unhandledTriggers = [];
        foreach (array_keys($instanceHeaders) as $key) {
            if (str_starts_with($key, ':')) {
                $unhandledTriggers[] = substr($key, 1);
            }
        }

        foreach ($this->triggers->getAvailableTriggerNames() as $triggerName) {
            $directiveKey = ':' . $triggerName;

            if (!array_key_exists($directiveKey, $instanceHeaders)) {
                continue;
            }

            // Inject the directive value into config so the trigger can read its own config
            $triggerConfig['triggerConfig'] = $instanceHeaders[$directiveKey];

            $trigger = null;
            try {
                $trigger = $this->triggers->getTrigger($triggerName);
            } catch (\Throwable $e) {
                $this->logger->warning('Trigger instantiation failed, skipping', [
                    'triggerName' => $triggerName,
                    'error' => $e->getMessage(),
                ]);
                // Don't remove — instantiation failed, so it remains unhandled
                continue;
            }

            try {
                $result = $trigger->apply(
                    $triggerConfig,
                    $body,
                    $rawPayload,
                    $instanceId,
                    $logId,
                    $url
                );
            } catch (\Throwable $e) {
                $this->logger->error('Trigger threw exception', [
                    'triggerName' => $triggerName,
                    'instance_id' => $instanceId,
                    'log_id' => $logId,
                    'error' => $e->getMessage(),
                    'trace' => $e->getTraceAsString(),
                ]);
                // Exception aborts the loop — unhandledTriggers will contain this name
                return new TriggerResult(
                    headers: $resolvedHeaders,
                    body: $body,
                    error: 'Trigger ' . $triggerName . ' failed: ' . $e->getMessage()
                );
            }

            // Successfully handled — mark as handled
            $unhandledTriggers = array_filter($unhandledTriggers, fn(string $name): bool => $name !== $triggerName);

            // Log structured scalar fields from the trigger result
            $logData = [
                'triggerName' => $triggerName,
                'bypass' => $result->bypass,
                'fireReason' => $result->fireReason,
                'bodyChanged' => $result->body !== null,
                'urlChanged' => $result->url !== null,
            ];
            if (!empty($result->queryParams)) {
                $logData['queryParams'] = $result->queryParams;
            }

            $this->logger->debug('Processing Trigger Concluded', $logData);

            // Merge result back into shared state
            $resolvedHeaders = $result->headers;
            $triggerConfig['headers'] = $resolvedHeaders;

            // Propagate trigger-modified URLs for subsequent triggers
            if ($result->url !== null) {
                $url = $result->url;
            }

            // Body may have been modified (e.g., :payloadAsQuery extracts props)
            if ($result->body !== null) {
                $body = $result->body;
            }

            // Fire condition bypass
            if ($result->bypass) {
                return new TriggerResult(
                    headers: $resolvedHeaders,
                    body: $result->body,
                    bypass: true,
                    fireReason: $result->fireReason,
                    url: $result->url,
                    queryParams: $result->queryParams
                );
            }

            // Accumulate query params — normalize mixed formats
            if (!empty($result->queryParams)) {
                foreach ($result->queryParams as $param) {
                    if (is_string($param) && str_contains($param, '=')) {
                        // Pre-formatted 'key=value' string
                        if (!isset($triggerConfig['_queryParams'])) {
                            $triggerConfig['_queryParams'] = [];
                        }
                        $triggerConfig['_queryParams'][] = $param;
                    } elseif (is_array($param)) {
                        // Associative ['key' => 'value'] pairs
                        foreach ($param as $key => $val) {
                            if (!isset($triggerConfig['_queryParams'])) {
                                $triggerConfig['_queryParams'] = [];
                            }
                            $triggerConfig['_queryParams'][] = http_build_query([$key => $val], '', '&', PHP_QUERY_RFC3986);
                        }
                    }
                }
            }
        }

        if (!empty($unhandledTriggers)) {
            $this->logger->warning('Webhook has :control directives that were not handled', [
                'unhandled_triggers' => $unhandledTriggers,
                'instance_id' => $instanceId,
            ]);
        }

        // ── 3. Apply Content-Type and User-Agent defaults ──────────────────
        if (empty($this->lookupHeader($resolvedHeaders, 'Content-Type'))) {
            $resolvedHeaders['Content-Type'] = 'application/json';
        }
        if (empty($this->lookupHeader($resolvedHeaders, 'User-Agent'))) {
            $resolvedHeaders['User-Agent'] = 'CONcrescent/3.0';
        }

        // Build query string URL if any trigger produced params
        $finalUrl = $url;
        if (isset($triggerConfig['_queryParams']) && !empty($triggerConfig['_queryParams']) && $finalUrl !== null) {
            // Separate pre-formatted 'key=value' strings from key-value pairs
            $kvParams = [];
            foreach ($triggerConfig['_queryParams'] as $param) {
                if (is_string($param) && str_contains($param, '=')) {
                    parse_str($param, $parsed);
                    $kvParams = array_merge($kvParams, $parsed);
                }
            }
            // Use http_build_query for proper encoding
            $queryString = http_build_query($kvParams, '', '&', PHP_QUERY_RFC3986);
            if ($queryString !== '') {
                $separator = strpos($finalUrl, '?') !== false ? '&' : '?';
                $finalUrl .= $separator . $queryString;
            }
        }

        return new TriggerResult(
            headers: $resolvedHeaders,
            body: $body,
            bypass: false,
            fireReason: null,
            url: $finalUrl
        );
    }

    /**
     * Get a value from a nested array by dot-separated path.
     *
     * Supports fallback syntax: "path || 'default'".
     *
     * @param array $input  Source array
     * @param string $path   Dot-separated path (e.g. "user.name.first")
     * @return mixed         Typed value or null / fallback
     */
    public function resolvePath(array $input, string $path): mixed
    {
        $fallbackValue = null;

        // Handle fallback: "path || 'fallback'"
        if (strpos($path, '||') !== false) {
            $segments = explode('||', $path, 2);
            $path = trim($segments[0]);
            $fallbackValue = trim($segments[1], "\"'");
        }

        $current = $input;
        $parts = explode('.', $path);

        foreach ($parts as $key) {
            if (is_array($current) && array_key_exists($key, $current)) {
                $current = $current[$key];
            } else {
                return $fallbackValue;
            }
        }

        return $current;
    }

    /**
     * Look up a header value by name (case-insensitive).
     *
     * @param array $headers  Header map
     * @param string $name     Header name to look up
     * @return string          Header value (empty string if not found)
     */
    public function lookupHeader(array $headers, string $name): string
    {
        $lower = strtolower($name);
        foreach ($headers as $key => $value) {
            if (strtolower($key) === $lower) {
                return (string) $value;
            }
        }
        return '';
    }

    /**
     * Format a resolved template value for output.
     *
     * @param mixed $value      Resolved value
     * @param bool  $safeJson   JSON-escape strings inside JSON literals
     * @param string $result     Accumulated template output (for quote detection)
     * @return string            Formatted value
     */
    public function formatValue(mixed $value, bool $safeJson, string $result): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        // Arrays/objects must always be encoded
        if (is_array($value) || is_object($value)) {
            return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        if ($safeJson) {
            $insideQuote = $this->isInsideQuote($result);

            // Inside a JSON string literal — escape and strip outer quotes
            if ($insideQuote && is_string($value)) {
                return substr(json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 1, -1);
            }

            // Not inside quotes — serialize booleans/numbers via json_encode
            // so false renders as `false` rather than empty string ""
            if (!$insideQuote && (is_bool($value) || is_int($value) || is_float($value))) {
                return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }

            // String outside quotes — pass through as-is
            if (is_string($value)) {
                return $value;
            }
        }

        return (string) $value;
    }

    /**
     * Count unescaped quotes to detect if content is inside a JSON string literal.
     */
    private function isInsideQuote(string $text): bool
    {
        $clean = str_replace('\\"', '', $text);
        return substr_count($clean, '"') % 2 === 1;
    }
}
