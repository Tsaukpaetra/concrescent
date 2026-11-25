<?php

namespace CM3_Lib\Action\Webhook\Log;

use CM3_Lib\util\CurrentUserInfo;
use CM3_Lib\models\webhook\log as WebhookLog;
use CM3_Lib\Responder\Responder;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Export a single webhook log entry as a HAR 1.2 archive.
 */
final class ExportHar
{
    public function __construct(
        private Responder $responder,
        private WebhookLog $log,
        private CurrentUserInfo $currentuserinfo
    ) {
    }

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response, array $params): ResponseInterface
    {
        $id = (int) $params['id'];
        $context_code = $params['context_code'] ?? null;
        $instance_id = $params['instance_id'] ?? null;
        $entry = $this->log->GetByID($id, $this->columns());

        if (
            !$entry
            || (int) $entry['event_id'] !== (int) $this->currentuserinfo->GetEventId()
            || ($context_code !== null && $context_code !== $entry['context_code'])
            || ($instance_id !== null && $instance_id !== (string)$entry['instance_id'])
        ) {
            return $this->responder
                ->withJson($response, ['error' => 'Log entry not found'])
                ->withStatus(404);
        }

        $har = $this->buildHar($entry);

        return $this->responder
            ->withJson($response, $har, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE, [
                'Content-Disposition' => 'attachment; filename="webhook-log-' . $id . '.har"',
            ]);
    }

    private function columns(): array
    {
        return [
            'id', 'event_id', 'instance_id', 'context_code', 'template_name', 'event_type',
            'request_url', 'request_method', 'request_headers', 'request_data',
            'request_body', 'request_body_md5',
            'response_status', 'response_body', 'attempt', 'max_attempts',
            'pending', 'success', 'error', 'queued_time', 'retry_after', 'date_created',
            'meta',
        ];
    }

    /**
     * Build HAR 1.2 log entries from a webhook log record.
     * Each attempt in meta becomes its own entry; the common request data lives
     * in the log columns so we don't repeat it.
     */
    private function buildHar(array $entry): array
    {
        $requestHeaders = $this->parseJson($entry['request_headers'] ?? '[]');
        $incomingData = $entry['request_data'] ?? '';
        $compiledBody = $entry['request_body'] ?? '';
        $responseBody = $entry['response_body'] ?? '';

        // Per-attempt entries from meta (timing, status, body, error).
        // Meta may be an array of attempt entries (new format) or a single
        // timing object (legacy). Detect and handle both.
        $metaRaw = $entry['meta'] ?? null;
        $attemptEntries = [];
        if ($metaRaw) {
            $decoded = json_decode($metaRaw, true);
            if (is_array($decoded)) {
                // Check if this is the new per-attempt format (first element has 'attempt' key).
                $firstVal = reset($decoded);
                if (is_array($firstVal) && isset($firstVal['attempt'])) {
                    $attemptEntries = $decoded;
                }
            }
        }


        // Build one HAR entry per attempt, or one default entry if no attempts.
        $harEntries = [];
        if (!empty($attemptEntries)) {
            foreach ($attemptEntries as $idx => $attempt) {
                $harEntry = $this->buildHarEntryFromAttempt(
                    $entry,
                    $requestHeaders,
                    $compiledBody,
                    $incomingData,
                    $attempt,
                    $idx
                );
                $harEntries[] = $harEntry;
            }
        } else {
            // Fallback: single entry from log columns. Something went wrong with the Meta so fudge it
            $createdTime = $entry['queued_time'] ?? $entry['date_created'] ?? date('c');
            $harEntries[] = [
                '_incomingData' => $incomingData,
                'startedDateTime' => $this->isoToHarDate($createdTime),
                'time' => 0,
                'request' => $this->buildHarRequest($entry, $requestHeaders, $compiledBody),
                'response' => $this->buildHarResponse($entry, $responseBody),
                'cache' => new \stdClass(),
                'timings' => $this->cleanTimings(['total' => 0]),
                '_connections' => '',
            ];
        }

        return [
            'log' => [
                'version' => '1.2',
                'creator' => [
                    'name' => 'ConCrescent 3.0 Webhook Log Export',
                    'version' => '3.0',
                ],
                'entries' => $harEntries,
            ],
        ];
    }

    /**
     * Build a single HAR entry for one attempt.
     */
    private function buildHarEntryFromAttempt(
        array $entry,
        array $requestHeaders,
        string $requestBody,
        string $incomingData,
        array $attempt,
        int $attemptIdx
    ): array {
        $createdTime = $entry['queued_time'] ?? $entry['date_created'] ?? date('c');

        // Determine response from attempt vs log column fallback.
        $responseBody = $attempt['body'] ?? $entry['response_body'] ?? '';
        $responseStatus = $attempt['status'] ?? $entry['response_status'] ?? 0;

        // Resolve response content type: prefer attempt-level content_type, fall back to sniffing.
        $responseMimeType = isset($attempt['content_type'])
            ? $this->normaliseMimeType($attempt['content_type'])
            : ($responseBody !== '' ? $this->sniffMimeType($responseBody) : 'application/json');

        return [
            '_incomingData' => $incomingData,
            'startedDateTime' => $this->isoToHarDate($createdTime),
            'time' => (isset($attempt['timing']['total']) ? $attempt['timing']['total'] : 0),
            'request' => $this->buildHarRequest($entry, $requestHeaders, $requestBody),
            'response' => $this->buildHarResponseFromAttempt($entry, $responseStatus, $responseBody, $responseMimeType),
            'cache' => new \stdClass(),
            'timings' => isset($attempt['timing']) ? $this->cleanTimings($attempt['timing']) : ['total' => 0],
            '_connections' => '',
            '_attempt' => $attemptIdx + 1,  // user-facing attempt number
        ];
    }

    /**
     * Build HAR response from attempt-specific data.
     */
    private function buildHarResponseFromAttempt(array $entry, int $status, string $body, string $mimeType): array
    {
        $responseHeaders = [];
        if ($status) {
            $responseHeaders[] = ['name' => 'Status', 'value' => $status . ' ' . $this->httpReason($status)];
        }

        return [
            'status'        => $status,
            'statusText'    => $this->httpReason($status),
            'httpVersion'   => 'HTTP/1.1',
            'headers'       => $responseHeaders,
            'cookies'       => [],
            'content'       => [
                'size'     => strlen($body),
                'mimeType' => $mimeType,
                'text'     => $body,
            ],
            'redirectURL'   => '',
            'headersSize'   => -1,
            'bodySize'      => strlen($body) + 50,
            '_compressed'   => 0,
        ];
    }

    /**
     * Build the HAR request object.
     */
    private function buildHarRequest(array $entry, array $requestHeaders, string $requestBody): array
    {
        $request = [
            'method'      => $entry['request_method'] ?? 'POST',
            'url'         => $entry['request_url'] ?? '',
            'httpVersion' => 'HTTP/1.1',
            'headers'     => array_map(fn($k, $v) => ['name' => $k, 'value' => $v], array_keys($requestHeaders), array_values($requestHeaders)),
            'queryString' => [],
            'cookies'     => [],
            'headersSize' => -1,
            'bodySize'    => strlen($requestBody),
        ];

        if ($requestBody !== '') {
            // Resolve request content type from headers, fall back to JSON.
            $requestMimeType = $this->resolveRequestMimeType($requestHeaders);
            $request['postData'] = [
                'mimeType' => $requestMimeType,
                'text'     => $requestBody,
                '_size'    => strlen($requestBody),
            ];
        }

        return $request;
    }

    /**
     * Build the HAR response object.
     */
    private function buildHarResponse(array $entry, string $responseBody): array
    {
        $responseHeaders = [];
        if ($entry['response_status']) {
            $responseHeaders[] = ['name' => 'Status', 'value' => ($entry['response_status'] ?? '') . ' ' . $this->httpReason($entry['response_status'])];
        }

        // Fallback when meta is absent: sniff from body content.
        $mimeType = $responseBody !== '' ? $this->sniffMimeType($responseBody) : 'application/json';

        return [
            'status'        => $entry['response_status'] ?? 0,
            'statusText'    => $this->httpReason($entry['response_status'] ?? 0),
            'httpVersion'   => 'HTTP/1.1',
            'headers'       => $responseHeaders,
            'cookies'       => [],
            'content'       => [
                'size'   => strlen($responseBody),
                'mimeType' => $mimeType,
                'text'   => $responseBody,
            ],
            'redirectURL'   => '',
            'headersSize'   => -1,
            'bodySize'      => strlen($responseBody) + 50,
            '_compressed'   => 0,
        ];
    }

    /**
     * HTTP reason phrase from status code.
     */
    private function httpReason(int $code): string
    {
        $reasons = [
            0 => 'No Response', 200 => 'OK', 201 => 'Created', 204 => 'No Content',
            400 => 'Bad Request', 401 => 'Unauthorized', 403 => 'Forbidden',
            404 => 'Not Found', 429 => 'Too Many Requests',
            500 => 'Internal Server Error', 502 => 'Bad Gateway', 503 => 'Service Unavailable',
        ];
        return $reasons[$code] ?? 'Unknown';
    }

    /**
     * Convert a PHP date string to HAR-compliant ISO date.
     */
    private function isoToHarDate(?string $date): string
    {
        if (!$date) {
            return date('c');
        }
        // Ensure it ends with +00:00 or Z for UTC
        try {
            $dt = new \DateTime($date);
            return $dt->format('c');
        } catch (\Throwable $e) {
            return date('c');
        }
    }

    /**
     * Safely decode a JSON string, returning an array.
     */
    private function parseJson(?string $json): array
    {
        if (!$json || !is_string($json)) {
            return [];
        }
        $decoded = json_decode($json, true);
        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Extract Content-Type from request headers (case-insensitive).
     *
     * @param array $requestHeaders
     * @return string
     */
    private function resolveRequestMimeType(array $requestHeaders): string
    {
        foreach ($requestHeaders as $key => $value) {
            if (strtolower($key) === 'content-type') {
                return $this->normaliseMimeType($value);
            }
        }
        return 'application/json';
    }

    /**
     * Sniff content type from raw text body.
     *
     * @param string $body
     * @return string
     */
    private function sniffMimeType(string $body): string
    {
        $trimmed = ltrim($body);
        if ($trimmed === '') {
            return 'text/plain';
        }
        // JSON object or array
        if (($trimmed[0] === '{' || $trimmed[0] === '[')) {
            return 'application/json';
        }
        // XML
        if (str_starts_with($trimmed, '<?xml') || str_starts_with($trimmed, '<!DOC')) {
            return 'application/xml';
        }
        // HTML
        if (str_starts_with(strtolower($trimmed), '<!doctype') || str_starts_with(strtolower($trimmed), '<html')) {
            return 'text/html';
        }
        // HTML tags
        if (preg_match('/^<\w[\w\s]*[^>]*>$/im', $trimmed) && preg_match('/<[a-zA-Z][^>]*>/i', $trimmed)) {
            return 'text/html';
        }
        // URL-encoded form data
        if (preg_match('/^[A-Za-z0-9_]+=.*(&[A-Za-z0-9_]+=.*|)$/', $trimmed)) {
            return 'application/x-www-form-urlencoded';
        }
        return 'text/plain';
    }

    /**
     * Normalise a Content-Type value to a simple mime type (strip charset, boundaries, etc.).
     *
     * @param string $raw
     * @return string
     */
    private function normaliseMimeType(string $raw): string
    {
        $raw = strtolower(trim($raw));
        if ($raw === '') {
            return '';
        }
        // Remove parameters: e.g. "application/json; charset=utf-8"
        $parts = explode(';', $raw, 2);
        return trim($parts[0]);
    }

    /**
     * Clean timing object: rename non-standard keys with underscore prefix.
     * HAR 1.2 spec: custom fields must be prefixed with '_'.
     * Standard timing fields are: wait, connect, dns, send, receive, ssl.
     *
     * @param array $timing
     * @return array
     */
    private function cleanTimings(array $timing): array
    {
        $cleaned = [];
        foreach ($timing as $key => $value) {
            // 'total' is a common extension but not in the HAR 1.2 spec — prefix it.
            $cleaned[$key === 'total' ? '_total' : $key] = $value;
        }
        return $cleaned;
    }
}
