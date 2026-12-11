<?php

namespace CM3_Lib\util;

use CM3_Lib\database\Table;
use Monolog\Formatter\JsonFormatter;
use Psr\Http\Message\ServerRequestInterface;

class MonologDatabaseHandler extends \Monolog\Handler\AbstractProcessingHandler
{
    public function __construct(
        private Table $targetTable,
        $level = Logger::DEBUG,
        bool $bubble = true
    ) {
        parent::__construct($level, $bubble);
        $this->formatter = new JsonFormatter(1, false, false);
    }

    protected function write(array $record): void
    {
        //FormattedRecord array{message: string, context: mixed[], level: Level, level_name: LevelName, channel: string, datetime: \DateTimeImmutable, extra: mixed[], formatted: mixed}

        // Clamp VARCHAR columns — $_SERVER values from WebProcessor can be
        // arbitrarily long (query strings, headers, user agents, etc.).
        // Truncate with an ellipsis character so writing logs never fails.
        $elide = function (string $s, int $limit): string {
            $len = mb_strlen($s, 'UTF-8');
            if ($len <= $limit) {
                return $s;
            }
            return mb_strcut($s, 0, $limit - 1, 'UTF-8') . '…';
        };

        $data = [
            'remote_addr'     => $elide($record['extra']['ip'] ?? '127.0.0.1', 255),
            'request_uri'     => $elide($record['context']['path'] ?? $record['extra']['url'] ?? '/', 255),
            'http_referrer'   => $elide($record['extra']['referrer'] ?? '', 255),
            'http_user_agent' => $elide($record['extra']['user_agent'] ?? '[Anonymous]', 255),
            'message'         => substr($record['message'], 0, 500),
            'level'           => $elide($record['level_name'], 10),
            'channel'         => $elide($record['channel'], 100),
            'action'          => $elide($record['extra']['http_method'] ?? 'GET', 255),
            'contact_id'      => $record['context']['contact_id'] ?? 0,
            'event_id'        => $record['context']['event_id'] ?? 0,
            'status_code'     => $record['context']['status_code'] ?? 0,
            'data'            => null,
        ];

        // Only add duration if the column exists
        if ($this->targetTable->HasColumn('server_duration')) {
            $data['server_duration'] = $record['context']['duration'] ?? 0;
        }

        // Build the data JSON once, eliding individual string values so the
        // overall payload never exceeds the TEXT column.
        $encodedData = json_encode($this->elideStrings($record['context']['data'] ?? []), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($encodedData !== false) {
            $data['data'] = $elide($encodedData, 65535);
        }

        try {
            $this->targetTable->Create($data);
        } catch (\Throwable $e) {
            // Write must never throw — a DB failure here should not crash the app.
            // Dump full context to a persistent crash log so the actual failure
            // reason is visible even when the DB logger is down.
            $mysqlError = '';
            if ($e instanceof \CM3_Lib\database\DbException) {
                $details = $e->getData() ?? [];
                if (!empty($details)) {
                    $mysqlError = implode(' | ', array_filter($details, fn($v) => is_string($v) && str_starts_with($v, 'LastError:')));
                }
            }
            \CM3_Lib\util\CrashLogger::logDbWriteFailure(
                $this->targetTable->dbTableName(),
                $e->getMessage(),
                $data,
                $mysqlError
            );
        }
    }

    /**
     * Check if context data JSON fits within the TEXT column, and if not,
     * elide low-value fields (stack traces, previous exception details)
     * while preserving high-value fields (messages, URIs, query params).
     */
    private function elideStrings(mixed $data, int $stringByteLimit = 1024): mixed
    {
        // Fast path: if the full data fits, return it untouched.
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json !== false && mb_strlen($json, '8BIT') <= 65535) {
            return $data;
        }

        // Selective elision: preserve high-value fields, elide low-value ones.
        $result = [];
        foreach ($data as $key => $value) {
            $lowerKey = strtolower((string)$key);

            // High-value: keep intact (up to the limit)
            if (str_contains($lowerKey, 'message') ||
                str_contains($lowerKey, 'uri') ||
                str_contains($lowerKey, 'param') ||
                str_contains($lowerKey, 'status')) {
                $result[$key] = $value;
            }
            // Low-value: elide first
            elseif (str_contains($lowerKey, 'trace') ||
                    str_contains($lowerKey, 'previous') ||
                    str_contains($lowerKey, 'file')) {
                if (is_string($value)) {
                    $result[$key] = mb_strcut($value, 0, $stringByteLimit, 'UTF-8');
                } elseif (is_array($value)) {
                    // Elide nested strings deeply (stack frames, exception chains)
                    $result[$key] = $this->elideStringsDeep($value, $stringByteLimit);
                }
            }
            else {
                // Default: elide normally
                $result[$key] = $this->elideStrings($value, $stringByteLimit);
            }
        }
        return $result;
    }

    /**
     * Deeply elide every string in nested structures — used for stack traces
     * and other low-value compound data.
     */
    private function elideStringsDeep(mixed $data, int $stringByteLimit = 1024): mixed
    {
        if (is_array($data)) {
            $result = [];
            foreach ($data as $key => $value) {
                $result[$key] = $this->elideStringsDeep($value, $stringByteLimit);
            }
            return $result;
        }
        if (is_string($data)) {
            return mb_strcut($data, 0, $stringByteLimit, 'UTF-8');
        }
        return $data;
    }
}
