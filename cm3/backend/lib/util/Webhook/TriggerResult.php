<?php

namespace CM3_Lib\util\Webhook;

/**
 * Holds the result of a trigger's apply() call.
 *
 * Each trigger returns a TriggerResult that is merged back into the shared
 * config state passed to the next trigger in priority order.
 */
class TriggerResult
{
    public function __construct(
        public array $headers,
        public ?string $body = null,
        public bool $bypass = false,
        public ?string $fireReason = null,
        public ?string $url = null,
        public array $queryParams = [],
        public ?string $error = null
    ) {
    }
}
