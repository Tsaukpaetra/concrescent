<?php

namespace CM3_Lib\Action\Webhook\Log;

use CM3_Lib\util\CurrentUserInfo;
use CM3_Lib\models\webhook\log as WebhookLog;
use CM3_Lib\models\webhook\instance as WebhookInstance;
use CM3_Lib\util\WebhookDelivery;
use CM3_Lib\database\SearchTerm;
use CM3_Lib\Responder\Responder;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Re-send a webhook delivery from a log entry.
 * Creates a fresh log entry, dispatches only the targeted instance,
 * and returns the actual delivery result.
 */
final class Resend
{
    public function __construct(
        private Responder $responder,
        private WebhookLog $log,
        private CurrentUserInfo $currentuserinfo,
        private WebhookInstance $instance,
        private WebhookDelivery $delivery
    ) {
    }

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response, array $params): ResponseInterface
    {
        $logId = (int) $params['id'];
        $context_code = $params['context_code'] ?? null;
        $instance_id = $params['instance_id'] ?? null;

        $entry = $this->log->GetByID($logId, [
            'instance_id', 'event_id', 'context_code', 'template_name', 'request_data',
        ]);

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

        // Parse the raw notification payload
        $payload = [];
        if (!empty($entry['request_data'])) {
            $decoded = json_decode($entry['request_data'], true);
            if (is_array($decoded)) {
                $payload = $decoded;
            } else {
                $payload = ['_raw' => $entry['request_data']];
            }
        }

        $instanceId = (int) $entry['instance_id'];

        // Dispatch only the targeted instance, create a fresh log entry
        $result = $this->delivery->deliverToSingleInstance(
            $instanceId,
            $entry['context_code'],
            $entry['template_name'],
            $payload
        );

        return $this->responder->withJson($response, [
            'new_log_id' => $result['new_log_id'] ?? null,
            'result' => $result,
        ]);
    }
}
