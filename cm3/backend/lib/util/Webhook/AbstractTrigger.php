<?php

namespace CM3_Lib\util\Webhook;

/**
 * Abstract base for webhook trigger handlers.
 *
 * Follows the Table.php pattern — each concrete trigger implements a
 * single processing step in the header-building pipeline. Triggers are
 * sorted by priority before execution so dependent steps run in order.
 */
abstract class AbstractTrigger
{
    /**
     * Returns the trigger name (e.g. 'payloadAsQuery', 'sign').
     * The leading colon is omitted; callers add it when checking config keys.
     */
    abstract public static function getName(): string;

    /**
     * Returns the execution priority. Lower values run first.
     */
    abstract public static function getPriority(): int;

    /**
     * Applies this trigger to the shared config state.
     *
     * @param array $config        Original instance headers (may contain :control directives)
     * @param string $body         Current request body
     * @param array $rawPayload    Original JSON-decoded notification payload
     * @param int $instanceId      Webhook instance ID
     * @param string|null $logId   Log entry ID (null during simulation)
     * @param string|null $url     Target URL
     * @return TriggerResult        Modified config state
     */
    abstract public function apply(
        array $config,
        string $body,
        array $rawPayload,
        int $instanceId,
        ?string $logId,
        ?string $url
    ): TriggerResult;
}
