<?php

namespace CM3_Lib\Action\Webhook\Template;

use CM3_Lib\util\CurrentUserInfo;
use CM3_Lib\models\webhook\instance as WebhookInstance;
use CM3_Lib\models\webhook\template as WebhookTemplate;
use CM3_Lib\Responder\Responder;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Delete a webhook template.
 */
final class Delete
{
    public function __construct(
        private Responder $responder,
        private WebhookTemplate $template,
        private WebhookInstance $instance,
        private CurrentUserInfo $currentuserinfo
    ) {
    }

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response, array $params): ResponseInterface
    {
        $context = $request->getAttribute('context_code');
        $name = $params['name'];
        $instanceId = (int) $params['instance_id'];

        // Validate instance exists
        $existing = $this->instance->GetByID(
            $instanceId,
            ['event_id']
        );
        if (!$existing || $existing['event_id'] != $this->currentuserinfo->GetEventId()) {
            return $this->responder
                ->withJson($response, ['error' => 'Instance not found'])
                ->withStatus(404);
        }

        //TODO: Cancel any pending  webhook logs

        $existing = $this->template->GetByID(
            [
                'instance_id' => $instanceId,
                'context_code' => $context,
                'name' => $name,
            ],
            ['instance_id']
        );
        if (!$existing) {
            return $this->responder
                ->withJson($response, ['error' => 'Instance not found'])
                ->withStatus(404);
        }

        //TODO: Validate safe for deletion (no in-flight webhooks, etc)
        $this->template->Delete([
            'instance_id' => $instanceId,
            'context_code' => $context,
            'name' => $name,
        ]);

        return $this->responder->withJson($response, ['success' => true]);
    }
}
