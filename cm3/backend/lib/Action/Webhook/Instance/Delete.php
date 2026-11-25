<?php

namespace CM3_Lib\Action\Webhook\Instance;

use CM3_Lib\models\webhook\instance as WebhookInstance;
use CM3_Lib\Responder\Responder;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Delete a webhook instance.
 */
final class Delete
{
    public function __construct(
        private Responder $responder,
        private WebhookInstance $instance
    ) {
    }

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response, array $params): ResponseInterface
    {
        $id = (int) $params['id'];

        $existing = $this->instance->GetByID($id);
        if (!$existing) {
            return $this->responder
                ->withJson($response, ['error' => 'Instance not found'])
                ->withStatus(404);
        }

        //TODO: Guard this for associated webhooks!
        $success = $this->instance->Delete(['id' => $id]);

        return $this->responder
            ->withJson($response, ['success' => $success]);
    }
}
