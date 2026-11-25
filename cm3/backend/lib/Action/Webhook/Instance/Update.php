<?php

namespace CM3_Lib\Action\Webhook\Instance;

use CM3_Lib\util\CurrentUserInfo;
use CM3_Lib\models\webhook\instance as WebhookInstance;
use CM3_Lib\Responder\Responder;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Update a webhook instance.
 */
final class Update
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
        $data = (array) $request->getParsedBody();

        // Don't allow updating the id or event_id via update
        unset($data['id']);

        $existing = $this->instance->GetByID($id,['event_id'], forUpdate: true);
        if (!$existing) {
            return $this->responder
                ->withJson($response, ['error' => 'Instance not found'])
                ->withStatus(404);
        } else {
            if($existing['event_id'] != $this->currentuserinfo->GetEventId())
            return $this->responder
                ->withJson($response, ['error' => 'Instance not found on this event'])
                ->withStatus(404);
        }
        $data['id'] = $params['id'];
        unset($data['event_id']);

        // Server-side URL validation if endpoint is being updated
        if (!empty($data['endpoint'])) {
            $parsed = parse_url($data['endpoint']);
            if ($parsed === false || empty($parsed['scheme']) || empty($parsed['host'])) {
                return $this->responder
                    ->withJson($response, ['error' => 'Endpoint must be a valid URL with a scheme and host (e.g. https://example.com/webhook)'])
                    ->withStatus(400);
            }
            // Reject dangerous schemes
            if (!in_array(strtolower($parsed['scheme']), ['http', 'https'], true)) {
                return $this->responder
                    ->withJson($response, ['error' => 'Endpoint scheme must be http or https'])
                    ->withStatus(400);
            }
        }

        $this->instance->Update($data);

        $result = $this->instance->GetByID($id, '*');

        return $this->responder
            ->withJson($response, $result);
    }
}
