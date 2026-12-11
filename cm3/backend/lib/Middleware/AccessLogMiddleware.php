<?php

namespace CM3_Lib\Middleware;

use CM3_Lib\util\CurrentUserInfo;
use Exception;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;

class AccessLogMiddleware implements MiddlewareInterface
{

    /** @var array<string, int> Maximum byte length per log-context field before truncation */
    private const FIELD_LENGTH_LIMITS = [
        'contact_id' => 4096,
        'event_id'   => 4096,
        'status_code' => 256,
        'path'       => 2048,
        'data'       => 8192,
        'duration'   => 256,
    ];

    public function __construct(private LoggerInterface $logger,
        private CurrentUserInfo $CurrentUserInfo, private string $basePath)
    {
    }
    private const ACTION_MAP = [
        'GET'    => 'Load',
        'POST'   => 'Submit',
        'PUT'    => 'Update',
        'PATCH'  => 'Modify',
        'DELETE' => 'Delete',
    ];

    private const STATUS_MESSAGES = [
        200 => 'OK',
        201 => 'Created',
        204 => 'No Content',
        400 => 'Bad Request',
        401 => 'Unauthorized',
        403 => 'Forbidden',
        404 => 'Not Found',
        422 => 'Validation Failed',
        500 => 'Server Error',
    ];

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $startTime = microtime(true);
        
        $method = $request->getMethod();
        $path = $request->getUri()->getPath();
        // Strip the base path if present
        if ($this->basePath !== '' && str_starts_with($path, $this->basePath)) {
            $path = substr($path, strlen($this->basePath));
        }

        $data = $this->extractData($request);
        
        $this->redactSensitiveData($data, [
            'password',
            'token',
            'auth',
            'qr_data_uri',
            'cart_url',
            'retrieve_url',
            'email_address',
            'phone_number',
            'address_1',
            'address_2',
            'retrieve_url',
        ]);

        try {
            // Let the request flow through the application stack
            $response = $handler->handle($request);

            $context['contact_id'] = $this->CurrentUserInfo->GetContactId();
            $context['event_id'] = $this->CurrentUserInfo->GetEventId();
            $context['status_code'] = $response->getStatusCode();
            $context['path'] = $path;
            $context['data'] = $data;

            $duration = round((microtime(true) - $startTime) * 1000, 2);
            $context['duration'] = $duration;

            // Truncate fields that could exceed logger capacity
            $this->truncateLogContext($context);

            // Extract response error message if present
            $responseMessage = null;
            $contentType = $response->getHeaderLine('Content-Type');
            
            if (str_contains($contentType, 'application/json')) {
                $bodyStream = $response->getBody();
                if ($bodyStream->getSize() > 0) {
                    $bodyStream->rewind();
                    $rawResponse = $bodyStream->getContents();
                    $bodyStream->rewind(); // Crucial: Reset stream pointer so the client still gets the data

                    $decodedResponse = json_decode($rawResponse, true);
                    if (is_array($decodedResponse) && isset($decodedResponse['error']['message'])) {
                        $responseMessage = $decodedResponse['error']['message'];
                    }
                }
            }

            // Log request result (Success/Normal flow)
            // Build human-friendly message using class constants
            $action = self::ACTION_MAP[$method] ?? 'Request';
            $statusDescription = self::STATUS_MESSAGES[$context['status_code']] ?? ($context['status_code'] >= 400 ? 'Failed' : 'OK');
            $logMessage = "{$action} {$statusDescription}";
            if(!empty($responseMessage)) {
                $logMessage .= ": {$responseMessage}";
            }
            $this->logger->info("{$logMessage}", $context);

            return $response->withHeader('X-Response-Time', "{$duration}ms");

        } catch (\Throwable $e) {
            //This should literally never ever happen unless the error middleware is severely broken
            $duration = round((microtime(true) - $startTime) * 1000, 2);

            // Log request result (Failure/Exception caught during flow)
            // Build human-friendly message using class constants
            $action = self::ACTION_MAP[$method] ?? 'Request';
            $statusDescription = self::STATUS_MESSAGES[500];
            $logMessage = "{$action} {$statusDescription}";

            // Wrap in try-catch so a DB logger failure cannot propagate and
            // bypass Slim's error handler entirely.  On failure, write a crash
            // report so the actual cause is visible.
            try {
                $this->logger->error("!{$logMessage} - " . $e->getMessage(), [
                    'method' => $method,
                    'uri' => $path,
                    'duration' => $duration
                ]);
            } catch (\Throwable $loggerFailure) { // @phpstan-ignore-line
                // Logger itself is broken (e.g. DB handler failed).  Write a
                // crash report so the actual cause is visible, then let the
                // original exception reach Slim's ErrorMiddleware.
                \CM3_Lib\util\CrashLogger::log(
                    'DB logger failed during error path',
                    "DB logger threw: {$loggerFailure->getMessage()}",
                    [
                        'original_exception' => [
                            'message' => $e->getMessage(),
                            'code'    => $e->getCode(),
                            'file'    => $e->getFile(),
                            'line'    => $e->getLine(),
                        ],
                        'request' => [
                            'method'  => $method,
                            'uri'     => $path,
                            'duration' => $duration,
                        ],
                        'logger_error' => [
                            'message' => $loggerFailure->getMessage(),
                            'file'    => $loggerFailure->getFile(),
                            'line'    => $loggerFailure->getLine(),
                        ],
                    ],
                    $loggerFailure->getFile(),
                    $loggerFailure->getLine()
                );
            }

            // Re-throw so Slim's ErrorMiddleware can handle it downstream
            throw $e;
        }
    }

    /**
     * Truncate string fields in the log context whose serialized size
     * exceeds the per-field limit, appending '…' so the logger never
     * chokes on oversized payload data.
     */
    private function truncateLogContext(array &$context): void
    {
        foreach (self::FIELD_LENGTH_LIMITS as $field => $maxBytes) {
            if (!array_key_exists($field, $context)) {
                continue;
            }
            // Only compound fields (arrays, objects) or long strings need
            // truncation; scalar ints/bools cannot overflow their caps.
            if (is_string($context[$field])) {
                if (mb_strlen($context[$field], '8BIT') > $maxBytes) {
                    $context[$field] = mb_substr($context[$field], 0, $maxBytes, '8BIT') . '…';
                }
            } elseif (is_array($context[$field]) || is_object($context[$field])) {
                $json = json_encode($context[$field], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                if ($json === false) {
                    $context[$field] = '[[JSON_ENCODE_FAILED]]';
                    continue;
                }
                if (mb_strlen($json, '8BIT') > $maxBytes) {
                    $truncated = mb_substr($json, 0, $maxBytes, '8BIT') . '…';
                    $decoded = json_decode($truncated, true);
                    $context[$field] = $decoded ?? $truncated;
                }
            }
        }
    }

    /**
     * Recursively redacts specified keys from an array or object.
     *
     * @param array|mixed $data The data structure to sanitize.
     * @param array $keysToRedact List of case-insensitive keys to look for.
     * @param string $replacement The string to replace sensitive values with.
     */
    function redactSensitiveData(&$data, array $keysToRedact, string $replacement = '[REDACTED]'): void
    {
        if (!is_array($data)) {
            return;
        }

        // Convert target keys to lowercase for case-insensitive matching
        $keysToRedact = array_map('strtolower', $keysToRedact);

        foreach ($data as $key => &$value) {
            // Check if the current key matches any sensitive field name
            if (in_array(strtolower((string)$key), $keysToRedact, true)) {
                $value = $replacement;
            } elseif (is_array($value) || is_object($value)) {
                // Recurse deeper if it's a nested array or object
                $this->redactSensitiveData($value, $keysToRedact, $replacement);
            }
        }
    }

    function extractData(ServerRequestInterface $request)
    {
        
        $method = $request->getMethod();
        $queryParams = $request->getQueryParams();
        $postData = null;
        $isTruncated = false;

        if (in_array($method, ['POST', 'PUT', 'PATCH'])) {
            // 2. Automatically handles JSON, Form-data, etc., and turns it into an array
            $parsedBody = $request->getParsedBody();
            
            if (!empty($parsedBody)) {
                // Cast objects (like deserialized JSON objects) or arrays cleanly to an array
                $bodyArray = (array) $parsedBody;
                
                $encoded = json_encode($bodyArray);
                $maxLength = 60000; // MySQL TEXT safety limit

                if (mb_strlen($encoded) > $maxLength) {
                    $postData = mb_substr($encoded, 0, $maxLength);
                    $isTruncated = true;
                } else {
                    $postData = $encoded; // Stored as a structured JSON string in your TEXT column
                }
            } else {
                // 2. Fallback for raw files, plain text, or binary payloads
                $contentType = $request->getHeaderLine('Content-Type');
                $bodyStream = $request->getBody();
                $bodySize = $bodyStream->getSize();

                if ($bodySize !== null && $bodySize > 0) {
                    // 1. If it's structured text/data, read and parse it once
                    if (str_contains($contentType, 'application/json') || str_contains($contentType, 'application/x-www-form-urlencoded')) {
                        $bodyStream->rewind();
                        $rawContent = $bodyStream->getContents();

                        $decoded = [];
                        if (str_contains($contentType, 'application/json')) {
                            $decoded = json_decode($rawContent, true) ?? [];
                        } else {
                            parse_str($rawContent, $decoded);
                        }

                        if (!empty($decoded)) {
                            $encoded = json_encode($decoded);
                            $maxLength = 60000;

                            if (mb_strlen($encoded) > $maxLength) {
                                $postData = mb_substr($encoded, 0, $maxLength);
                                $isTruncated = true;
                            } else {
                                $postData = $decoded;
                            }
                        }
                    } 
                    // 2. Otherwise, treat as a binary/raw file and only read a 200-byte snippet
                    else {
                        $bodyStream->rewind();
                        $snippet = $bodyStream->read(200);

                        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $snippet)) {
                            $postData = "[BINARY DATA OMITTED, content type submitted was {$contentType}]";
                        } else {
                            $postData = $snippet;
                        }
                        $isTruncated = ($bodySize > 200);
                    }
                }
            }
        }

        return 
        [
            'query_params' => $queryParams,
            'request_body' => $postData,
            'is_truncated' => $isTruncated
        ];
    }
}