<?php

namespace CM3_Lib\Action\Webhook\Log;

use CM3_Lib\util\CurrentUserInfo;
use CM3_Lib\models\webhook\log as WebhookLog;
use CM3_Lib\Responder\Responder;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Read a single webhook log entry.
 */
final class Read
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




        return $this->responder->withJson($response, $entry);
    }

    private function columns(): array
    {
        return [
            'id',
            'event_id',
            'instance_id',
            'context_code',
            'template_name',
            'event_type',
            'request_url',
            'request_method',
            'request_headers',
            'request_data',
            'request_data_md5',
            'request_body',
            'request_body_md5',
            'response_status',
            'response_body',
            'attempt',
            'max_attempts',
            'pending',
            'success',
            'error',
            'queued_time',
            'retry_after',
            'date_created',
            'meta',
        ];
    }
}
