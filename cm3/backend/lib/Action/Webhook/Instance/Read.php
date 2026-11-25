<?php

namespace CM3_Lib\Action\Webhook\Instance;

use CM3_Lib\util\CurrentUserInfo;
use CM3_Lib\models\webhook\instance as WebhookInstance;
use CM3_Lib\Responder\Responder;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Read a single webhook instance.
 */
final class Read
{
    public function __construct(
        private Responder $responder,
        private WebhookInstance $instance,
        private CurrentUserInfo $currentuserinfo
    ) {
    }

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response, array $params): ResponseInterface
    {
        $id = (int) $params['id'];
        $instance = $this->instance->GetByID($id, ['id', 'event_id', 'name', 'provider_key', 'endpoint', 'method', 'headers', 'event_filter', 'max_retries', 'retry_backoff_ms', 'queue', 'active', 'date_created']);

        if (!$instance || $instance['event_id'] != $this->currentuserinfo->GetEventId()) {
            return $this->responder
                ->withJson($response, ['error' => 'Instance not found'])
                ->withStatus(404);
        }

        return $this->responder
            ->withJson($response, $instance);
    }
}
