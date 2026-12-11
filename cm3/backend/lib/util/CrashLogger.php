<?php

namespace CM3_Lib\util;

/**
 * Writes crash reports to a persistent file for debugging situations where
 * the normal logging pipeline (Monolog DB handler) is broken.
 */
class CrashLogger
{
    private static ?string $logFile = null;

    /**
     * Log a crash report with full context.
     *
     * @param string  $label     Short human-readable label (e.g. 'AccessLog insert failed')
     * @param string  $message   Human-readable message
     * @param mixed   $data      Request/context data that caused the failure
     * @param string  $file      Source file of the failure
     * @param int     $line      Source line of the failure
     * @param int     $status    HTTP status code (if known)
     * @param string  $method    HTTP method (if known)
     * @param string  $uri       Request URI (if known)
     */
    public static function log(
        string $label,
        string $message,
        mixed   $data,
        string  $file = '',
        int     $line = 0,
        int     $status = 0,
        string  $method = '',
        string  $uri = ''
    ): void {
        $logFile = self::getLogFile();

        // Build the header
        $parts = ["[$label]"];
        if ($method && $uri) {
            $parts[] = "$method $uri";
        }
        if ($status) {
            $parts[] = "HTTP $status";
        }
        if ($file && $line) {
            $parts[] = "$file:$line";
        }
        $header = '--- ' . implode(' | ', $parts) . " ---\n\n";

        // Build the body: message, trace, then full context dump
        $body = $message . "\n";
        $body .= "\nStack trace:\n" . self::captureBacktrace();

        if (!empty($data)) {
            $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($json !== false) {
                $body .= "\nContext data:\n$json\n";
            } else {
                $body .= "\nContext data: [JSON encode failed — data too complex or malformed]\n";
            }
        }

        $body .= "\n--- end ---\n\n";

        // Append to the log file atomically-ish
        @file_put_contents($logFile, $body, FILE_APPEND | LOCK_EX);
    }

    /**
     * Log a DB write failure from within a Monolog handler.
     */
    public static function logDbWriteFailure(
        string $table,
        string $message,
        array  $contextData,
        string $error = ''
    ): void {
        $data = [
            'table'     => $table,
            'context'   => $contextData,
        ];
        if ($error) {
            $data['mysql_error'] = $error;
        }
        self::log('DB write failed', $message, $data);
    }

    private static function getLogFile(): string
    {
        if (self::$logFile === null) {
            $dir = __DIR__ . '/../../logs';
            if (!is_dir($dir)) {
                @mkdir($dir, 0755, true);
            }
            self::$logFile = $dir . '/crash_report.log';
        }
        return self::$logFile;
    }

    private static function captureBacktrace(): string
    {
        $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 8);
        $lines = [];
        foreach ($trace as $i => $frame) {
            $file = $frame['file'] ?? '[unknown]';
            $line = $frame['line'] ?? 0;
            $function = $frame['function'] ?? '';
            $class  = $frame['class']  ?? '';
            $type   = $frame['type']   ?? '->';
            $args   = $frame['args']   ?? [];

            $argStr = '';
            if (!empty($args)) {
                $shortArgs = [];
                foreach ($args as $arg) {
                    if (is_array($arg)) {
                        $shortArgs[] = '[' . count($arg) . ' items]';
                    } elseif (is_object($arg)) {
                        $shortArgs[] = get_class($arg) . ' object';
                    } elseif (is_string($arg)) {
                        $shortArgs[] = '"' . mb_substr($arg, 0, 60) . '"';
                    } elseif (is_int($arg) || is_float($arg)) {
                        $shortArgs[] = (string)$arg;
                    } elseif (is_null($arg)) {
                        $shortArgs[] = 'null';
                    } elseif (is_bool($arg)) {
                        $shortArgs[] = $arg ? 'true' : 'false';
                    } elseif (is_resource($arg)) {
                        $shortArgs[] = 'resource';
                    } else {
                        $shortArgs[] = gettype($arg);
                    }
                }
                $argStr = '(' . implode(', ', $shortArgs) . ')';
            }

            $lines[] = sprintf('  #%d %s%s%s() at %s:%d', $i, $class, $type, $function, $file, $line);
        }
        return implode("\n", $lines);
    }
}
